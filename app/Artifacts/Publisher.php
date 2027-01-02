<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Artifacts;

use App\Artifacts\Exceptions\IngestRejected;
use App\Audit\ActorType;
use App\Audit\Audit;
use App\Builds\BuildFailure;
use App\Builds\BuildPlan;
use App\Builds\FailureClass;
use App\Builds\Provenance;
use App\Builds\PublishSource;
use App\Builds\RunnerArtifact;
use App\Builds\Stage;
use App\Composition\Components;
use App\Composition\CompositionPlan;
use App\Composition\CompositionPlanner;
use App\Composition\CompositionRefused;
use App\Composition\CompositionRejection;
use App\Composition\DriftGate;
use App\Composition\Mounts;
use App\Composition\Navigation\NavNode;
use App\Composition\Promotion;
use App\Composition\SelectorKind;
use App\Models\ApiReference;
use App\Models\Build;
use App\Models\BuildOutput;
use App\Models\Component;
use App\Models\ComponentMount;
use App\Models\DriftEvent;
use App\Models\ManifestBuild;
use App\Models\ManifestLinkIssue;
use App\Models\MountResolution;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Models\ProjectVersionManifest;
use App\Models\TeamMember;
use App\Models\VersionPointerEvent;
use App\Notifications\NotificationEvent;
use App\Notifications\Notifications;
use App\Search\Jobs\IndexPublishedProject;
use App\Seo\RegenerateAfterAuthorisation;
use App\Support\Invalidation;
use App\Support\Uuid;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Publishing, rollback and pinning — the §8.8.4–§8.8.8 pointer machinery.
 *
 * 🛑 **Publication is a compare-and-swap, and it is allowed to lose** (§8.8.4):
 * "a single compare-and-swap row update inside a transaction holding
 * `SELECT … FOR UPDATE` on the version row. Zero affected rows means another
 * build won, and that build MUST terminate as `success_unpublished`."
 *
 * The subtlety that makes this a real CAS rather than ceremony: the expected
 * pointer is read **before** the build's work begins, not inside the lock.
 * Inside the lock a comparison against a just-read value can never fail, which
 * would make the whole construction decorative. Captured at the start, it means
 * a build that began while the version served manifest 7 and finishes after
 * another build moved it to 8 discovers that it lost — which is the only way to
 * discover it, because the two builds never meet.
 *
 * 🛑 **Losing is not failing.** The losing build's artifacts are valid, stored
 * and immediately selectable; it simply is not the one being served. §10.3
 * gives it its own state for exactly this reason, and conflating it with
 * failure would have operators chasing phantom build errors every time two
 * builds finish together.
 */
final class Publisher
{
    /**
     * @param  ArtifactIngestor  $ingestor  the one way bytes enter the store (§4.3/7)
     * @param  ArtifactStore  $store  where a build's objects are kept
     * @param  Quotas  $quotas  the organisation's artifact allowance
     * @param  Mounts  $mounts  whether a version may publish, and its primary mount
     * @param  CompositionPlanner  $planner  what a publication would serve
     * @param  DriftGate  $drift  §8.8.7's approval gate on a change in composition
     * @param  Promotion  $promotion  pins a release's mounts when it is first published
     */
    public function __construct(
        private readonly ArtifactIngestor $ingestor,
        private readonly ArtifactStore $store,
        private readonly Quotas $quotas,

        /*
         * §8.7.3's publish-time half. Defaulted rather than injected so
         * that every existing construction site — there are several, and
         * two of them are tests — keeps working, and so the check cannot
         * be omitted by constructing the publisher without it.
         */
        private readonly Mounts $mounts = new Mounts,

        /*
         * §8.7's whole composition, resolved in one place. Defaulted for the
         * same reason `Mounts` is: there are several construction sites, two
         * of them tests, and a publisher built without a planner would
         * silently publish an unresolved composition.
         */
        private readonly CompositionPlanner $planner = new CompositionPlanner,

        /* §8.8.7's gate and §8.8.8's record, defaulted for the same reason. */
        private readonly DriftGate $drift = new DriftGate,

        /* §8.8.7's snapshot-on-promote (RM-553), defaulted for the same reason. */
        private readonly Promotion $promotion = new Promotion,
    ) {}

    /**
     * Ingest an uploaded tree and attempt to publish it.
     *
     * @param  string  $archivePath  a local file; a zip, tar or gzipped tar
     *                               🛑 A publication refused by the composition keeps the tree. Uploading the
     *                               parts of a composed version one after another means that every one but
     *                               the last is refused, and the last publishes them all.
     * @param  string|null  $actorId  raw 16 bytes, or null when the system did it
     * @param  bool|null  $deliberate  🛑 whether a person chose to publish now, which
     *                                 is what may publish over a pin (§8.8.5). A CI
     *                                 token carries its owner's id and decides
     *                                 nothing, so its caller says false. Null is
     *                                 "there is an actor".
     *
     * @throws IngestRejected when the tree or the quota refuses it
     * @throws CompositionRefused when the version cannot be composed, the
     *                            actor may not mount what it would compose,
     *                            or the tree would be recorded against a
     *                            component another project mounts and this
     *                            one may not write (RM-211)
     */
    public function publishUpload(
        ProjectVersion $version,
        string $archivePath,
        ?string $actorId = null,
        ?string $buildId = null,
        ?bool $deliberate = null,
        ?Build $replacing = null,
    ): PublishOutcome {
        return $this->publishTree(
            $version, $archivePath, $actorId, $buildId,
            fromComponentSource: false,
            deliberate: $deliberate ?? $actorId !== null,
            replacing: $replacing,
        );
    }

    /**
     * {@see self::publishUpload()}'s body, shared with {@see self::publishFrom()}.
     *
     * @param  bool  $fromComponentSource  🛑 true only for the built-in
     *                                     runner, whose tree is the
     *                                     component's own source; see
     *                                     {@see self::assertMayWrite()}
     *                                     (RM-211)
     * @param  bool  $deliberate  see {@see self::publishUpload()}
     * @param  PublishSource|null  $source  what to write the build's provenance from
     *
     * @throws IngestRejected
     * @throws CompositionRefused
     */
    private function publishTree(
        ProjectVersion $version,
        string $archivePath,
        ?string $actorId,
        ?string $buildId,
        bool $fromComponentSource,
        bool $deliberate,
        ?PublishSource $source = null,
        ?Build $replacing = null,
    ): PublishOutcome {
        /*
         * The component is resolved here, not supplied by the caller. §17 gives
         * Phase 03 "exactly one degenerate component per project with a single
         * primary mount at `mount_path=''`", which makes it a property of
         * publishing rather than a decision an endpoint gets to make — and
         * §8.19.6 wants the runner to arrive as another caller of this method,
         * not as a second place that knows how components are arranged.
         */
        // A build the pipeline made says whose it is, which may be any component of the site (RM-455).
        $built = $fromComponentSource && $buildId !== null ? Build::query()->find($buildId)?->component : null;
        $mounted = $built !== null && $version->mounts()->where('component_id', $built->id)->exists();
        $component = $mounted ? $built : $this->degenerateComponentFor($version, $actorId, $fromComponentSource);

        /*
         * Through projectOf(), which degenerateComponentFor() has already
         * called, so the refusal of a deleted project is reached there and
         * this call only returns it. Passing it down rather than re-reading
         * it in recordBuild() keeps that proof in one place; the alternative
         * was a null guard in a method that cannot see the check and would
         * therefore carry an unreachable branch.
         */
        $project = $this->projectOf($version);

        $chromeMode = $project->chrome_mode;

        /*
         * 🛑 Read BEFORE the ingest, which is the work that takes time. This is
         * the "compare" half of the compare-and-swap, and capturing it here is
         * what gives a concurrent publish a window to win in. Reading it inside
         * the transaction below would compare a value against itself.
         */
        $expectedManifestId = $version->published_manifest_id;

        /*
         * Supplied by the §8.5 pipeline, which has had a build row since
         * `admit` for §10.3's `inflight` index and the twelve step rows;
         * generated here for a direct upload, which has none until now. Phase
         * 06 added the parameter rather than a second method, so that the two
         * callers differ by one argument instead of by a code path (§8.19.6).
         */
        $wasPublished = $version->published === true;
        $ownsBuild = $buildId === null;
        $buildId ??= Uuid::v7();
        $result = $this->ingestor->ingest($buildId, $archivePath);

        /*
         * §8.8.10: at ingest, from the authoritative manifest, exact. The bytes
         * are on the disk by now — they have to be, because "exact" means
         * counted rather than estimated — so a refusal here deletes them. That
         * is safe and it is cheap: the build never published, so no pointer
         * references the prefix, and §20.3 exempts a failed build's objects from
         * both the age floor and the quarantine precisely because they can never
         * have been served.
         *
         * The check itself is in recordBuild(), under a lock on the
         * organisation's row, in the transaction that records the bytes. Two
         * uploads checked before either was recorded both fitted, and together
         * went over the quota (RM-790, B11-9).
         */
        try {
            $build = $this->recordBuild($version, $component, $buildId, $result, $chromeMode);
        } catch (IngestRejected $rejection) {
            $this->store->deletePrefix($this->store->prefixFor($buildId));

            /*
             * §8.18.1's "quota exceeded", told to the project's owners
             * (RM-192). A pipeline build that hits it also fails and says so,
             * but a direct upload has no build to fail, and the author who
             * can make room is not always the one who uploaded. After the
             * delete, so nobody is told about bytes still on the disk.
             */
            if ($rejection->rejection !== RejectionCode::QuotaExceeded) {
                throw $rejection;
            }

            app(Notifications::class)->dispatch(
                event: NotificationEvent::QuotaExceeded,
                organisationId: $version->organisation_id,
                projectId: $version->project_id,
                data: [
                    'version' => $version->slug,
                    'quota' => 'organisation_artifact_bytes',
                    'limit' => $this->quotas->artifactByteLimit(),
                    'identifier' => $rejection->rejection->value,
                ],
            );

            throw $rejection;
        } catch (\Throwable $failure) {
            // No row names these files, so nothing would ever collect them.
            $this->store->deletePrefix($this->store->prefixFor($buildId));

            throw $failure;
        }

        try {
            /*
             * 🛑 RM-445: before the flip. Once readers are on the build, a
             * failure to write its provenance looked like a failed build, and
             * a failed build's files are deleted.
             */
            if ($source instanceof PublishSource) {
                $this->recordProvenance($build, $source);
            }

            if ($replacing instanceof Build) {
                $this->inheritIdentity($version, $build, $replacing, $actorId);
            }

            // §8.7.3's publish-time check is in flip(), for every publish (RM-790, B11-21).

            return $this->flip(
                version: $version,
                build: $build,
                expectedManifestId: $expectedManifestId,
                reason: 'publish',
                actorId: $actorId,
                deliberate: $deliberate,
                wasPublished: $wasPublished,
            );
        } catch (\Throwable $failure) {
            if ($ownsBuild) {
                $this->settle($build, $failure);
            }

            throw $failure;
        }
    }

