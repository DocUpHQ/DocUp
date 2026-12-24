<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Versions;

use App\Access\ReaderPolicies;
use App\Artifacts\ArtifactReaper;
use App\Artifacts\LiveBuilds;
use App\Artifacts\Quotas;
use App\Audit\ActorType;
use App\Audit\Audit;
use App\Auth\AccessLevel;
use App\Auth\Providers\ReaderCredentials;
use App\Automation\AutomationAction;
use App\Automation\AutomationEngine;
use App\Builds\RebuildAfterMove;
use App\Composition\Navigation\LayoutTree;
use App\Domains\DomainRefused;
use App\Domains\Domains;
use App\Domains\SharedOrigin;
use App\Models\Build;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Models\VersionPreview;
use App\Previews\PreviewVersions;
use App\Support\Invalidation;
use App\Support\Uuid;
use Illuminate\Support\Facades\DB;

/**
 * §8.6.6's rename and §8.6.7's bulk operations — the write side an operator
 * reaches.
 *
 * > "Slugs MUST be editable, 🛑 MUST NOT collide with any reserved segment
 * > (`_`, a language code, a collection alias), and a renamed slug MUST
 * > leave a working 301 behind it."
 *
 * > "The system MUST support bulk version activate/deactivate and a 'wipe
 * > version' action that discards artifacts while retaining the version
 * > row."
 *
 * 🛑 **The 301 is written in the same transaction as the rename.** A rename
 * that committed and a history row that did not is a URL that 404s for
 * everyone who had the old link — which is the entire failure the
 * requirement exists to prevent, arriving by a different route.
 */