    /**
     * A re-ingested build takes the identity of the build it replaces
     * (RM-834, §8.15.4, §8.7.5): its commit, its component source and its
     * refs, so a mount selecting by ref, commit or tag selects it as it did
     * the old one; and a `pinned_build` mount that named the old build names
     * the new one, with an audit record saying why.
     *
     * 🛑 The bytes are the old build's with the chrome injected again, so
     * they came from that commit and those refs: nothing is claimed that is
     * not so. Without this a promoted release, whose mounts are pinned,
     * kept the old chrome after every injector upgrade until someone rebuilt
     * it.
     */
    private function inheritIdentity(ProjectVersion $version, Build $build, Build $replacing, ?string $actorId): void
    {
        $build->forceFill([
            'commit_sha' => $replacing->commit_sha,
            'component_source_id' => $replacing->component_source_id,
        ])->save();

        foreach (DB::table('build_sources')->where('build_id', $replacing->id)->get() as $row) {
            $copy = (array) $row;
            // `id_text` is generated from `id`; MySQL refuses a value for it.
            unset($copy['id_text']);
            DB::table('build_sources')->insert([...$copy, 'id' => Uuid::v7(), 'build_id' => $build->id, 'created_at' => now(), 'updated_at' => now()]);
        }

        $old = Uuid::toText($replacing->id);
        $new = Uuid::toText($build->id);

        foreach (ComponentMount::query()->where('project_version_id', $version->id)->where('selector_kind', SelectorKind::PinnedBuild->value)->get() as $mount) {
            if (! is_string($mount->selector_value) || strcasecmp($mount->selector_value, $old) !== 0) {
                continue;
            }

            $mount->forceFill(['selector_value' => $new])->save();

            Audit::record(
                action: 'component.mount_pinned',
                actorType: $actorId === null ? ActorType::System : ActorType::User,
                organisationId: $version->organisation_id,
                actorId: $actorId,
                subjectType: 'component_mount',
                subjectId: $mount->id,
                reasonCode: 'chrome_reingested',
                payload: ['from_build' => $old, 'to_build' => $new],
            );
        }
    }

    /**
     * End an upload's build when its publication was refused or failed (RM-444).
     *
     * 🛑 Nothing else would. A pipeline build has a pipeline to fail it; this row
     * would stay `running`, and one running build per version is the limit, so
     * it blocked every later upload and build of the version for good.
     *
     * Only while it is running: once the pointer has moved, the flip settled it.
     */
    private function settle(Build $build, \Throwable $failure): void
    {
        $refused = $failure instanceof CompositionRefused;

        try {
            $settled = Build::withoutGlobalScopes()->whereKey($build->id)->where('state', 'running')->update([
                ...$refused ? [] : BuildFailure::of(FailureClass::Infra, 'unexpected_error', Stage::Publish)->columns(),
                'state' => $refused ? 'success_unpublished' : 'failed',
                'finished_at' => now(),
            ]);

            if ($settled === 1 && ! $refused) {
                (new ArtifactReaper($this->store))->discard($build);
            }
        } catch (\Throwable $second) {
            // The first failure is the one to report to whoever is waiting.
            report($second);
        }
    }

    /**
     * Publish through §11.4's `PublishSource` seam.
     *
     * 🛑 §8.19.6: "The built-in runner MUST be implemented as the **first
     * consumer** of this path, not a privileged special case, so
     * bring-your-own-CI is a permanent capability rather than a deferred
     * feature."
     *
     * This is that path. The runner supplies two things an upload does not.
     * The first is a richer §8.5.24 provenance document. The second, since
     * RM-211, is the right to write a component other projects mount.
     *
     * 🛑 That second difference is a fact about the content, not a privilege
     * of the path. The runner's tree is the component's own registered
     * source, built at its repository's default branch
     * (`BuildPipeline::refFor()`), so no consuming project chose any of it.
     * It is not a different ingest, a relaxed validation or a shortcut past
     * the output contract: both doors go through `publishTree()`. A
     * bring-your-own-CI source is an upload by another name, so it is held
     * to the upload's rule.
     *
     * @param  Build|null  $existing  the pipeline's build row, when there is one
     *
     * @throws IngestRejected when the tree or the quota refuses it
     * @throws CompositionRefused when the version cannot be composed, or an
     *                            upload would write a component another
     *                            project mounts (RM-211)
     */
    public function publishFrom(PublishSource $source, ?Build $existing = null): PublishOutcome
    {
        return $this->publishTree(
            version: $source->version(),
            archivePath: $source->archivePath(),
            actorId: $source->actorId(),
            buildId: $existing instanceof Build ? $existing->id : null,
            // 🛑 RM-211: the runner builds the component's own registered
            // source; any other source is an upload by another name.
            fromComponentSource: $source instanceof RunnerArtifact,
            deliberate: $source instanceof RunnerArtifact ? $source->deliberate() : $source->actorId() !== null,
            source: $source,
        );
    }

    /**
     * Write `provenance.json` and its `build_outputs` row (§8.5.24).
     *
     * Stored beside the artifact under the build prefix, so §8.8.1's rule
     * that nothing but the build id appears in a storage key holds for it
     * too — and so a build's provenance is removed by the same
     * `deletePrefix` that removes its bytes, rather than surviving as a
     * document describing an artifact that no longer exists.
     */
    private function recordProvenance(Build $build, PublishSource $source): void
    {
        // RM-548: the image that ran, as the pipeline recorded it.
        $image = $source->provenanceFacts()['image'] ?? null;
        $image = is_array($image) ? $image : [];

        $provenance = $source instanceof RunnerArtifact
            ? Provenance::forRunner(
                build: $build,
                sources: $build->sources,
                imageReference: is_string($image['reference'] ?? null) ? $image['reference'] : '',
                imageDigest: is_string($image['digest'] ?? null) ? $image['digest'] : null,
                toolVersions: ['pipeline' => BuildPlan::PIPELINE_VERSION],
                actorId: $source->actorId(),
            )
            : Provenance::forUpload($build, $source->actorId(), $source->provenanceFacts());

        $body = $provenance->toJson();
        $key = $this->store->prefixFor($build->id).'/provenance.json';

        $this->store->put($key, $body);

        /*
         * `forceFill`, like every other write in this file: the models carry
         * a §8.2.1 `Fillable` attribute that deliberately excludes keys, so
         * `updateOrCreate` silently dropped `build_id` and the insert failed
         * on a column with no default. Mass assignment protection doing
         * exactly its job, in the one place the key is not user input.
         */
        $output = BuildOutput::query()
            ->where('build_id', $build->id)
            ->where('format', 'provenance')
            ->first() ?? new BuildOutput;

        $output->forceFill([
            'build_id' => $build->id,
            'format' => 'provenance',
            'organisation_id' => $build->organisation_id,
            'storage_key' => $key,
            'file_count' => 1,
            'total_bytes' => strlen($body),
            'content_sha256' => hash('sha256', $body),
        ])->save();
    }

    /**
     * 🛑 §8.7.9's reuse: publish a build that already exists onto another
     * project version.
     *
     * > "satisfied from an existing successful build with the same key. This
     * > is what makes one repository feeding many projects build **once**."
     *
     * The bytes are already in the store under that build's prefix, already
     * validated by the one `ArtifactIngestor`, already counted against the
     * organisation's quota. So this writes one manifest revision and flips
     * one pointer, and does **not**:
     *
     *   - **re-ingest.** There is no archive; §8.8.1 makes the artifact
     *     immutable and write-once, so re-ingesting would refuse on the
     *     existing key anyway — and ingesting the same bytes twice under two
     *     build ids would be two copies of one artifact, which is the
     *     storage cost this feature exists to avoid.
     *   - **re-charge the quota.** §8.8.10 counts organisation artifact
     *     bytes, and these bytes are already counted. A monorepo feeding
     *     forty projects must not pay forty times for one artifact.
     *   - **write provenance.** `provenance.json` already exists under that
     *     prefix and describes the build that actually ran. Writing a second
     *     one here would be a record of a build that did not happen, which
     *     is exactly what §8.5.24's document is for refusing.
     *
     * The compare-and-swap, the soft landing and the audit event are
     * `flip()`'s, unchanged — a reuse publish is a publish.
     *
     * 🛑 Never a failed build. §8.7.9 reuses an existing *successful* build,
     * and §8.7.13 says a failed contributor leaves the live composition as
     * it was; the pipeline never asks, but this is the one door a build
     * reaches a manifest through, so it refuses rather than trusts (RM-766).
     *
     * @param  string|null  $actorId  raw 16 bytes, or null when the system did it
     * @param  bool|null  $deliberate  whether a person chose to publish now; by default, whether there is an actor
     *
     * @throws \LogicException when the build failed
     */
    public function publishExistingBuild(
        ProjectVersion $version,
        Build $build,
        ?string $actorId = null,
        ?bool $deliberate = null,
    ): PublishOutcome {
        if ($build->state === 'failed') {
            throw new \LogicException('A failed build is never published (§8.7.13).');
        }

        return $this->flip(
            version: $version,
            build: $build,
            expectedManifestId: $version->published_manifest_id,
            reason: 'publish',
            actorId: $actorId,
            deliberate: $deliberate ?? $actorId !== null,
            wasPublished: $version->published,
        );
    }

    /**
     * Roll a version back to the manifest revision before the current one
     * (§8.8.5).
     *
     * 🛑 "Rollback MUST be the same pointer flip backwards, **plus a pin** that
     * blocks automatic republication until a human unpins." The pin is not
     * optional and it is not a nicety: without it the next successful build
     * immediately republishes the thing that was just rolled back, which is the
     * worst available response to somebody deciding a release was bad.
     *
     * The bytes are untouched. §8.8.5 requires the previous build to stay
     * "intact and immediately re-selectable", so a rollback writes one row and
     * moves nothing — which is also why it can be instant and why it restores
     * the previous build's bytes *exactly* rather than approximately.
     *
     * @param  string|null  $actorId  raw 16 bytes, or null when the system did it
     *
     * @throws \RuntimeException when there is no earlier revision to return to
     */
    public function rollback(ProjectVersion $version, string $reason, ?string $actorId = null): PublishOutcome
    {
        $current = $version->published_manifest_id;

        if ($current === null) {
            throw new RollbackRefused('Cannot roll back a version that is not published.');
        }

        $target = $this->revisionBefore($version, $current);

        if ($target === null) {
            throw new RollbackRefused('Cannot roll back: this version has no earlier revision whose files are still stored.');
        }

        return $this->flip(
            version: $version,
            build: $this->buildBehind($target->id),
            expectedManifestId: $current,
            reason: 'rollback',
            actorId: $actorId,
            deliberate: true,
            wasPublished: $version->published,
            manifest: $target,
            pinReason: $reason,
        );
    }

    /**
     * Release the pin a rollback left behind (§8.8.5).
     *
     * Deliberately a separate, deliberate act: "blocks automatic republication
     * **until a human unpins**". An automatic unpin on the next build would be
     * the pin not existing.
     *
     * @param  string|null  $actorId  raw 16 bytes, or null when the system did it
     */
    public function unpin(ProjectVersion $version, ?string $actorId = null): void
    {
        if (! $version->pinned) {
            return;
        }

        DB::transaction(function () use ($version, $actorId): void {
            $version->forceFill([
                'pinned' => false,
                'pinned_reason' => null,
                'pinned_at' => null,
                'pinned_by' => null,
            ])->save();

            Audit::record(
                action: 'version.unpinned',
                actorType: $actorId === null ? ActorType::System : ActorType::User,
                organisationId: $version->organisation_id,
                actorId: $actorId,
                subjectType: 'project_version',
                subjectId: $version->id,
            );
        });
    }

    /**
     * Withdraw a published version from readers, and pin it there.
     *
     * 🛑 §8.7.7: loosening a ceiling "unpublishes any version it would
     * declassify", and {@see Components::setMinAccess()} decides which. This
     * is the withdrawal, built from the pointer machinery above rather than
     * beside it:
     *
     *   - **`published` goes false under the version row's lock**, with
     *     §10.8's `serving_epoch` folded into the same statement and the
     *     routing epoch bumped after it, as {@see self::flip()} does. §8.6.2
     *     keeps `published` an axis of its own, and the resolver answers a
     *     version that is not published with a 404 on every path — which is
     *     what "unpublished" has to mean to a reader.
     *   - **The pointer stays where it is.** The published manifest is
     *     immutable (§10.4) and is still the version's last good composition,
     *     so a deliberate republish or a rollback can find it. Clearing it
     *     would be §8.6.7's wipe, which discards the history this keeps.
     *   - **The pin is §8.8.5's**, which "blocks automatic republication
     *     until a human unpins". Without it the next webhook build would
     *     publish the version again under the loosened ceiling, minutes
     *     later and with nobody deciding — the very declassification the
     *     withdrawal exists to stop. {@see self::flip()} enforces it.
     *
     * @param  string  $reasonCode  a stable code naming the cause, for the
     *                              audit chain
     * @param  string  $reason  kept as the pin's reason, for whoever unpins;
     *                          free text, so it stays on the row and out of
     *                          the chain (§8.22.5)
     * @param  string|null  $actorId  raw 16 bytes, or null when the system did it
     * @return bool whether this call withdrew the version; false when it was
     *              not published
     */
    public function unpublish(
        ProjectVersion $version,
        string $reasonCode,
        string $reason,
        ?string $actorId = null,
    ): bool {
        return DB::transaction(function () use ($version, $reasonCode, $reason, $actorId): bool {
            // §8.8.4's lock, so a publish of the same version is serialised
            // against this rather than interleaved with it.
            $locked = ProjectVersion::query()->whereKey($version->id)->lockForUpdate()->first();

            if (! $locked instanceof ProjectVersion || ! $locked->published) {
                return false;
            }

            ProjectVersion::query()->whereKey($locked->id)->update([
                'published' => false,
                'pinned' => true,
                'pinned_reason' => $reason,
                'pinned_at' => now(),
                'pinned_by' => $actorId,
                'updated_at' => now(),
                // Through the registry, so Invalidation stays the one place
                // that knows how an epoch advances (§10.8).
                'serving_epoch' => Invalidation::servingEpochIncrement(),
            ]);

            Invalidation::bumpRouting(
                projectId: $locked->project_id,
                cause: 'version pointer change',
                organisationId: $locked->organisation_id,
                actorId: $actorId,
                regenerate: false,
            );

            Audit::record(
                action: 'version.unpublished',
                actorType: $actorId === null ? ActorType::System : ActorType::User,
                organisationId: $locked->organisation_id,
                actorId: $actorId,
                subjectType: 'project_version',
                subjectId: $locked->id,
                reasonCode: $reasonCode,
                // 🛑 §8.22.5: identifiers only. The manifest is the one the
                // pointer still names — what readers were served until now.
                payload: [
                    'manifest' => $locked->published_manifest_id === null
                        ? null
                        : Uuid::toText($locked->published_manifest_id),
                ],
            );

            /*
             * §8.11.6: the sitemap and `llms.txt` list only published
             * versions, so a withdrawn one must leave them. Regenerated here,
             * where the reads already see it withdrawn, and — as at the flip —
             * a failure is reported and the withdrawal stands.
             */
            $this->regenerateSeoArtefacts($locked);

            return true;
        });
    }

    /**
     * The project a version belongs to. A soft-deleted project is not one: a
     * build that finishes after its project was deleted publishes nothing.
     *
     * One check for the two methods that need the project, so the refusal is
     * written once and reached by the first of them to ask.
     *
     * @throws \RuntimeException when the project has been deleted
     */
    private function projectOf(ProjectVersion $version): Project
    {
        $project = $version->project;

        if (! $project instanceof Project) {
            throw new \RuntimeException('A version without a project cannot be published.');
        }

        return $project;
    }