final readonly class VersionOperations
{
    /**
     * @param  ArtifactReaper  $reaper  discards a build's bytes
     * @param  ChannelResolver  $channels  `latest` and `stable`, derived (§8.6.4)
     * @param  DefaultVersionPointer  $defaultPointer  the project's default version pointer
     *                                                 (§8.6.14)
     */
    public function __construct(
        /*
         * 🛑 A reaper, not a store. §8.8.2 gives the artifact tree one
         * write path and deletion is a write; this class tried holding a
         * store directly and the architecture test refused it, rightly —
         * a version wipe and §8.8.9's collector are two callers of one
         * operation, and two copies of it would be two places that know
         * how a build's bytes are addressed.
         */
        private ArtifactReaper $reaper,
        private ChannelResolver $channels = new ChannelResolver,
        private DefaultVersionPointer $defaultPointer = new DefaultVersionPointer,
        private SlugReservations $slugs = new SlugReservations,
    ) {}

    /**
     * Create a version by hand (§8.6, §8.19.1).
     *
     * 🛑 **The manual counterpart to {@see RefSync}, which is how versions
     * normally appear.** A version tracking a git ref is discovered; one created
     * here is not, and the difference is `ref_name` being null — a version with
     * no ref is never reconciled away when a branch disappears (§8.6.9), which
     * is what makes it usable as the target of a §8.19.6 direct artifact upload
     * from somebody else's CI. That is the case this method exists for.
     *
     * 🛑 The slug rules are {@see self::rename()}'s, asked in the same order and
     * for the same reasons: refused rather than normalised, because an operator
     * who typed `Release 2.0` and silently got `release-2.0` has a slug they did
     * not choose in URLs they will quote.
     *
     * @param  string  $kind  `channel` or `release`; §8.20.1's `preview` is refused
     * @param  string|null  $actorId  raw 16 bytes, or null when the system did it
     * @param  string|null  $id  raw 16 bytes: an id the import preserves (§8.21.3); null mints one
     * @param  string|null  $publishMode  `auto` or `manual`, carried by an import (RM-678); null,
     *                                    or anything else, takes the kind's default (§8.8.7)
     *
     * @throws VersionRefused
     */
    public function create(
        Project $project,
        string $slug,
        string $kind = 'channel',
        string $language = 'en',
        bool $active = true,
        bool $listed = true,
        ?string $actorId = null,
        ?string $id = null,
        ?string $publishMode = null,
    ): ProjectVersion {
        if (! in_array($kind, ['channel', 'release'], true)) {
            throw VersionRefused::of(VersionRejection::KindNotCreatable, $kind);
        }

        $normalised = VersionSlug::normalise($slug);

        if ($normalised !== $slug) {
            throw VersionRefused::of(VersionRejection::SlugNotNormalised, 'try "'.$normalised.'"');
        }

        if (VersionSlug::isReserved($normalised)) {
            throw VersionRefused::of(VersionRejection::SlugReserved, $normalised);
        }

        // §8.2.8: a deleted version's address counts as taken.
        if ($this->slugs->isTaken($project->id, $language, $normalised)) {
            throw VersionRefused::of(VersionRejection::SlugTaken, $normalised);
        }

        // §8.8.10 (RM-272): after the slug checks, so a typo is reported as a
        // typo even on a full project.
        $quotas = app(Quotas::class);

        if (! $quotas->versionSlotAvailable($project->id)) {
            throw VersionRefused::of(VersionRejection::QuotaExceeded, 'versions per project: '.$quotas->versionLimit());
        }

        $publishMode = in_array($publishMode, ['auto', 'manual'], true) ? $publishMode : ProjectVersion::defaultPublishModeFor($kind);

        return DB::transaction(function () use ($project, $normalised, $kind, $language, $active, $listed, $actorId, $id, $publishMode): ProjectVersion {
            $version = new ProjectVersion;

            $version->forceFill([
                // RM-675 (§8.21.3): a preserved id is the row's from birth; see Projects::create().
                'id' => $id ?? Uuid::v7(),
                'organisation_id' => $project->organisation_id,
                'project_id' => $project->id,
                'slug' => $normalised,
                'kind' => $kind,
                'language' => $language,
                'active' => $active,
                'listed' => $listed,
                /*
                 * 🛑 Not `visibility`, deliberately. §10.4 defaults a version to
                 * the strictest level and §12.3 evaluates the project's own
                 * visibility first anyway, so taking a level from the caller
                 * here would be a second place a version can be made public —
                 * one that bypasses §8.2.10's kill switch being the single
                 * switch. Widening a version is its own call.
                 */
                'publish_mode' => $publishMode,
            ])->save();

            Audit::record(
                action: 'version.created',
                actorType: $actorId === null ? ActorType::System : ActorType::User,
                organisationId: $project->organisation_id,
                actorId: $actorId,
                subjectType: 'project_version',
                subjectId: $version->id,
                payload: ['slug' => $normalised, 'kind' => $kind, 'language' => $language],
            );

            /*
             * 🛑 §8.6.4's channels are recomputed, because a new version can
             * become `stable` or `latest` the moment it exists — and the
             * pointer is what the flyout and `/en/stable/` resolve through.
             * Omitting this would leave a project whose newest release is not
             * the one `stable` points at until something else happened to
             * trigger a resolve.
             */
            $this->reconcilePointers($version, $actorId);

            Invalidation::bumpRouting(
                projectId: (string) $project->id,
                cause: 'version_created',
                organisationId: (string) $project->organisation_id,
                actorId: $actorId,
            );

            return $version;
        });
    }

    /**
     * §8.6.6: rename a version, leaving a 301 behind.
     *
     * 🛑 What names the version by its slug goes with it, in the same
     * transaction (§12.3, RM-432): access rules, share links and reader tokens,
     * and the project's own version order. Otherwise a rename lifts a rule.
     *
     * @param  string|null  $actorId  raw 16 bytes, or null when the system did it
     * @param  bool  $mayChangeAccess  whether the actor may also change who can
     *                                 read (`project.visibility.update`), and so
     *                                 may take a slug an access rule already names
     *
     * @throws VersionRefused
     */
    public function rename(ProjectVersion $version, string $slug, ?string $actorId = null, bool $mayChangeAccess = false): ProjectVersion
    {
        $normalised = VersionSlug::normalise($slug);

        if ($normalised !== $slug) {
            /*
             * 🛑 Refused rather than silently normalised. An operator who
             * typed `Release 2.0` and got `release-2.0` without being told
             * has a slug they did not choose in URLs they will quote; one
             * who is told can decide. The automatic path (`RefSync`) goes
             * through `VersionSlug::fromRef()` and never reaches here.
             */
            throw VersionRefused::of(
                VersionRejection::SlugNotNormalised,
                'try "'.$normalised.'"',
            );
        }

        if (VersionSlug::isReserved($normalised)) {
            throw VersionRefused::of(VersionRejection::SlugReserved, $normalised);
        }

        if ($normalised === $version->slug) {
            return $version;
        }

        // §8.2.8: a deleted version's address counts as taken.
        if ($this->slugs->isTaken($version->project_id, $version->language, $normalised, $version->id)) {
            throw VersionRefused::of(VersionRejection::SlugTaken, $normalised);
        }

        $policies = app(ReaderPolicies::class);

        if (! $mayChangeAccess && $policies->renameWouldChangeAccess($version, $normalised)) {
            throw VersionRefused::of(VersionRejection::SlugNamedByRule, $normalised);
        }

        $previous = $version->slug;

        DB::transaction(function () use ($version, $normalised, $previous, $actorId, $policies): void {
            /*
             * 🛑 The history row FIRST, and the unique key is why the order
             * is safe either way: `version_slug_history_unique` is
             * (project, language, slug), so a slug being freed by this very
             * rename could already be in the table from an earlier one. The
             * upsert displaces it, because a former slug points at exactly
             * one version and the most recent claim is the right one.
             */
            DB::table('project_version_slug_history')->upsert(
                [[
                    'id' => Uuid::v7(),
                    'organisation_id' => $version->organisation_id,
                    'project_id' => $version->project_id,
                    'project_version_id' => $version->id,
                    'language' => $version->language,
                    'slug' => $previous,
                    'created_at' => now(),
                ]],
                ['project_id', 'language', 'slug'],
                ['project_version_id', 'created_at'],
            );

            /*
             * 🛑 And the NEW slug is removed from the history, because a
             * version reclaiming a slug it once had must not redirect to
             * itself. §8.11.3's runtime hop cap would catch the loop; a
             * redirect that is caught by a hop cap is still a redirect
             * nobody should have served.
             */
            DB::table('project_version_slug_history')
                ->where('project_id', $version->project_id)
                ->where('language', $version->language)
                ->where('slug', $normalised)
                ->delete();

            $version->forceFill(['slug' => $normalised])->save();

            $policies->followRename($version, $previous, $actorId);
            app(ReaderCredentials::class)->followRename($version, $previous);
            app(Domains::class)->followVersionRename($version->project_id, $previous, $normalised, $actorId);
            self::renameInOrder($version, $previous);

            /*
             * §10.8: a version's URL changed, so every resolution cache
             * entry keyed on the old routing epoch is addressing a URL that
             * no longer exists. `version pointer change` is one of the four
             * causes the registry names, and the registry is the only thing
             * that knows how an epoch advances.
             */
            Invalidation::bumpRouting(
                projectId: $version->project_id,
                cause: 'version pointer change',
                organisationId: $version->organisation_id,
                actorId: $actorId,
            );

            // RM-403: a site built for the old address is built for the new one.
            RebuildAfterMove::schedule($version->project_id, $actorId);
        });

        Audit::record(
            action: 'version.renamed',
            actorType: $actorId === null ? ActorType::System : ActorType::User,
            organisationId: $version->organisation_id,
            actorId: $actorId,
            subjectType: 'project_version',
            subjectId: $version->id,
            payload: ['from' => $previous, 'to' => $normalised, 'language' => $version->language],
        );

        return $version;
    }

    /**
     * The project's own version order (§8.6.9) names slugs too. The version
     * keeps its place, or `stable` could move because of a rename.
     */
    private static function renameInOrder(ProjectVersion $version, string $previous): void
    {
        $project = $version->project;
        $order = ExplicitVersionOrder::slugsOf($project?->version_order);

        if (! $project instanceof Project || ! in_array($previous, $order, true)) {
            return;
        }

        $shared = ProjectVersion::query()
            ->where('project_id', $version->project_id)
            ->where('slug', $previous)
            ->exists();

        $project->forceFill(['version_order' => ExplicitVersionOrder::slugsOf(array_merge(...array_map(
            static fn (string $slug): array => $slug === $previous ? [$version->slug, ...($shared ? [$previous] : [])] : [$slug],
            $order,
        )))])->save();
    }

    /**
     * §8.6.7's bulk activate/deactivate.
     *
     * 🛑 One audit event per version, not one for the batch. An operator
     * deactivating forty versions has made forty decisions a reader will
     * notice, and §8.22's chain is what somebody reads afterwards to find
     * out which — a single "bulk_deactivate (40)" event answers "how many"
     * and not "which".
     *
     * @param  list<ProjectVersion>  $versions
     * @param  string|null  $actorId  raw 16 bytes
     * @return int how many actually changed
     */
    public function setActive(array $versions, bool $active, ?string $actorId = null): int
    {
        $changed = 0;

        foreach ($versions as $version) {
            if ($version->active === $active) {
                continue;
            }

            $version->forceFill(['active' => $active])->save();
            $changed++;

            Audit::record(
                action: $active ? 'version.activated' : 'version.deactivated',
                actorType: $actorId === null ? ActorType::System : ActorType::User,
                organisationId: $version->organisation_id,
                actorId: $actorId,
                subjectType: 'project_version',
                subjectId: $version->id,
                payload: ['slug' => $version->slug],
            );
        }

        if ($changed > 0) {
            // One bump for the batch, because the epoch is a counter rather
            // than a log: forty increments and one increment address the
            // same new cache keys, and §8.22's chain already has the forty
            // events above.
            Invalidation::bumpRouting(
                projectId: $versions[0]->project_id,
                cause: 'version pointer change',
                organisationId: $versions[0]->organisation_id,
                actorId: $actorId,
            );

            $this->reconcilePointers($versions[0], $actorId);
        }

        return $changed;
    }

    /**
     * §8.6.2's `listed`, and the one writer of the column.
     *
     * 🛑 Hidden is not private: the version still serves by direct URL, and
     * only the flyout, sitemap, `llms.txt` and search lose it. What makes
     * this a write that needs a home rather than a `forceFill` at the call
     * site is that `listed` is carried in the **routing snapshot**
     * (`RoutingSnapshotLoader` selects it, `SnapshotVersion` holds it), so a
     * change to it without a `routing_epoch` bump is a change readers do not
     * see until the snapshot's TTL expires — a version unhidden by an
     * automation rule that stays missing from the flyout for minutes, with
     * nothing in the logs to say why.
     *
     * 🛑 **One writer per column, the automation path included.**
     * {@see AutomationEngine} routes `Hide`/`Show` through here, as it routes
     * `MakePublic` through {@see self::setVisibility()} and `SetDefault`
     * through {@see DefaultVersionPointer::set()}. The audit event the
     * automation path writes (`automation.rule.fired`) names the rule and so
     * reads, at a glance, as though the change were recorded — but an epoch
     * bump is not something an audit row implies, so a direct write would be
     * recorded and still invisible to readers.
     *
     * The generalisable shape is the one this build keeps meeting: a control
     * correct everywhere it is called, and not called everywhere. The counter
     * is to leave one writer per column, which is what this method and
     * {@see DefaultVersionPointer::set()} are.
     *
     * @param  string|null  $actorId  raw 16 bytes, or null when the system did it
     * @return bool whether anything changed
     */
    public function setListed(ProjectVersion $version, bool $listed, ?string $actorId = null): bool
    {
        if ($version->listed === $listed) {
            /*
             * Hiding what a sync had already hidden changes nothing a reader
             * sees, and is still a decision: without this the version would be
             * listed again when its branch came back (§8.6.15).
             */
            if (! $listed && $version->unlisted_by_sync) {
                $version->forceFill(['unlisted_by_sync' => false])->save();
            }

            return false;
        }

        return DB::transaction(function () use ($version, $listed, $actorId): bool {
            $version->forceFill(['listed' => $listed, 'unlisted_by_sync' => false])->save();

            // §8.22.4: the mutation and its audit row in one transaction.
            Audit::record(
                action: $listed ? 'version.listed' : 'version.hidden',
                actorType: $actorId === null ? ActorType::System : ActorType::User,
                organisationId: $version->organisation_id,
                actorId: $actorId,
                subjectType: 'project_version',
                subjectId: $version->id,
                payload: ['slug' => $version->slug],
            );

            Invalidation::bumpRouting(
                projectId: $version->project_id,
                cause: 'version pointer change',
                organisationId: $version->organisation_id,
                actorId: $actorId,
            );

            return true;
        });
    }

    /**
     * Set or clear a version's navigation layout (§8.7.6, RM-563).
     *
     * 🛑 The one writer of `project_versions.layout_json` besides DocUp's own
     * manual. Nothing could set it, so every composed project got one menu
     * section per component, and a layout written by hand in the shape the
     * guide showed was skipped item by item into an empty menu. The layout is
     * checked against this version's mounts before it is stored; it takes
     * effect at the version's next publish, which is when menus are made.
     *
     * @param  list<mixed>|null  $layout  null or an empty list to go back to one section per component
     * @param  string|null  $actorId  raw 16 bytes, or null when the system did it
     * @return list<string> what is wrong with the layout; empty when it was stored
     */
    public function setLayout(ProjectVersion $version, ?array $layout, ?string $actorId = null): array
    {
        $mounts = [];

        foreach (DB::table('component_mounts')
            ->join('components', 'components.id', '=', 'component_mounts.component_id')
            ->where('component_mounts.project_version_id', $version->id)
            ->get(['components.key', 'component_mounts.is_required']) as $mount) {
            $mounts[(string) $mount->key] = (bool) $mount->is_required;
        }

        $problems = LayoutTree::problems($layout, $mounts);

        if ($problems !== []) {
            return $problems;
        }

        DB::transaction(function () use ($version, $layout, $actorId): void {
            $version->forceFill(['layout_json' => $layout === [] ? null : $layout])->save();

            // §8.22.4: the mutation and its audit row in one transaction.
            Audit::record(
                action: 'version.layout_set',
                actorType: $actorId === null ? ActorType::System : ActorType::User,
                organisationId: $version->organisation_id,
                actorId: $actorId,
                subjectType: 'project_version',
                subjectId: $version->id,
                payload: ['slug' => $version->slug, 'cleared' => $layout === null || $layout === []],
            );
        });

        return [];
    }

    /**
     * 🛑 §12.3's version-level access level, with §8.6.3's latch attached.
     *
     * The one writer of `project_versions.visibility`. {@see AutomationEngine}
     * had the only copy, and it was missing two things that §10.8's table
     * requires of a **visibility change**:
     *
     *  - 🛑 **No `authz_epoch` bump.** §10.8 names "visibility change" among the
     *    four causes, and without the bump a version made *private* stays
     *    readable from the decision caches — one request at Tier A/B, and a
     *    grant's whole TTL at Tier C (§8.12.11). §8.6.3 is explicit that making
     *    a project public must never retroactively expose a version; the same
     *    sentence read the other way is this one, and the disclosure direction
     *    is the one that had no invalidation.
     *  - No audit row of its own. The automation path recorded
     *    `automation.rule.fired`, which names the rule rather than the change,
     *    so a change made any other way would have recorded nothing at all.
     *
     * 🛑 **§8.6.3's latch travels with the write and is NOT cleared by going
     * public.** "A newly discovered version MUST inherit `private` whenever the
     * project has **ever** had a non-public access rule." *Ever*: a rule that
     * made one version public must not make the next branch be born public too.
     * So `has_ever_been_guarded` is set when a version goes non-public and never
     * unset — which is exactly why the latch belongs here rather than at each
     * call site, where the second caller forgets it and §8.6.3 silently stops
     * holding.
     *
     * @param  string|null  $actorId  raw 16 bytes, or null when the system did it
     * @return bool whether anything changed
     *
     * @throws DomainRefused §8.10.20, when the change would split a shared hostname (RM-229)
     */
    public function setVisibility(ProjectVersion $version, AccessLevel $level, ?string $actorId = null): bool
    {
        if ($version->visibility === $level) {
            return false;
        }

        $previous = $version->visibility;

        DB::transaction(function () use ($version, $level, $actorId, $previous): void {
            $version->forceFill(['visibility' => $level->value])->save();

            if ($level !== AccessLevel::Public) {
                $project = $version->project;

                if ($project instanceof Project && $project->has_ever_been_guarded !== true) {
                    $project->forceFill(['has_ever_been_guarded' => true])->save();
                }
            }

            /*
             * 🛑 Its open previews narrow with it, never widen (RM-606,
             * §8.20.1). A preview composes the same mounts as its base, and
             * was left at the old level until a push re-pointed it: a version
             * made members-only stayed readable to anybody at its preview's
             * guessable address.
             */
            if ($level->stricter($previous)) {
                $previews = VersionPreview::query()->where('base_version_id', $version->id)->where('state', 'open')->pluck('project_version_id');

                foreach (ProjectVersion::query()->whereIn('id', $previews)->get() as $preview) {
                    if ($level->stricter($preview->visibility)) {
                        $preview->forceFill(['visibility' => $level->value])->save();
                    }
                }
            }

            Audit::record(
                action: 'version.visibility_changed',
                actorType: $actorId === null ? ActorType::System : ActorType::User,
                organisationId: $version->organisation_id,
                actorId: $actorId,
                subjectType: 'project_version',
                subjectId: $version->id,
                /*
                 * Both levels by value, unlike the field-name-only payloads
                 * elsewhere in this class. §8.22.5 makes the payload
                 * uneditable, and "who could read this, before and after" is
                 * the whole question an incident review brings here.
                 */
                payload: [
                    'slug' => $version->slug,
                    'from' => $previous->value,
                    'to' => $level->value,
                ],
            );

            Invalidation::bumpAuthz(
                projectId: $version->project_id,
                // §10.8's own word for this cause.
                cause: 'visibility change',
                organisationId: $version->organisation_id,
                actorId: $actorId,
            );

            // 🛑 §8.10.20: last, so a refusal rolls back everything above.
            SharedOrigin::recheck($version->project_id);
        });

        return true;
    }

    /**
     * §8.6.7's "wipe version": discard the artifacts, keep the row.
     *
     * 🛑 **The row is what makes this different from a delete**, and the
     * difference is a reader's. A deleted version's URLs resolve to
     * nothing; a wiped version's resolve to a 404 that knows what it is,
     * which §8.11.5's chain can then answer with the default version's
     * `404.html` rather than the branded built-in.
     *
     * 🛑 **The published pointer is cleared before the bytes go.** The
     * other order leaves a window in which the version is published and its
     * artifacts are not there — a 502 from the edge rather than a 404,
     * because the handoff points at a file the store no longer has.
     *
     * A build another project's version serves is kept. This version stops
     * serving it either way, and the collector takes it once nothing does.
     *
     * @param  string|null  $actorId  raw 16 bytes
     * @return int how many builds' artifacts were discarded
     */
    public function wipe(ProjectVersion $version, ?string $actorId = null): int
    {
        $all = Build::query()
            ->where('project_version_id', $version->id)
            ->get();

        /*
         * 🛑 A build still queued or running is not discarded, it is asked to
         * stop. Its files were deleted while it went on storing the rest, and
         * its compare-and-swap expected the null pointer the wipe had just
         * written, so a first build went live with pages that answered errors
         * (RM-794, B11-22). Publisher::flip() refuses it once asked.
         */
        [$inFlight, $builds] = $all->partition(static fn (Build $build): bool => in_array($build->state, ['queued', 'running'], true));

        if ($inFlight->isNotEmpty()) {
            Build::query()->whereKey($inFlight->modelKeys())->whereNull('cancel_requested_at')->update(['cancel_requested_at' => now()]);
        }

        DB::transaction(function () use ($version): void {
            $version->forceFill([
                'published' => false,
                'published_manifest_id' => null,
                'previous_manifest_id' => null,
                'soft_landing_until' => null,
                'wiped_at' => now(),
                'serving_epoch' => Invalidation::servingEpochIncrement(),
            ])->save();
        });

        // 🛑 Not the ones another version serves: a component's build is every
        // project's that mounts it, and its row names only the first (§8.7.9).
        $live = LiveBuilds::ids(exceptVersions: [$version->id]);
        $discarded = $this->reaper->discardAll($builds->reject(static fn (Build $build): bool => isset($live[$build->id])));

        Audit::record(
            action: 'version.wiped',
            actorType: $actorId === null ? ActorType::System : ActorType::User,
            organisationId: $version->organisation_id,
            actorId: $actorId,
            subjectType: 'project_version',
            subjectId: $version->id,
            payload: ['slug' => $version->slug, 'builds_discarded' => $discarded],
        );

        $this->reconcilePointers($version, $actorId);

        return $discarded;
    }

    /**
     * §8.6.15's `delete_version`: the row goes, and the URLs with it.
     *
     * > "removal MUST be an automation-rule action (`delete_version`)
     * > triggered by ref disappearance rather than by ref creation. Nothing
     * > may delete reader-visible URLs without either an explicit rule or an
     * > explicit action."
     *
     * 🛑 **The only operation in DocUp that destroys reader-visible URLs**,
     * which is why it is not reachable from a sync, not reachable from a
     * build, and reachable from an automation rule only when that rule is
     * attached to `version_disappeared`
     * ({@see AutomationAction::isValidFor()}).
     *
     * It wipes first and deletes second, so the artifacts go through §8.8.2's
     * one write path rather than being orphaned by a cascade. A deleted row
     * whose bytes remain is storage nothing will ever reclaim: the collector
     * of §8.8.9 finds builds by their version, and the version is gone.
     *
     * 🛑 The slug history goes too — by cascade, declared on the foreign
     * key. A 301 pointing at a version that no longer exists is a redirect
     * to a 404, which is worse than the 404 the reader would have got
     * directly: two round trips to the same answer, and a search engine that
     * believes the URL moved rather than that it went.
     *
     * @param  string|null  $actorId  raw 16 bytes
     * @return int how many builds' artifacts were discarded
     */
    public function delete(ProjectVersion $version, ?string $actorId = null): int
    {
        /*
         * 🛑 RM-684 (§8.20.4): a preview cloned from this version closes with
         * it. It has nothing left to be a preview of, and once the purge took
         * the base, the closed pull request had no record left to expire it,
         * so unmerged documentation stayed up.
         */
        foreach (VersionPreview::query()->where('base_version_id', $version->id)->where('state', 'open')->get() as $preview) {
            app(PreviewVersions::class)->close($preview);
        }

        $discarded = $this->wipe($version, $actorId);

        $project = $version->project;
        $organisationId = $version->organisation_id;
        $slug = $version->slug;

        // 🛑 §8.2.8: before the row goes, and in one transaction with it. The purge
        // removes the row after thirty days, and the address must outlive it.
        DB::transaction(function () use ($version): void {
            $this->slugs->reserve($version);
            $version->delete();
        });

        Audit::record(
            action: 'version.deleted',
            actorType: $actorId === null ? ActorType::System : ActorType::User,
            organisationId: $organisationId,
            actorId: $actorId,
            subjectType: 'project_version',
            subjectId: $version->id,
            payload: ['slug' => $slug, 'builds_discarded' => $discarded],
        );

        if ($project instanceof Project) {
            Invalidation::bumpRouting(
                projectId: $project->id,
                cause: 'version pointer change',
                organisationId: $organisationId,
                actorId: $actorId,
            );

            /** @var list<ProjectVersion> $remaining */
            $remaining = array_values(
                ProjectVersion::query()->where('project_id', $project->id)->get()->all(),
            );

            $channels = $this->channels->reconcile($project, $remaining);

            $this->defaultPointer->reconcile($project, $remaining, $channels, $actorId);
        }

        return $discarded;
    }

    /**
     * 🛑 §8.6.14: the default version pointer "MUST be re-pointed
     * automatically with an audit event when its target is deleted or
     * deactivated".
     *
     * Called from every operation that can make a version unusable, rather
     * than from a read. The pointer is a stored fact (§8.6.14's own words),
     * and the three readers on the serving path — §8.9.7's empty-path
     * redirect, §8.6.10's `/page/` resolution and §8.11.5's 404 chain —
     * must find it already correct.
     */
    private function reconcilePointers(ProjectVersion $any, ?string $actorId): void
    {
        $project = $any->project;

        if (! $project instanceof Project) {
            return;
        }

        /** @var list<ProjectVersion> $versions */
        $versions = array_values(
            ProjectVersion::query()->where('project_id', $project->id)->get()->all(),
        );

        $channels = $this->channels->reconcile($project, $versions);

        $this->defaultPointer->reconcile($project, $versions, $channels, $actorId);
    }

    /**
     * The version a former slug redirects to (§8.6.6), or null.
     *
     * Returns the version rather than a path, because the caller knows the
     * scheme — §8.6.9's three put the slug in different places, and a
     * helper returning `/en/v2/` would be wrong for two of them.
     */
    public function redirectTargetFor(Project $project, string $language, string $slug): ?ProjectVersion
    {
        $row = DB::table('project_version_slug_history')
            ->where('project_id', $project->id)
            ->where('language', $language)
            ->where('slug', $slug)
            ->first();

        if ($row === null || ! is_string($row->project_version_id)) {
            return null;
        }

        $version = ProjectVersion::query()->whereKey($row->project_version_id)->first();

        /*
         * 🛑 A history row pointing at a version that is gone or inactive
         * redirects nowhere. Serving a 301 to a URL that 404s is worse than
         * the 404 itself: a crawler follows it, caches the redirect, and
         * comes back to the same dead end tomorrow.
         */
        return $version instanceof ProjectVersion && $version->active ? $version : null;
    }
}