    /**
     * A project's one degenerate component, created on first publish.
     *
     * §17: "P03 creates exactly one degenerate component per project with a
     * single primary mount at `mount_path=''`, and P13 adds the write-side
     * behaviour that makes components first-class." Created lazily, on the first
     * publish that needs it, so that creating a project knows nothing of components.
     *
     * 🛑 `min_access` is snapshotted onto the mount (§8.7.7) and re-checked
     * after mount match at serve time, so a later widening of the component
     * cannot retroactively expose what was mounted under the old ceiling.
     *
     * @param  string|null  $actorId  raw 16 bytes, or null when the system did it
     * @param  bool  $fromComponentSource  true only for the built-in runner
     *
     * @throws CompositionRefused when the component the project's slug names
     *                            belongs to somebody else and §8.7.8 or §8.7.7
     *                            refuses this actor its mount, or the upload
     *                            would write a component another project
     *                            mounts (RM-211)
     */
    private function degenerateComponentFor(ProjectVersion $version, ?string $actorId, bool $fromComponentSource): Component
    {
        $project = $this->projectOf($version);

        /*
         * 🛑 An EXPLICIT mount wins, and the degenerate component
         * is only created when there is none.
         *
         * A version may already have been composed by `App\Composition\Mounts`, and
         * creating a second component beside that mount would violate §8.7.3's
         * `UNIQUE (project_version_id, mount_path_hash)` on the root.
         *
         * Read as a question about the VERSION rather than about the
         * project, because that is what §8.7.2 scopes a mount to: two
         * versions of one project may legitimately mount different
         * components, and a project-level lookup would hand the second
         * version the first version's answer.
         */
        $mounted = ComponentMount::query()
            ->where('project_version_id', $version->id)
            ->where('is_primary', true)
            ->first();

        if ($mounted instanceof ComponentMount) {
            $component = $mounted->component;

            if ($component instanceof Component) {
                $this->assertMayWrite($component, $project, $actorId, $fromComponentSource);

                return $component;
            }
        }

        $component = Component::query()->where('key', $project->slug)->first();
        $created = false;

        /*
         * 🛑 A deleted component still holds its key until the purge (RM-582).
         * Creating another under it failed with a 500 for thirty days. This
         * project's own is brought back; somebody else's is refused by name.
         */
        if (! $component instanceof Component) {
            $deleted = Component::onlyTrashed()->where('key', $project->slug)->first();

            if ($deleted instanceof Component && $deleted->canonical_project_id !== $project->id) {
                throw CompositionRefused::of(
                    CompositionRejection::ComponentKeyTaken,
                    '"'.$project->slug.'" is the key of a deleted component, held until it is purged',
                );
            }

            // This project's own, so adopted as a component just made is.
            if ($deleted instanceof Component) {
                $deleted->forceFill(['deleted_at' => null])->save();
                $component = $deleted;
                $created = true;
            }
        }

        if (! $component instanceof Component) {
            $component = new Component;
            $component->forceFill([
                'organisation_id' => $project->organisation_id,
                'key' => $project->slug,
                'name' => $project->name,
                // The component may demand no more protection than the project
                // it was created for, or its own first mount would be refused.
                'min_access' => $project->visibility->value,
                /*
                 * 🛑 RM-211: whose component this is. §10.2 makes the column
                 * the cross-reference fallback target, and for a component
                 * an upload creates that is the project it was created for;
                 * {@see self::assertMayWrite()} reads it as the one project
                 * that may write the component whoever else mounts it.
                 */
                'canonical_project_id' => $project->id,
            ])->save();

            $created = true;
        }

        if (! $created) {
            $this->assertMayWrite($component, $project, $actorId, $fromComponentSource);
        }

        $mount = ComponentMount::query()
            ->where('project_version_id', $version->id)
            ->where('component_id', $component->id)
            ->first();

        if ($mount instanceof ComponentMount) {
            return $component;
        }

        /*
         * 🛑 §8.7.8 (B-03): a component this project has never mounted is not
         * its degenerate component, whatever its key says.
         *
         * The lookup above is by key, and a project's slug is chosen by
         * whoever creates the project — so a project named after somebody
         * else's component used to have that component adopted, mounted at
         * its root and published, with no grant asked and no ceiling
         * checked, by nothing more than an upload. Adoption is now the
         * degenerate case only when it is genuinely this project's own: just
         * created above, or already mounted on one of its versions. Anything
         * else is an ordinary mount and goes through {@see Mounts::attach()},
         * where §8.7.8's grant and §8.7.7's ceiling decide it.
         *
         * An automatic publish has no actor to hold a grant, and composing a
         * project with a component it has never mounted is a decision rather
         * than a consequence, so the system is refused here rather than
         * waved through as the system is everywhere else.
         */
        if (! $created && ! $this->mountedByProject($component, $project)) {
            if ($actorId === null) {
                throw CompositionRefused::of(
                    CompositionRejection::GrantMissing,
                    'an automatic publish does not adopt '.$component->key
                        .', which this project has never mounted; mount it explicitly',
                );
            }

            $this->mounts->attach($version, $component, '', isPrimary: true, actorId: $actorId);

            return $component;
        }

        $mount = new ComponentMount;
        $mount->forceFill([
            'organisation_id' => $project->organisation_id,
            'project_version_id' => $version->id,
            'component_id' => $component->id,
            'mount_path' => '',
            'is_primary' => true,
            'min_access_snapshot' => $component->min_access->value,
        ])->save();

        return $component;
    }

    /**
     * 🛑 §8.7.8, RM-211: an upload writes a build of this component, and every
     * mount of a component selects from its builds — so writing it publishes
     * into every project that mounts it.
     *
     * A grant lets a project mount a component, which is to read it, and never to
     * write it: a project that mounted another's component, or an organisation-owned
     * one shared with others, would write with one upload what every other consumer,
     * and the owner, published on its next selection. Writing is allowed to the three
     * parties who already decide what the component's consumers see:
     *
     * - its home project (`canonical_project_id`): an upload that creates a
     *   component creates it for its own project, which goes on writing it
     *   when others mount it — sharing it is what their grants are for;
     * - anyone, while no other project mounts it, because the write then
     *   reaches nobody else;
     * - a member of its owning team, which is what §8.7.8's "a team does …
     *   own" means.
     *
     * Asked before the ingest and before any mount is written, so a refusal
     * leaves neither a build nor a mount behind.
     *
     * 🛑 **Not asked of the built-in runner.** Its tree is built from the
     * component's own registered source (`component_sources`), which no
     * consumer chooses the content of, so recording it against a component
     * other projects mount is §8.7.9's "build once" and not RM-211's harm.
     * An uploaded tree is whatever the uploader sent. This is the one
     * capability the runner has that the §8.19.6 upload API does not, and
     * it follows from where the bytes come from, not from who sent them.
     *
     * @param  bool  $fromComponentSource  true only for a `RunnerArtifact`
     *
     * @throws CompositionRefused
     */
    private function assertMayWrite(Component $component, Project $project, ?string $actorId, bool $fromComponentSource): void
    {
        if ($fromComponentSource) {
            return;
        }

        if ($component->canonical_project_id === $project->id) {
            return;
        }

        if (! $this->mountedOutside($component, $project)) {
            return;
        }

        if (
            $actorId !== null
            && $component->owner_team_id !== null
            && TeamMember::query()
                ->where('team_id', $component->owner_team_id)
                ->where('user_id', $actorId)
                ->first() instanceof TeamMember
        ) {
            return;
        }

        throw CompositionRefused::of(
            CompositionRejection::UploadIntoSharedComponent,
            $component->key.' is mounted by another project and this one may not write it; '
                .'publish it through its own project or its owning team',
        );
    }

    /**
     * Whether a version of any other project — a deleted one included — mounts
     * this component.
     *
     * 🛑 Across every organisation, unlike {@see self::mountedByProject()}:
     * the question is who would receive the build, and a tenant scope would
     * answer it only for this tenant. Deleted versions count, because their
     * mounts outlive them and a restored version would select the build.
     */
    private function mountedOutside(Component $component, Project $project): bool
    {
        return ComponentMount::withoutGlobalScopes()
            ->where('component_id', $component->id)
            ->whereNotIn(
                'project_version_id',
                ProjectVersion::withoutGlobalScopes()->select('id')->where('project_id', $project->id),
            )
            ->first() instanceof ComponentMount;
    }

    /**
     * Whether any version of this project — a deleted one included — mounts
     * this component.
     *
     * 🛑 That is what makes a component a project's own degenerate one in
     * {@see self::degenerateComponentFor()}: this path created it for the
     * project's first version, and every later version adopts it. Deleted
     * versions count because their mounts outlive them, and a project whose
     * every version had been deleted would otherwise find its own component
     * suddenly needing a grant to come back.
     *
     * A sub-select rather than a join, so the tenancy scope's
     * `organisation_id` stays unambiguous on both tables.
     */
    private function mountedByProject(Component $component, Project $project): bool
    {
        return ComponentMount::query()
            ->where('component_id', $component->id)
            ->whereIn(
                'project_version_id',
                ProjectVersion::withTrashed()->select('id')->where('project_id', $project->id),
            )
            ->first() instanceof ComponentMount;
    }

    /**
     * Persist the build and its per-format outputs from one ingest.
     *
     * Written after the ingest rather than before it so that a refused tree
     * leaves no row at all. A `queued` build row for an upload that turned out
     * to be a zip bomb is noise in every build list forever, and §8.19's build
     * history is meant to be a record of attempts to build, not of attempts to
     * upload.
     */
    /**
     * @param  string  $chromeMode  the project's §8.15.7 mode, resolved by the
     *                              caller where the project is already proven
     */
    private function recordBuild(
        ProjectVersion $version,
        Component $component,
        string $buildId,
        IngestResult $result,
        string $chromeMode,
    ): Build {
        return DB::transaction(function () use ($version, $component, $buildId, $result, $chromeMode): Build {
            // 🛑 §8.8.10: the quota is read and the bytes recorded under one
            // lock per organisation, so two uploads cannot both fit (RM-790, B11-9).
            Organisation::withoutGlobalScopes()->whereKey($version->organisation_id)->lockForUpdate()->first();
            $this->quotas->assertArtifactBytesAvailable($version->organisation_id, $result->totalBytes);

            /*
             * 🛑 Find-or-new, and the reason is §8.19.6:
             * "The built-in runner MUST be implemented as the first consumer
             * of this path, not a privileged special case."
             *
             * A direct upload has no build row until this moment, so it
             * inserts. The runner's pipeline has had one since `admit` —
             * §10.3's `inflight` unique index and the twelve `build_steps`
             * rows both need a build to point at while the build is still
             * running — so it updates. Making the runner insert a *second*
             * row here would have given it a shape the upload path does not
             * have, which is exactly the privileged special case the
             * requirement forbids.
             */
            $build = Build::withoutGlobalScopes()->find($buildId) ?? new Build;

            $build->forceFill([
                'id' => $buildId,
                'organisation_id' => $version->organisation_id,
                'project_version_id' => $version->id,
                'component_id' => $component->id,
                // Kept when the pipeline already chose one. Unique per
                // build either way: §8.7.9's cross-project content key needs
                // the fragment digests of §8.5.19, which an upload does not carry.
                'content_key' => $build->content_key ?? $this->contentKeyForUpload($buildId),
                'kind' => $build->kind ?? ($version->kind === 'preview' ? 'preview' : 'full'),
                'state' => 'running',
                'file_count' => $result->fileCount,
                'total_bytes' => $result->totalBytes,
                // Kept when the pipeline opened the row: a ten-minute build was
                // recorded as one second, and the wait estimate with it (RM-790, B13-18).
                'started_at' => $build->started_at ?? now(),

                /*
                 * 🛑 §8.15.4: "`builds.injector_version` MUST be stamped and a
                 * re-ingest job MUST ship." Without the stamp there is no way
                 * to find the artifacts still carrying an older generation of
                 * the tags — and artifacts are immutable (§8.8.1), so the only
                 * remedy is a deliberate re-ingest of a known set.
                 *
                 * Null when the build produced no HTML at all, so the re-ingest
                 * job's query does not return artifacts with nothing to do.
                 */
                'injector_version' => $result->coverage->documents() > 0
                    ? ChromeInjector::VERSION
                    : null,

                /*
                 * §8.15.4's fallback, as APPLIED. Distinct from
                 * `projects.chrome_mode`, which is what the project asked for.
                 * A project on `injected` whose artifact could not be injected
                 * serves `api_only`, and an operator asking why needs both
                 * values rather than having to infer one from the other.
                 */
                'chrome_mode_applied' => $result->coverage->appliedChromeMode($chromeMode),

                // §8.11.5: what the ingestor saw in the build's own 404.html.
                'notfound_root_absolute' => $result->notFoundRootAbsolute,

                // §8.23.3: html/index.html is DocUp's list of references, so a
                // re-ingest leaves it out and lets ingest write it again.
                'openapi_index_generated' => $result->openApiIndexGenerated ? true : null,

                'chrome_documents' => $result->coverage->documents(),
                'chrome_injected' => $result->coverage->injected(),
                'chrome_coverage' => $result->coverage->toArray(),

                /*
                 * 🛑 §8.7.16's references, as the ingest pass found them.
                 * Null rather than an empty document when a build makes
                 * none, so the common case costs a byte and the composition
                 * planner's `is_array()` check is the whole of its guard.
                 */
                'cross_references' => $result->references->isEmpty()
                    ? null
                    : $result->references->toArray(),
            ])->save();

            foreach ($result->outputs as $output) {
                $row = new BuildOutput;
                $row->forceFill([
                    'organisation_id' => $version->organisation_id,
                    'build_id' => $buildId,
                    'format' => $output->format,
                    'storage_key' => $output->storageKey,
                    'file_count' => $output->fileCount,
                    'total_bytes' => $output->totalBytes,
                    'content_sha256' => $output->contentSha256,
                ])->save();
            }

            // The manifest DocUp emitted is an output too, and recording it is
            // what lets §8.8.9's sweep know the object exists without parsing
            // storage keys to guess at it.
            $manifestOutput = new BuildOutput;
            $manifestOutput->forceFill([
                'organisation_id' => $version->organisation_id,
                'build_id' => $buildId,
                'format' => 'manifest',
                'storage_key' => $result->manifestKey,
                'file_count' => 1,
                'total_bytes' => strlen($result->manifest->encode()),
                'content_sha256' => $result->contentSha256,
            ])->save();

            /*
             * §10.10: "one row per reference in a build … Written at ingest
             * and immutable with its build." In the same transaction as the
             * build row, so a build is never visible without its references.
             */
            foreach ($result->apiReferences as $reference) {
                $row = new ApiReference;
                $row->forceFill([
                    'organisation_id' => $version->organisation_id,
                    'build_id' => $buildId,
                    'name' => $reference->name,
                    'openapi_version' => $reference->version,
                    'title' => $reference->title,
                    'operation_count' => $reference->operations,
                    'bundle_sha256' => $reference->digest(),
                    'bundle_bytes' => $reference->bytes(),
                    'advisory_findings' => $reference->findings === [] ? null : $reference->findings,
                    'nav_json' => $reference->nav === [] ? null : $reference->nav,
                    'servers' => $reference->servers === [] ? null : $reference->servers,
                ])->save();
            }

            return $build;
        });
    }

    /**
     * The content key for a direct upload (§8.7.9).
     *
     * 🛑 Derived from the build id, so it is unique by construction, and that is
     * the honest answer rather than a shortcut. §8.7.9's content key exists so
     * that "the same inputs produce the same key" and a rebuild of unchanged
     * inputs is recognised rather than repeated — but a direct upload **has no
     * inputs**. Nobody can reproduce it: the uploader could send anything, and
     * two identical uploads a week apart are not the same build in any sense
     * that matters.
     *
     * Keying it on the output bytes instead would be worse than useless. It
     * would collide two deliberate re-publishes of an unchanged tree, which
     * §8.8 explicitly expects to produce a second build, and §8.8.1's store is
     * write-once so the second could not reuse the first's prefix anyway.
     *
     * The runner computes a real content key from source commit, configuration,
     * toolchain and `env_digest`, and §8.19.6 makes it "the first consumer of this
     * path, not a privileged special case", so it supplies that key rather than this
     * method guessing one.
     */
    private function contentKeyForUpload(string $buildId): string
    {
        return hash('sha256', 'docup.upload:'.Uuid::toText($buildId));
    }

    /**
     * The one compare-and-swap, with the version row locked (§8.8.4).
     *
     * @param  Build|null  $build  the build being published, or the one behind a
     *                             rollback target; null only when a rollback
     *                             target's build row has gone
     * @param  bool  $deliberate  whether a person chose this publication; see
     *                            {@see self::publishUpload()}
     * @param  bool  $wasPublished  whether the version was being served when the
     *                              work that led here began
     * @param  ProjectVersionManifest|null  $manifest  an existing revision to
     *                                                 return to, or null to mint a new one
     * @param  string|null  $pinReason  set by a rollback; null leaves the pin alone
     */
    private function flip(
        ProjectVersion $version,
        ?Build $build,
        ?string $expectedManifestId,
        string $reason,
        ?string $actorId,
        bool $deliberate,
        bool $wasPublished,
        ?ProjectVersionManifest $manifest = null,
        ?string $pinReason = null,
    ): PublishOutcome {
        return DB::transaction(function () use (
            $version,
            $build,
            $expectedManifestId,
            $reason,
            $actorId,
            $deliberate,
            $wasPublished,
            $manifest,
            $pinReason,
        ): PublishOutcome {
            /*
             * 🛑 §8.8.4 names `SELECT … FOR UPDATE` on the version row
             * specifically. It serialises concurrent publishes of the SAME
             * version against each other while leaving every other version
             * alone — a table-level lock would make one busy project block the
             * whole installation, and no lock at all would let two builds both
             * read the old pointer and both believe they won.
             */
            $locked = ProjectVersion::query()->whereKey($version->id)->lockForUpdate()->first();

            if ($locked === null) {
                throw new \RuntimeException('The version disappeared while publishing.');
            }

            /*
             * 🛑 Not a build whose files were taken, nor a running one somebody
             * asked to stop. A wipe during a version's first build deleted part
             * of it, and the build still went live (RM-794, B11-22). The wipe
             * now asks a running build to stop, and this is where it stops.
             */
            if ($build instanceof Build && $reason !== 'rollback') {
                $now = Build::withoutGlobalScopes()->whereKey($build->id)->first(['state', 'cancel_requested_at', 'artifacts_removed_at']);

                if ($now instanceof Build && ($now->artifacts_removed_at !== null || ($now->state === 'running' && $now->cancel_requested_at !== null))) {
                    if ($now->state === 'running') {
                        Build::withoutGlobalScopes()->whereKey($build->id)->update(['state' => 'cancelled', 'finished_at' => now()]);
                    }

                    return new PublishOutcome(
                        published: false,
                        build: $build,
                        manifest: null,
                        previousManifestId: $expectedManifestId,
                    );
                }
            }

            /*
             * 🛑 §8.7.3's half that no index can enforce: "that **at least
             * one** exists, and that it sits at `mount_path=''` — MUST be
             * enforced at publish time, which fails closed when either does
             * not hold." It also re-runs §8.7.7's ceiling over every mount,
             * the backstop for a project loosened or a component tightened
             * since the mount was made.
             *
             * Here, under the version lock, for every publish: an upload, a
             * reused build and an approved held change alike. Only the upload
             * was checked, so a version loosened after a members-only
             * component was mounted was refused for an upload and accepted
             * for a reuse (RM-790, B11-21). Not for a rollback, which returns
             * to a manifest this check passed when it was published. Not for
             * a version with no mounts at all either: that is the degenerate
             * case, whose one build is its root (see recordManifestBuilds()),
             * and a reuse reaches it before any upload has given the version
             * its mount.
             */
            if ($reason !== 'rollback' && ComponentMount::query()->where('project_version_id', $locked->id)->exists()) {
                $this->mounts->assertPublishable($locked);
            }

            /*
             * 🛑 §8.8.5's pin: "blocks automatic republication until a human
             * unpins". Checked here, under the lock, because nothing else
             * did — `ProjectVersion::blocksAutomaticPublish()` described the
             * rule and had no caller (removed by RM-237, because
             * it also counted `manual`, which is not this rule), so the next
             * webhook build republished
             * the very thing a rollback had just withdrawn. It is also what
             * holds §8.7.7's withdrawal ({@see self::unpublish()}) in place.
             *
             * Automatic means that nobody chose to publish now: a webhook, a
             * schedule, a reuse, a chrome re-ingest, and 🛑 an upload or a
             * build asked for with a token, which carries its owner's id and
             * is still a push to a branch (RM-446). A person publishing
             * deliberately is not blocked — the pin records a decision, it is
             * not a lock — and a rollback, which supplies its target, is the
             * human act the pin exists to protect. `pinned` alone, and not
             * `pinned` or `manual`, because a `manual` version is §8.8.7's
             * gate's business below, and that gate stops only a change in
             * composition.
             *
             * 🛑 And nobody's work outlives a withdrawal (§8.7.7). It leaves
             * the pointer where it was, so the compare-and-swap below cannot
             * see that it happened while this build ran.
             *
             * Not a flip, so nothing is minted and nothing moves; the build
             * settles as `success_unpublished`, as it does at the gate.
             */
            $withdrawn = $wasPublished && ! $locked->published;

            if (! $manifest instanceof ProjectVersionManifest && ($withdrawn || ($locked->pinned && ! $deliberate))) {
                self::settleState($build, 'success_unpublished');

                return new PublishOutcome(
                    published: false,
                    build: $build,
                    manifest: null,
                    previousManifestId: $expectedManifestId,
                );
            }

            $expectedManifestId = ConcurrentPublish::expected($locked, $build, $expectedManifestId);

            /*
             * 🛑 §8.8.7's approval gate, before the compare-and-swap.
             *
             * > "`publish_mode` MUST default to `auto` for channel-kind
             * > versions and `manual` for release-kind versions."
             *
             * The composition is resolved first, because the gate's question
             * is "would this change what is being served" and only the
             * resolved plan can answer it. On a `manual` version with a
             * change, nothing flips: §8.8.8's drift event records exactly
             * what would have changed and the build settles as
             * `success_unpublished` — which is the state §8.8.4 already
             * gives a build whose bytes are valid and simply are not the
             * ones being served.
             *
             * Skipped entirely for a rollback, which supplies `$manifest`:
             * returning to a revision this version has already served is not
             * drift, and asking a human to approve the undo of the thing
             * they are undoing would be the gate at its most theatrical.
             */
            $plan = $manifest instanceof ProjectVersionManifest
                ? null
                : $this->planner->plan($locked, $build);

            $approved = null;

            /*
             * 🛑 RM-546 (§8.8.4): a build no mount selects is not published.
             * A mount pinned to a build, or tracking a branch an upload does
             * not carry, resolves to what is already served; a revision was
             * minted anyway, the upload reported `published` with its own id,
             * and readers saw no change, while nothing referenced the build
             * and the collector took it.
             */
            if ($plan instanceof CompositionPlan && $build instanceof Build && ! self::selects($plan, $build)) {
                self::settleState($build, 'success_unpublished');

                return new PublishOutcome(
                    published: false,
                    build: $build,
                    manifest: null,
                    previousManifestId: $expectedManifestId,
                    notSelected: true,
                );
            }

            if ($plan instanceof CompositionPlan) {
                $approved = $this->drift->approvedPending($locked);
                $gated = $approved instanceof DriftEvent
                    ? null
                    : $this->gateOnDrift($locked, $plan, $build, $expectedManifestId, $actorId);

                if ($gated instanceof PublishOutcome) {
                    return $gated;
                }
            }

            $target = $manifest ?? $this->mintManifest($locked, $build, $plan);

            /*
             * The compare-and-swap. `<=>` rather than `=` because the expected
             * value is null for a version that has never published, and `= NULL`
             * is never true in SQL — with `=` the very first publish of every
             * version would report that it had lost a race against nobody.
             */
            $affected = ProjectVersion::query()
                ->whereKey($locked->id)
                ->whereRaw('published_manifest_id <=> ?', [$expectedManifestId])
                ->update([
                    'published_manifest_id' => $target->id,
                    'previous_manifest_id' => $expectedManifestId,
                    // §8.8.6: the previous manifest stays resolvable for a
                    // bounded window, so a page loaded a second before the flip
                    // can still fetch its relative assets.
                    'soft_landing_until' => now()->addSeconds($this->softLandingSeconds()),
                    'published' => true,
                    'pinned' => $pinReason !== null ? true : $locked->pinned,
                    'pinned_reason' => $pinReason ?? $locked->pinned_reason,
                    'pinned_at' => $pinReason !== null ? now() : $locked->pinned_at,
                    'pinned_by' => $pinReason !== null ? $actorId : $locked->pinned_by,
                    'updated_at' => now(),

                    /*
                     * 🛑 §10.8's `serving_epoch`, folded into THIS statement
                     * rather than bumped beside it. §8.8.4 requires publication
                     * to be "a **single** compare-and-swap row update", and
                     * §10.8 gives this epoch a staleness bound of "0 (CAS)" —
                     * both of which are literally true only if the pointer and
                     * the epoch are the same write. A second UPDATE in the same
                     * transaction was close enough to be tempting and is not
                     * what either requirement says.
                     *
                     * The expression comes from the registry, so Invalidation
                     * remains the only place that knows how an epoch advances.
                     */
                    'serving_epoch' => Invalidation::servingEpochIncrement(),
                ]);

            if ($affected === 0) {
                /*
                 * 🛑 Another build won. §8.8.4: this build terminates as
                 * `success_unpublished` — not failed. Its artifacts stay stored
                 * and selectable, which is what makes a later rollback to it
                 * possible.
                 */
                self::settleState($build, 'success_unpublished');

                return new PublishOutcome(
                    published: false,
                    build: $build,
                    manifest: $target,
                    previousManifestId: $expectedManifestId,
                );
            }

            $this->recordFlip($locked, $build, $target, $expectedManifestId, $reason, $actorId, $plan, $approved);

            /*
             * 🛑 §8.8.7's snapshot-on-promote (RM-553): each publication of a
             * release pins every other component's mount to the build it now
             * serves, so a shipped release never drifts as those components
             * build again. Nothing called it, and one approval, or
             * publish_mode=auto, moved them to whatever was newest. The
             * component being published keeps its selector: a release is
             * updated by uploading to it and approving the upload (§8.8.7's
             * gate), which a pin of its own would end. Inside the flip's
             * transaction, so a release is never published unpinned.
             */
            if ($locked->kind === 'release') {
                $this->promotion->pinMounts($locked, $actorId, $build?->component_id);
            }

            return new PublishOutcome(
                published: true,
                build: $build,
                manifest: $target,
                previousManifestId: $expectedManifestId,
            );
        });
    }

    /**
     * What a flip that moved the pointer records, inside its transaction:
     * the build's state, the routing epoch, the drift record, the pointer
     * event, the audit entry and §8.11.6's generated files.
     *
     * Only for the flip that won the compare-and-swap. One that lost changed
     * nothing, and none of this may describe it.
     *
     * @param  string|null  $expectedManifestId  the manifest the pointer moved from
     * @param  CompositionPlan|null  $plan  null for a rollback, which supplies its target
     * @param  DriftEvent|null  $approved  the approval this flip spends, if any
     */
    private function recordFlip(
        ProjectVersion $locked,
        ?Build $build,
        ProjectVersionManifest $target,
        ?string $expectedManifestId,
        string $reason,
        ?string $actorId,
        ?CompositionPlan $plan,
        ?DriftEvent $approved,
    ): void {
        self::settleState($build, 'published');

        /*
         * 🛑 §10.8: a version pointer change bumps the **routing** epoch
         * too. `serving_epoch` already moved, inside the compare-and-swap
         * above; this is the other half.
         *
         * `routing_epoch` is "0 (in key)" because it is part of the
         * resolution cache key, so a bump addresses different keys and no
         * stale entry exists to be read — §8.9.10's own words: "A failed CDN
         * purge then degrades to stale public HTML for `max-age`, never to
         * wrong routing."
         *
         * Only in this branch, the one that moved the pointer. A build that
         * lost the compare-and-swap changed nothing, and bumping an epoch
         * for it would flush every reader's resolution cache to reflect a
         * flip that did not happen.
         */
        Invalidation::bumpRouting(
            projectId: $locked->project_id,
            cause: 'version pointer change',
            organisationId: $locked->organisation_id,
            actorId: $actorId,
            // The publish regenerates §8.11.6's files itself (RM-562).
            regenerate: false,
        );

        /*
         * §8.8.8's other half: an automatic publication is recorded too,
         * so §18.25's assumption stays falsifiable whichever way
         * operators use the gate.
         */
        if ($plan instanceof CompositionPlan) {
            if ($approved instanceof DriftEvent) {
                // The approval is spent: it names the revision it let
                // through, so the next change needs its own.
                $this->drift->settle($approved, $target->id);
            } elseif ($expectedManifestId !== null) {
                /*
                 * 🛑 Only a publication that REPLACED something can
                 * have drifted. A first publication has nothing to
                 * compare against, so every mount would read as
                 * changed-from-nothing — a row that says only "this
                 * version was published", which `version_pointer_events`
                 * already says and says better.
                 */
                $changes = $this->drift->changes($locked, $plan);

                if ($changes !== []) {
                    $this->drift->record($locked, $changes, 'auto', $target->id, $actorId);
                }
            }
        }

        $event = new VersionPointerEvent;
        $event->forceFill([
            'organisation_id' => $locked->organisation_id,
            'project_version_id' => $locked->id,
            'from_manifest_id' => $expectedManifestId,
            'to_manifest_id' => $target->id,
            'from_build_id' => $expectedManifestId === null
                ? null
                : $this->buildBehind($expectedManifestId)?->id,
            'to_build_id' => $build?->id,
            'reason' => $reason,
            'actor_id' => $actorId,
        ])->save();

        Audit::record(
            action: $reason === 'rollback' ? 'version.rolled_back' : 'version.published',
            actorType: $actorId === null ? ActorType::System : ActorType::User,
            organisationId: $locked->organisation_id,
            actorId: $actorId,
            subjectType: 'project_version',
            subjectId: $locked->id,
            // 🛑 §8.22.5: identifiers only. No slugs, no file names, no
            // actor labels — the chain hashes what is here, and anything
            // erasure must later tombstone cannot be inside a hash.
            payload: [
                'manifest_revision' => $target->revision,
                'from_manifest' => $expectedManifestId === null ? null : Uuid::toText($expectedManifestId),
                'to_manifest' => Uuid::toText($target->id),
                'build' => $build === null ? null : Uuid::toText($build->id),
            ],
        );

        /*
         * 🛑 §8.11.6: `robots.txt`, `sitemap.xml`, `llms.txt` and
         * `llms-full.txt` are "written **at pointer flip**", and this is
         * the pointer flip — the one branch that moved it.
         *
         * After the epoch bump and inside the same transaction as the
         * flip, so a reader can never see the new pointer with the old
         * sitemap. §8.11.6's store is deliberately separate from the
         * build tree (§8.8.1's write-once is untouched), which is what
         * makes writing here safe: nothing immutable is being altered.
         *
         * 🛑 Failure here does **not** fail the publish. A sitemap is a
         * courtesy to a crawler; the documentation is the product. A
         * publish refused because a generated file could not be written
         * would be a reader losing a page over a robot's convenience, so
         * the error is reported and the flip stands.
         */
        $this->regenerateSeoArtefacts($locked);

        /*
         * §8.16.5: the index still names the build this one replaced. Asked for
         * once the flip is committed, so the pass reads the new pointer, and
         * reported when it cannot be asked for: the hourly pass finds it too.
         */
        $projectId = $locked->project_id;

        DB::afterCommit(static function () use ($projectId): void {
            try {
                dispatch(new IndexPublishedProject($projectId));
            } catch (\Throwable $failure) {
                report($failure);
            }
        });
    }

    /**
     * §8.11.6's four files, regenerated for every mount of the project.
     *
     * 🛑 After the publish commits, never inside it (RM-651, RM-654). Inside,
     * the rebuild read project_versions through the transaction's snapshot
     * while reading the project row fresh, so a visibility change committed in
     * between left a sitemap and llms.txt listing a now-private version under
     * the new epoch; and a rebuild that ran out of memory rolled the publish
     * back, so a large project could not publish. Scheduled as an access
     * change schedules it, so a failure is reported and never undoes the
     * publish.
     */
    private function regenerateSeoArtefacts(ProjectVersion $version): void
    {
        RegenerateAfterAuthorisation::schedule((string) $version->project_id);
    }

    /**
     * Create the next immutable manifest revision for a version (§8.8.3).
     *
     * The degenerate case: one component, one primary mount at
     * `mount_path=''`. The *shape* is the real one — a list of mounts, each
     * naming the build that serves it — because §8.8.3 applies "from the first
     * phase that serves anything" and widening a degenerate manifest later is a
     * data change, while replacing a build pointer with a manifest pointer is
     * the un-retrofittable one.
     */
    /**
     * 🛑 §8.8.7's gate, answered: publish, or record and stop.
     *
     * Returns a non-published outcome when the version is `manual` and the
     * composition has changed; null when the publish may proceed.
     */
    private function gateOnDrift(
        ProjectVersion $locked,
        CompositionPlan $plan,
        ?Build $build,
        ?string $expectedManifestId,
        ?string $actorId,
    ): ?PublishOutcome {
        if ($this->drift->permitsAutomaticPublication($locked)) {
            return null;
        }

        /*
         * 🛑 The first publication of a version is never drift. There is
         * nothing to drift from, and gating it would leave a release-kind
         * version unable to publish at all without approving a change from
         * nothing to something.
         */
        if ($expectedManifestId === null) {
            return null;
        }

        $changes = $this->drift->changes($locked, $plan);

        if ($changes === []) {
            return null;
        }

        $this->drift->record($locked, $changes, 'pending', null, $actorId);

        self::settleState($build, 'success_unpublished');

        return new PublishOutcome(
            published: false,
            build: $build,
            manifest: null,
            previousManifestId: $expectedManifestId,
            awaitingApproval: true,
        );
    }

    private function mintManifest(
        ProjectVersion $version,
        ?Build $build,
        ?CompositionPlan $plan = null,
    ): ProjectVersionManifest {
        $highest = ProjectVersionManifest::query()
            ->where('project_version_id', $version->id)
            ->max('revision');

        // max() returns null for a version with no manifests yet, so the first
        // revision is 1. Narrowed rather than cast, because `(int) $mixed` is
        // the kind of thing that turns a surprise into a zero — and revision 0
        // would collide with the next publish on the unique index.
        $revision = 1 + (is_numeric($highest) ? (int) $highest : 0);

        /*
         * 🛑 The composition is **resolved**, not assumed.
         *
         * Until this phase every mount pointed at the build that had just
         * finished, which was true because a version had one mount. With
         * several, each mount runs its own §8.7.5 selector — and the planner
         * is also where §8.7.14's collisions are refused, §8.7.6's navigation
         * is spliced and §8.7.16's cross-reference map is built, because all
         * four are answers about the same list of mounts and computing them
         * apart is how they come to disagree.
         *
         * A refusal here propagates out of `flip()`'s transaction, so a
         * composition that cannot publish leaves the live one serving
         * untouched — §8.7.20's first sentence, obtained by doing the work
         * inside the transaction rather than by remembering to undo it.
         */
        $plan ??= $this->planner->plan($version, $build);

        return DB::transaction(function () use ($version, $build, $revision, $plan): ProjectVersionManifest {
            $manifest = new ProjectVersionManifest;
            $manifest->forceFill([
                'organisation_id' => $version->organisation_id,
                'project_version_id' => $version->id,
                'revision' => $revision,
                'mounts_json' => [
                    'schema' => 'docup.version-manifest/2',
                    'mounts' => $plan->toManifestMounts(),

                    /*
                     * §8.7.15's generated redirects live in the manifest
                     * rather than in `redirect_rules`, and the reason is
                     * rollback. A shadowed path exists because of THIS
                     * composition; returning to the previous manifest must
                     * take the redirects with it, and a project-scoped rule
                     * table would leave them behind, pointing at a mount
                     * that is no longer there.
                     */
                    'shadow_redirects' => $plan->shadowRedirects,
                    'shadow_overflow' => $plan->shadowOverflow,
                ],
                'nav_json' => [
                    'schema' => 'docup.version-nav/1',
                    'nodes' => array_map(
                        static fn (NavNode $node): array => $node->toArray(),
                        $plan->nav,
                    ),
                ],
                'xref_json' => ['schema' => 'docup.xref-map/1', 'components' => $plan->xref],
            ])->save();

            $this->recordManifestBuilds($manifest, $plan, $build);
            $this->recordLinkIssues($manifest, $plan);
            $this->recordResolutions($manifest, $version, $plan);

            return $manifest;
        });
    }

    /**
     * `manifest_builds`, one row per mount that resolved (§10.4).
     *
     * 🛑 One per **component**, which is what makes §8.7.21's "which commit
     * of which repository produced any URL" answerable by a join rather than
     * by parsing the manifest document. The document is the serving path's
     * copy; these rows are the auditor's index, and §8.8.9's sweep reads them
     * to learn which builds a manifest still needs.
     */
    private function recordManifestBuilds(
        ProjectVersionManifest $manifest,
        CompositionPlan $plan,
        ?Build $build,
    ): void {
        /*
         * 🛑 Keyed by COMPONENT, because `UNIQUE (manifest_id,
         * component_id)` is. Keyed by build id this guard looked right and
         * let a second row through whenever the build passed to `flip()`
         * was a different build of a component a mount had already
         * resolved — which is every republication of a version whose
         * contributor has built since.
         */
        $recorded = [];

        foreach ($plan->mounts as $mount) {
            $resolved = $mount->resolution->build;

            if (! $resolved instanceof Build || isset($recorded[$resolved->component_id])) {
                continue;
            }

            $recorded[$resolved->component_id] = true;

            $link = new ManifestBuild;
            $link->forceFill([
                'organisation_id' => $manifest->organisation_id,
                'manifest_id' => $manifest->id,
                'component_id' => $resolved->component_id,
                'build_id' => $resolved->id,
            ])->save();
        }

        /*
         * A version with no mounts at all still records the build it
         * published, which is the degenerate case a direct upload reaches
         * before its degenerate mount exists. Guarded on `$recorded` so the
         * composed case does not write a duplicate.
         */
        if ($build instanceof Build && ! isset($recorded[$build->component_id])) {
            $link = new ManifestBuild;
            $link->forceFill([
                'organisation_id' => $manifest->organisation_id,
                'manifest_id' => $manifest->id,
                'component_id' => $build->component_id,
                'build_id' => $build->id,
            ])->save();
        }
    }

    /**
     * 🛑 §8.7.16's link issues, written beside a manifest that publishes
     * anyway.
     *
     * > "Unresolved references MUST be recorded as publish-time link issues
     * > that **never fail a build and never block a publish**."
     *
     * So this runs after the manifest row exists and throws nothing. The rows
     * carry no uniqueness to violate, deliberately: a second identical issue
     * is cheaper than a publish that fails on recording one.
     */
    private function recordLinkIssues(ProjectVersionManifest $manifest, CompositionPlan $plan): void
    {
        foreach ($plan->linkIssues as $issue) {
            $row = new ManifestLinkIssue;
            $row->forceFill([
                'organisation_id' => $manifest->organisation_id,
                'manifest_id' => $manifest->id,
                'component_id' => $issue['component_id'],
                'source_path' => $issue['source_path'],
                'target_component_key' => $issue['target_component_key'],
                'target_path' => $issue['target_path'],
                'kind' => $issue['kind'],
            ])->save();
        }
    }

    /**
     * 🛑 §8.8.8: "Every selector resolution MUST be recorded as an
     * append-only row."
     *
     * Every one, including the resolutions that changed nothing and the ones
     * that resolved to nothing. A table that recorded only the interesting
     * cases could not answer "what did this mount resolve to on 4 March",
     * because the absence of a row would mean both "unchanged" and "not
     * asked".
     */
    private function recordResolutions(
        ProjectVersionManifest $manifest,
        ProjectVersion $version,
        CompositionPlan $plan,
    ): void {
        foreach ($plan->mounts as $mount) {
            $resolution = $mount->resolution;

            $row = new MountResolution;
            $row->forceFill([
                'organisation_id' => $manifest->organisation_id,
                'project_version_id' => $version->id,
                'component_mount_id' => $mount->mount->id,
                'component_id' => $mount->component->id,
                'selector_kind' => $resolution->kind->value,
                'selector_value' => $resolution->value,
                'mirror_fallback' => $resolution->fallback?->value,
                'resolved_label' => $resolution->label,
                'resolved_ref' => $resolution->ref,
                'resolved_commit_sha' => $resolution->commitSha,
                'build_id' => $resolution->build?->id,
                'outcome' => $resolution->outcome->value,
                'manifest_id' => $manifest->id,
            ])->save();
        }
    }

    /**
     * The manifests served beneath the current one, newest first, from the
     * version's pointer events: a publish puts one on top, a rollback takes
     * off the one it withdrew, and a collector repoint replaces the top.
     * Null when the version has no events to read.
     *
     * @param  string  $current  raw 16 bytes
     * @return list<string>|null raw 16 bytes each
     */
    private function servedBeneath(ProjectVersion $version, string $current): ?array
    {
        $events = DB::table('version_pointer_events')
            ->where('project_version_id', $version->id)
            ->orderBy('created_at')
            ->orderBy('id')
            ->get(['reason', 'to_manifest_id']);

        if ($events->isEmpty()) {
            return null;
        }

        $stack = [];

        foreach ($events as $event) {
            $to = is_string($event->to_manifest_id) ? $event->to_manifest_id : null;

            if ($event->reason === 'rollback') {
                // Off with what was withdrawn, down to what it returned to.
                while ($stack !== [] && end($stack) !== $to) {
                    array_pop($stack);
                }

                if ($stack === [] && $to !== null) {
                    $stack[] = $to;
                }

                continue;
            }

            if ($event->reason === 'gc_repoint') {
                array_pop($stack);
            }

            if ($to !== null) {
                $stack[] = $to;
            }
        }

        if (end($stack) !== $current) {
            return null;
        }

        array_pop($stack);

        return array_reverse(array_values(array_filter($stack, static fn (string $id): bool => $id !== $current)));
    }

    /** The manifest, if every build it names still has its files (§8.8.9). */
    private function withFiles(string $manifestId): ?ProjectVersionManifest
    {
        return ProjectVersionManifest::query()
            ->whereKey($manifestId)
            ->whereNotExists(static fn (Builder $gone): Builder => $gone
                ->selectRaw('1')
                ->from('manifest_builds')
                ->join('builds', 'builds.id', '=', 'manifest_builds.build_id')
                ->whereColumn('manifest_builds.manifest_id', 'project_version_manifests.id')
                ->whereNotNull('builds.artifacts_removed_at'))
            ->first();
    }

    /**
     * The revision immediately before a given manifest, for a rollback target.
     *
     * By revision order rather than by `previous_manifest_id`, which is the
     * soft-landing pointer and is overwritten on every flip. Two publishes after
     * a bad release, `previous_manifest_id` names the bad release — rolling back
     * to it would be rolling forward.
     *
     * The current revision is read in the same statement. A manifest is
     * never deleted on its own (§10.4), so the only way it can be missing is
     * its version's deletion, and then the comparison with NULL selects no
     * row: the same answer as a version with one revision, from one query.
     *
     * 🛑 And from what was actually served, not from revision numbers alone
     * (RM-539, §8.8.5). Publish 1, 2 and 3; roll 3 back to 2; publish 4; roll
     * back again: the highest revision below 4 is 3, the release already
     * withdrawn as bad, while readers were last served 2. The version's
     * pointer events say what was served and what a rollback withdrew, so the
     * target is the newest manifest still served beneath the current one,
     * with its files stored. A version with no events falls back to the
     * revision rule.
     *
     * @param  string  $manifestId  raw 16 bytes
     */
    private function revisionBefore(ProjectVersion $version, string $manifestId): ?ProjectVersionManifest
    {
        $served = $this->servedBeneath($version, $manifestId);

        if ($served !== null) {
            foreach ($served as $candidate) {
                $target = $this->withFiles($candidate);

                if ($target instanceof ProjectVersionManifest) {
                    return $target;
                }
            }

            return null;
        }

        return ProjectVersionManifest::query()
            ->where('project_version_id', $version->id)
            ->where('revision', '<', function (Builder $current) use ($manifestId): void {
                $current->select('revision')->from('project_version_manifests')->where('id', $manifestId);
            })
            // §8.8.9: a revision whose files have gone cannot be returned to.
            ->whereNotExists(static fn (Builder $gone): Builder => $gone
                ->selectRaw('1')
                ->from('manifest_builds')
                ->join('builds', 'builds.id', '=', 'manifest_builds.build_id')
                ->whereColumn('manifest_builds.manifest_id', 'project_version_manifests.id')
                ->whereNotNull('builds.artifacts_removed_at'))
            ->orderByDesc('revision')
            ->first();
    }

    /**
     * The build a manifest resolved to, in the degenerate single-component case.
     *
     * Null-tolerant throughout, because §10.4 lets a manifest outlive the build
     * row it named: `manifest_builds` cascades on build deletion, and §8.8.9's
     * sweep can remove a build whose artifacts have aged out. A pointer event
     * that cannot name a build id is still a true record of a manifest flip,
     * which is the thing §8.8.3 makes authoritative.
     *
     * Asked by manifest id, because the link row is keyed on it and the
     * manifest itself is never needed: reading it first only added a query
     * and a null case no caller could reach.
     *
     * @param  string  $manifestId  raw 16 bytes
     */
    private function buildBehind(string $manifestId): ?Build
    {
        $link = ManifestBuild::query()->where('manifest_id', $manifestId)->first();

        return $link === null ? null : Build::query()->whereKey($link->build_id)->first();
    }

    /** Whether any mount the plan resolves serves this build. */
    private static function selects(CompositionPlan $plan, Build $build): bool
    {
        foreach ($plan->mounts as $resolved) {
            if ($resolved->resolution->build?->id === $build->id) {
                return true;
            }
        }

        return false;
    }

    /**
     * 🛑 Settle a build's state, without re-dating one that has finished
     * (RM-545, §8.7.5, §8.7.9).
     *
     * A build belongs to a component and is shared by every version that
     * mounts it. Publishing or rolling back one version rewrote the row's
     * state and `finished_at`, so a rollback to Monday's build made it
     * Wednesday's, and another project tracking the newest build went back to
     * Monday's content at its next publish; and a build refused for one
     * version became `success_unpublished` while another still served it.
     * So a finished build keeps its time, and only moves from
     * `success_unpublished` to `published`, never back.
     */
    private static function settleState(?Build $build, string $state): void
    {
        if (! $build instanceof Build) {
            return;
        }

        if (! in_array($build->state, ['published', 'success_unpublished'], true) || $build->finished_at === null) {
            $build->forceFill(['state' => $state, 'finished_at' => now()])->save();

            return;
        }

        if ($state === 'published' && $build->state === 'success_unpublished') {
            $build->forceFill(['state' => 'published'])->save();
        }
    }

    private function softLandingSeconds(): int
    {
        $seconds = config('artifacts.soft_landing_seconds');

        return is_numeric($seconds) ? (int) $seconds : 300;
    }
}
