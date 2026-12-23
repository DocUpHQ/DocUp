<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Previews;

use App\Audit\ActorType;
use App\Audit\Audit;
use App\Builds\RepositoryFanout;
use App\Composition\SelectorKind;
use App\Composition\SelectorResolver;
use App\Models\Build;
use App\Models\ComponentMount;
use App\Models\ComponentSource;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Models\VersionPreview;
use App\Support\Uuid;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The one place a preview version is created, re-pointed or expired (§8.20).
 *
 * 🛑 Sole call site, in the §4.3/7 sense. A preview is a servable project
 * version whose build runs without credentials, and both of those properties
 * are decided here: a second place that created preview versions would be a
 * second place that decides whether a fork's head commit gets a deploy key.
 * The architecture test asserts there is only one.
 *
 * What a preview is, precisely (§8.20.1): an ephemeral `project_versions` row
 * of kind `preview`, carrying a **copy** of the base version's component
 * mounts with exactly one of them re-pinned to the pull request's head
 * commit. Everything else about it — resolution, access, caching, the
 * manifest pointer — is the ordinary machinery, unchanged.
 */
final readonly class PreviewVersions
{
    /**
     * Open a preview, or re-point the one this pull request already has.
     *
     * 🛑 Idempotent on `(project, provider, repository, number)`, which is a
     * unique index rather than a check-then-write. Providers redeliver, and
     * `synchronize` arrives once per push: the second delivery must move the
     * existing preview rather than create a rival one, because two preview
     * versions for one pull request would both serve, both count against
     * §8.20.3's cap, and only one would ever be torn down.
     *
     * @param  ProjectVersion|null  $base  the version to clone; the project's default when null
     *
     * @throws PreviewRefused when the project has no version to clone
     */
    public function openOrUpdate(Project $project, PreviewRequest $request, ?ProjectVersion $base = null): PreviewOutcome
    {
        $base ??= $this->defaultVersionFor($project);

        if (! $base instanceof ProjectVersion) {
            throw PreviewRefused::noBaseVersion($project, $request);
        }

        /*
         * 🛑 The unique index is the arbiter, and the lookup below is only
         * the fast path.
         *
         * `version_previews_pr_unique` makes two previews for one pull
         * request impossible, but it does not make the *second delivery*
         * succeed: two deliveries for a freshly-opened pull request — an
         * `opened` and the `synchronize` that follows it within the same
         * second — can both read "no preview" before either commits, and
         * both call `create()`. One wins; the other's insert is rejected and
         * its delivery fails, having done nothing, when what it meant to do
         * was re-point the preview the winner had just created.
         *
         * So the rejection is caught once and the whole operation repeated
         * in a fresh transaction, where the lookup now sees the committed
         * row and takes the `rePoint()` path. Once, not in a loop: a second
         * rejection is not contention any more, it is a constraint this code
         * has misunderstood, and retrying would hide that.
         */
        try {
            return $this->attempt($project, $request, $base);
        } catch (UniqueConstraintViolationException) {
            return $this->attempt($project, $request, $base);
        }
    }

    /**
     * One attempt at {@see self::openOrUpdate()}, in its own transaction.
     *
     * @throws PreviewRefused when the preview's version has been purged
     * @throws UniqueConstraintViolationException when another delivery created the preview first
     */
    private function attempt(Project $project, PreviewRequest $request, ProjectVersion $base): PreviewOutcome
    {
        return DB::transaction(function () use ($project, $request, $base): PreviewOutcome {
            // 🛑 By the repository, not its name (RM-587): see VersionPreview::ofPullRequest().
            $existing = VersionPreview::ofPullRequest($request->repositoryId, $request->provider, $request->repositoryFullName, $request->number)
                ->where('project_id', $project->id)
                ->first();

            if ($existing instanceof VersionPreview) {
                return $this->rePoint($existing, $request, $base);
            }

            return $this->create($project, $request, $base);
        });
    }

    /**
     * §8.20.4: the pull request closed, so the preview stops serving now and
     * its artifacts go in seven days.
     *
     * 🛑 Unpublished and deactivated in the same statement that records the
     * closure, inside the caller's transaction. "Previews MUST expire after
     * the pull request closes" is an availability statement about the
     * *documentation*, not about a sweep that runs later — a closed pull
     * request whose preview is still readable until a cron fires is the
     * requirement not being met for however long that is.
     *
     * The artifacts are the part that waits, and only the artifacts.
     */
    public function close(VersionPreview $preview, ?\DateTimeInterface $at = null): PreviewOutcome
    {
        $closedAt = $at === null ? now() : Carbon::instance($at);

        return DB::transaction(function () use ($preview, $closedAt): PreviewOutcome {
            /*
             * Narrowed rather than asserted: the relation is typed loosely at
             * the Eloquent boundary, and a preview whose version has already
             * been purged must still be markable as closed. The version is
             * the part that may be absent; the closure record is not.
             */
            $version = $preview->version instanceof ProjectVersion ? $preview->version : null;

            if ($version instanceof ProjectVersion) {
                $version->forceFill([
                    'active' => false,
                    'published' => false,
                    'listed' => false,
                ])->save();

                /*
                 * 🛑 The hostname goes now, with the deactivation, and not
                 * in §8.20.4's seven-day sweep. Those seven days are about
                 * *artifacts*; "previews MUST expire after the pull request
                 * closes" is about reachability. A hostname left claimed for
                 * a week also blocks the next pull request that would
                 * generate the same name — a reopen, or simply the next
                 * branch whose slug matches — and would hand it
                 * `host_taken` for a preview that no longer exists.
                 */
                $this->hosts()->release($this->projectOf($preview), $version);
            }

            /*
             * 🛑 The **first** closure sets the deadline, and a repeat
             * delivery must not move it.
             *
             * Providers redeliver, and a `closed` followed by a `merged`
             * for the same pull request is ordinary rather than exceptional.
             * Recomputing `artifacts_purge_after` from "now" on each one
             * makes §8.20.4's seven days a rolling window that every
             * redelivery extends, so the one number an operator can audit
             * — when these bytes go — would depend on how chatty the
             * provider was. `rePoint()` clears both fields, so a genuine
             * reopen still starts the clock again from its next closure.
             */
            $alreadyClosed = $preview->state === 'closed' && $preview->closed_at !== null;

            $preview->forceFill($alreadyClosed ? ['state' => 'closed'] : [
                'state' => 'closed',
                'closed_at' => $closedAt,
                'artifacts_purge_after' => $closedAt->copy()->addDays(self::ARTIFACT_DAYS),
            ])->save();

            Audit::record(
                action: 'preview.closed',
                actorType: ActorType::System,
                subjectType: 'version_preview',
                subjectId: $preview->id,
                organisationId: $preview->organisation_id,
                payload: [
                    'provider' => $preview->provider,
                    'repository' => $preview->repository_full_name,
                    'number' => $preview->number,
                    'artifacts_purge_after' => $preview->artifacts_purge_after?->toIso8601String(),
                ],
            );

            return new PreviewOutcome($preview, $version, PreviewEffect::Closed);
        });
    }

    /**
     * 🛑 §8.20.4's seven days, as a named constant rather than a literal at
     * the one call site, because §20.3's retention table states it too and
     * the two must not drift. The operator-facing default lives there; this
     * is the code that honours it.
     */
    public const int ARTIFACT_DAYS = 7;

    private function create(Project $project, PreviewRequest $request, ProjectVersion $base): PreviewOutcome
    {
        $version = new ProjectVersion;
        $version->forceFill([
            'id' => Uuid::v7(),
            'organisation_id' => $project->organisation_id,
            'project_id' => $project->id,
            'slug' => $this->freeSlug($project, $request),
            'ref_name' => $request->headRef,
            'ref_kind' => 'branch',
            'ref_commit_sha' => $request->headSha,
            'ref_seen_at' => now(),
            'kind' => 'preview',

            /*
             * §8.6.12: `en`, for the same reason a discovered ref gets `en` —
             * a branch carries no language, and a pull request from a branch
             * called `fr-typos` is not a French translation.
             */
            'language' => 'en',

            /*
             * 🛑 Active, UNLISTED, unpublished.
             *
             * `listed` false is the interesting one and it is doing real
             * work: a listed version appears in the reader's version
             * switcher and in `hreflang`, so a listed preview would advertise
             * a pull request's documentation from the *production* site. The
             * host is distinct (§8.20.1) but the switcher is rendered per
             * version list, not per host, so the separation of domains does
             * not by itself achieve this.
             *
             * `published` false because §8.8.4's pointer flip belongs to the
             * build; a version born published with no manifest is a 404 that
             * claims to be a page.
             */
            'active' => true,
            'listed' => false,
            'published' => false,

            /*
             * 🛑 Inherited from the base, never widened.
             *
             * §8.20 says nothing about a preview's visibility, and silence is
             * not permission to publish. A preview of a `members` version
             * holds the same bytes as the version it clones, so it carries
             * the same access level; `EffectiveAccess` then decides exactly
             * as it would for the base. The tempting alternative — public,
             * because "it is only a preview and the host is unguessable" —
             * is §8.2.2's reasoning in reverse and makes the preview host a
             * way to read private documentation.
             */
            'visibility' => $base->visibility->value,

            /*
             * 🛑 `auto`, and `manual` was wrong here in a way that would
             * have looked like a caching bug.
             *
             * `publish_mode` governs **this** version's publication, not
             * the base's, and `DriftGate::permitsAutomaticPublication()`
             * reads it directly. The first publication is exempt from the
             * drift gate (nothing to drift from), so a `manual` preview
             * would publish its first commit and then gate every push
             * after it as drift awaiting approval — leaving the preview
             * frozen at the pull request's first commit while the comment
             * and the status check both reported the newest one. There is
             * nobody to grant that approval: §8.20 describes no preview
             * approval surface, and a preview that needed one would defeat
             * its own purpose.
             *
             * Separation from the base is already structural — the preview
             * is its own version with its own pointer — so nothing here is
             * published "on top of" a reader-facing version.
             */
            'publish_mode' => 'auto',
        ])->save();

        /*
         * 🛑 §8.20.1's "served from a registrable domain" is a provisioning
         * step, not only a containment rule, and leaving it out was round
         * one's defect: every preview opened before this line existed was a
         * version nothing could reach, because `RoutingSnapshotLoader`
         * returns §8.9.3's hard 404 for a hostname with no `domains` row.
         * Inside the transaction, so a hostname this organisation may not
         * have takes the version row with it rather than leaving an
         * unreachable preview behind.
         */
        $this->hosts()->claim($project, $version);

        $mounts = $this->cloneMounts($base, $version, $request);

        $preview = new VersionPreview;
        $preview->forceFill([
            'id' => Uuid::v7(),
            'organisation_id' => $project->organisation_id,
            'project_id' => $project->id,
            'project_version_id' => $version->id,
            'base_version_id' => $base->id,
            'integration_id' => $request->integrationId,
            'component_mount_id' => $mounts['affected'],
            'provider' => $request->provider,
            'repository_id' => $request->repositoryId,
            'repository_full_name' => $request->repositoryFullName,
            'number' => $request->number,
            'head_ref' => $request->headRef,
            'head_sha' => $request->headSha,
            'from_fork' => $request->fromFork,
            'state' => 'open',
        ])->save();

        Audit::record(
            action: 'preview.opened',
            actorType: ActorType::System,
            subjectType: 'version_preview',
            subjectId: $preview->id,
            organisationId: $project->organisation_id,
            payload: [
                'provider' => $request->provider,
                'repository' => $request->repositoryFullName,
                'number' => $request->number,
                'head_sha' => $request->headSha,
                'from_fork' => $request->fromFork,
                'base_version' => $base->slug,
                'visibility' => $version->visibility->value,
                'mounts_cloned' => $mounts['cloned'],
                'mounts_repinned' => $mounts['repinned'],
            ],
        );

        return new PreviewOutcome($preview, $version, PreviewEffect::Opened);
    }

    /**
     * A push to an open pull request: same version, new commit.
     *
     * 🛑 The mounts are re-cloned from the base rather than left alone,
     * because the base itself moves. A pull request open for three weeks
     * against a project whose other components have been re-pinned twice
     * would otherwise keep previewing against three-week-old siblings and
     * show a reviewer a conflict that does not exist, or hide one that does.
     */
    private function rePoint(VersionPreview $preview, PreviewRequest $request, ProjectVersion $base): PreviewOutcome
    {
        $version = $preview->version;

        if (! $version instanceof ProjectVersion) {
            throw PreviewRefused::versionVanished($preview);
        }

        $version->forceFill([
            'ref_name' => $request->headRef,
            'ref_commit_sha' => $request->headSha,
            'ref_seen_at' => now(),

            /*
             * Re-opened pull requests exist, and a provider sends `reopened`
             * as its own event. Clearing the closure here means the one path
             * that re-points a preview is also the one that revives it,
             * rather than a `reopen` method that would have to repeat every
             * decision above.
             */
            'active' => true,
            'listed' => false,

            /* Visibility is re-inherited: the base's may have changed. */
            'visibility' => $base->visibility->value,
        ] + $this->publicationGuard($version, $base))->save();

        $mounts = $this->cloneMounts($base, $version, $request);

        /*
         * Claimed again rather than assumed present: {@see self::close()}
         * released the hostname, and a reopened pull request arrives here.
         * Idempotent for the ordinary `synchronize`, which still has its
         * host — the slug has not changed, so neither has the name.
         */
        $this->hosts()->claim($this->projectOf($preview), $version);

        $preview->forceFill([
            'base_version_id' => $base->id,
            'component_mount_id' => $mounts['affected'],

            // A rename reaches the row with the next delivery (RM-587).
            'repository_id' => $request->repositoryId,
            'repository_full_name' => $request->repositoryFullName,
            'head_ref' => $request->headRef,
            'head_sha' => $request->headSha,

            /*
             * 🛑 `from_fork` is re-decided here, and only here, because a
             * pull request genuinely can be retargeted. It is stored rather
             * than read at build time (see the migration), so this is the
             * single moment the answer can change — and an update that
             * moved a preview to a fork head while leaving `from_fork`
             * false would hand that commit the repository's credentials.
             */
            'from_fork' => $request->fromFork,

            'state' => 'open',
            'closed_at' => null,
            'artifacts_purge_after' => null,
            // 🛑 Cleared with the rest: the sweep skips a row that has one, so a
            // preview reopened after its first purge kept its files for ever
            // once it closed again (RM-792, B18-5).
            'artifacts_purged_at' => null,
        ])->save();

        Audit::record(
            action: 'preview.repointed',
            actorType: ActorType::System,
            subjectType: 'version_preview',
            subjectId: $preview->id,
            organisationId: $preview->organisation_id,
            payload: [
                'head_sha' => $request->headSha,
                'from_fork' => $request->fromFork,
                'base_version' => $base->slug,
                'mounts_cloned' => $mounts['cloned'],
                'mounts_repinned' => $mounts['repinned'],
            ],
        );

        return new PreviewOutcome($preview, $version, PreviewEffect::RePointed);
    }

    /**
     * §8.20.1's clone: every mount of the base, with **one** re-pinned.
     *
     * 🛑 Replace, do not merge. The preview's mounts are deleted and rewritten
     * from the base on every re-point, so a mount removed from the base
     * disappears from the preview too. A merge would leave it mounted, and a
     * reviewer would be reading a component the project no longer composes.
     *
     * @return array{cloned: int, affected: string|null, repinned: int}
     */
    private function cloneMounts(ProjectVersion $base, ProjectVersion $preview, PreviewRequest $request): array
    {
        ComponentMount::query()->where('project_version_id', $preview->id)->delete();

        $sources = ComponentMount::query()
            ->where('project_version_id', $base->id)
            ->orderBy('mount_path')
            ->get();

        $affectedComponentIds = $this->affectedComponentIds($request);

        $affected = null;
        $cloned = 0;
        $repinned = 0;

        foreach ($sources as $source) {
            $isAffected = $this->mountIsAffected($source, $affectedComponentIds);
            $carried = $isAffected ? $this->verbatim($source) : $this->carryForward($source, $base);

            $clone = new ComponentMount;
            $clone->forceFill([
                'id' => Uuid::v7(),
                'organisation_id' => $preview->organisation_id,
                'project_version_id' => $preview->id,
                'component_id' => $source->component_id,
                'mount_path' => $source->mount_path,
                'base_url_mode' => $source->base_url_mode,

                /*
                 * 🛑 The re-pin, and the only difference between a preview's
                 * mounts and its base's: the pull request's head **commit**,
                 * not whatever the base's selector would resolve to now.
                 *
                 * 🛑 **The commit, not the ref, and this went wrong twice
                 * before it went right.** First the head SHA was written
                 * against `pinned_ref`, which compares `selector_value` to a
                 * short ref name by string equality — so it resolved to
                 * nothing, silently, and the preview composed a site missing
                 * exactly the component whose pull request triggered it.
                 * Then the ref name was written instead, which resolves —
                 * and resolves *inside the base repository's builds*,
                 * because a ref name means nothing outside one repository. A
                 * fork pull request from a branch called `develop` therefore
                 * resolved the base's own `develop`: a preview that builds,
                 * looks right, and shows a reviewer content the contributor
                 * never wrote.
                 *
                 * `pinned_commit` is the only form with neither failure. A
                 * commit id is global, so the mount either finds the
                 * contribution or finds nothing — and "nothing" is the
                 * honest answer while the head's own build is still queued.
                 *
                 * 🛑 It is **not** conditional on `fromFork`, and that is
                 * the point of doing it here rather than branching. The five
                 * providers compute `fromFork` five different ways and
                 * {@see \App\Webhooks\PullRequestEvent} defaults it to
                 * true when it cannot tell; a containment that only engages
                 * once a repository has been correctly classified is a
                 * containment with a classification bug in front of it.
                 * `fromFork` decides credentials (§8.20.2) and nothing else.
                 *
                 * The ref is still recorded — on `version_previews.head_ref`
                 * and the version's `ref_name` — because §8.20.5's comment
                 * names the branch as well as the commit. It is provenance,
                 * not a selector.
                 *
                 * Every other mount keeps the base's selector verbatim,
                 * which is §8.20.1's "re-pinning **only** the affected
                 * mount" — a preview that re-resolved its siblings would
                 * show a reviewer changes nobody in the pull request made.
                 */
                'selector_kind' => $isAffected ? SelectorKind::PinnedCommit->value : $carried['selector_kind'],
                'selector_value' => $isAffected ? $request->headSha : $carried['selector_value'],
                'mirror_fallback' => $isAffected ? null : $carried['mirror_fallback'],

                'is_required' => $source->is_required,
                'is_primary' => $source->is_primary,
                'shadowing_override' => $source->shadowing_override,

                /*
                 * 🛑 Copied verbatim, never defaulted. This is §8.7.7's
                 * component access ceiling: a Restricted component inside a
                 * public version stays Restricted. A clone that let this
                 * fall to its column default would serve a restricted
                 * component anonymously from the preview host — the same
                 * defect class as §18.23 records on the serving path.
                 */
                'min_access_snapshot' => $source->min_access_snapshot,
            ])->save();

            $cloned++;

            if ($isAffected) {
                $repinned++;

                /*
                 * The first, for the comment and for `version_previews`.
                 * `$repinned` is what the audit records, because a project
                 * mounting one component twice has two re-pinned mounts and
                 * a single id would quietly describe half the change.
                 */
                $affected ??= $clone->id;
            }
        }

        return ['cloned' => $cloned, 'affected' => $affected, 'repinned' => $repinned];
    }

    /**
     * Whether this mount is one the pull request changes.
     *
     * 🛑 Matched on the resolved repository, through the component's active
     * sources — the same path {@see RepositoryFanout} takes to
     * find consuming projects. Not on a parsed `owner/name`, which would be
     * string equality against five providers' spellings.
     *
     * Note "one" rather than "the": a project may mount the same component
     * twice at different paths, and a component may draw from several
     * repositories. Every mount the pull request's repository feeds is
     * re-pinned, because a reviewer looking at only one of two mounts of
     * their own change would not know the other was stale.
     *
     * @param  list<string>  $affectedComponentIds  raw 16-byte ids
     */
    private function mountIsAffected(ComponentMount $mount, array $affectedComponentIds): bool
    {
        return in_array($mount->component_id, $affectedComponentIds, true);
    }

    /**
     * Which components the pull request's repository feeds.
     *
     * Resolved once per clone rather than per mount: a project with twenty
     * mounts would otherwise ask the same question twenty times.
     *
     * @return list<string> raw 16-byte component ids
     */
    private function affectedComponentIds(PreviewRequest $request): array
    {
        $ids = [];

        /*
         * Iterated rather than plucked-and-cast. `pluck()` gives a collection
         * of `mixed`, and the obvious `->map(strval(...))` is a coercion that
         * level 9 refuses for a good reason here: these are raw 16-byte
         * binary ids compared with `in_array(..., strict: true)`, so a value
         * that arrived as anything but a string would silently match nothing
         * and the preview would clone its mounts without re-pinning any of
         * them — a preview of the base version, presented as a preview of
         * the pull request.
         */
        $sources = ComponentSource::query()
            ->where('repository_id', $request->repositoryId)
            ->where('state', 'active')
            ->get(['component_id']);

        foreach ($sources as $source) {
            $ids[] = $source->component_id;
        }

        return array_values(array_unique($ids));
    }

    /**
     * The preview's slug, discriminated only if it has to be.
     *
     * The preferred `pr-41` unless this project already has a version using
     * it — see {@see PreviewRequest::qualifiedVersionSlug()} for why that
     * happens and what it costs. The slug is written once and read from the
     * version thereafter, so a re-delivery never recomputes it: this
     * decision is made at creation and then fixed.
     *
     * 🛑 `withTrashed()`, because §8.2.8 says a slug is never reused. A
     * soft-deleted `pr-41` still occupies the unique index, so checking only
     * live rows would choose a slug the insert then rejects.
     */
    /**
     * The host provisioner, resolved rather than injected.
     *
     * This class has no constructor — {@see SelectorResolver} is reached the
     * same way at the one place that needs it — and adding one for a
     * dependency-free collaborator would change every call site of a class
     * the architecture test names as a sole call site.
     */
    private function hosts(): PreviewHosts
    {
        return app(PreviewHosts::class);
    }

    /**
     * The project a preview belongs to.
     *
     * 🛑 Loaded rather than taken from the relation's nullable type. A
     * preview row cannot exist without its project — `projects.id` is a
     * cascading foreign key — so a null here is a bug in this class, and
     * `firstOrFail()` says so immediately instead of letting a null reach
     * {@see PreviewHosts::release()} as a type error three frames away.
     */
    private function projectOf(VersionPreview $preview): Project
    {
        $project = $preview->project;

        if ($project instanceof Project) {
            return $project;
        }

        return Project::query()->whereKey($preview->project_id)->firstOrFail();
    }

    private function freeSlug(Project $project, PreviewRequest $request): string
    {
        $occupied = ProjectVersion::withTrashed()
            ->where('project_id', $project->id)
            ->where('language', 'en')
            ->whereIn('slug', [$request->versionSlug(), $request->qualifiedVersionSlug()])
            ->pluck('slug')
            ->all();

        foreach ([$request->versionSlug(), $request->qualifiedVersionSlug()] as $slug) {
            if (in_array($slug, $occupied, true)) {
                continue;
            }

            /*
             * 🛑 And free as a **hostname**, not only as a slug in this
             * project. The two questions have different scopes and only one
             * of them is tenant-local: a version slug is unique per project,
             * while `<project>--<slug>` under a shared preview apex is unique
             * per installation. So a project slug owned by two organisations
             * — permitted, `UNIQUE (organisation_id, slug)` — makes the
             * unqualified host first-come, and the second organisation has to
             * take the qualified one or have no preview at all.
             *
             * Decided here rather than in {@see PreviewHosts::claim()}
             * because the slug is written into the version row, and a host
             * chosen after the version would have to disagree with it.
             */
            $host = PreviewHosts::hostFor((string) $project->slug, $slug);

            if ($host !== null && ! PreviewHosts::claimable($project->organisation_id, $host)) {
                continue;
            }

            return $slug;
        }

        throw PreviewRefused::slugTaken($project, $request);
    }

    /**
     * An unaffected mount's selector, carried forward with its **meaning**
     * rather than only its fields.
     *
     * 🛑 `mirror_label` is the one selector whose answer depends on the
     * version it is mounted in, and copying it verbatim therefore changes
     * what it means. §8.7.5's mirror resolves "the component build whose
     * label mirrors the project version's own slug", read from
     * `$version->slug` — which for a preview is `pr-41`. So a mount that
     * resolved `v2.0` under a base named `v2.3` through
     * `newest_semver_lte` finds no ceiling at all under `pr-41`: `pr-41`
     * is not a semantic version, the fallback has nothing to compare, and
     * the mount either goes unresolved or silently takes `newest`. Under
     * the `fail` fallback it also loses an exact base-label match.
     *
     * Either way the reviewer is shown a sibling component the base version
     * does not compose, in a preview whose entire purpose is "the base, plus
     * this pull request" — and §8.20.1's "re-pinning **only** the affected
     * mount" is broken by a clone that looks like a verbatim copy.
     *
     * So a `mirror_label` mount is resolved **against the base, now**, and
     * stored as `pinned_build` naming the build the base resolves to. The
     * selector kind changes and the composition does not, which is the right
     * way round: the preview is ephemeral and must agree with its base, not
     * re-derive from a slug that was never a version label.
     *
     * If the base's own mirror does not resolve, the fields are carried
     * verbatim. The base is misconfigured, the preview inherits that
     * honestly, and pinning it to nothing would disguise a real problem as
     * a preview-specific one.
     *
     * @return array{selector_kind: string, selector_value: string|null, mirror_fallback: string|null}
     */
    private function carryForward(ComponentMount $source, ProjectVersion $base): array
    {
        if ($source->selector_kind !== SelectorKind::MirrorLabel->value) {
            return $this->verbatim($source);
        }

        $resolution = app(SelectorResolver::class)->resolve($source, $base);

        if (! $resolution->build instanceof Build) {
            return $this->verbatim($source);
        }

        return [
            'selector_kind' => SelectorKind::PinnedBuild->value,
            'selector_value' => Uuid::toText($resolution->build->id),

            /* Meaningless once pinned; a stale value reads as live configuration. */
            'mirror_fallback' => null,
        ];
    }

    /**
     * @return array{selector_kind: string, selector_value: string|null, mirror_fallback: string|null}
     */
    private function verbatim(ComponentMount $source): array
    {
        return [
            'selector_kind' => (string) $source->selector_kind,
            'selector_value' => is_string($source->selector_value) ? $source->selector_value : null,
            'mirror_fallback' => is_string($source->mirror_fallback) ? $source->mirror_fallback : null,
        ];
    }

    /**
     * 🛑 A widening re-inheritance must not leave the previous manifest served.
     *
     * `rePoint()` re-reads the base's visibility, because the base's can
     * change while a pull request is open. What it must not do is raise this
     * version's visibility while `published_manifest_id` still points at a
     * composition built under the *old*, narrower one. Between the delivery
     * and the replacement build publishing — and indefinitely, if that build
     * fails — the old bytes would be served at the new, wider access level.
     * A `restricted` preview whose base is flipped to `public` becomes
     * anonymously readable without anything rebuilding.
     *
     * That is the §18.23 declassification shape again, arriving by a
     * different door: nothing widens a *rule*, the content simply stops
     * being covered by the one it was published under.
     *
     * So when the visibility widens, the publication is withdrawn in the
     * same statement. The preview URL serves nothing until the replacement
     * manifest publishes, which is the correct answer to "show me this pull
     * request under its new access level" when the only available bytes
     * predate it. A narrowing or unchanged re-inheritance is left alone: the
     * old manifest under a stricter level exposes nothing.
     *
     * @return array<string, bool|string|null>
     */
    private function publicationGuard(ProjectVersion $version, ProjectVersion $base): array
    {
        /*
         * "The version is stricter than the base it is re-inheriting from"
         * is the same statement as "the base has widened", said with §12.3's
         * single ordering rather than a second comparison of my own.
         */
        if ($version->visibility->stricter($base->visibility)) {
            return [
                'published' => false,
                'published_manifest_id' => null,
            ];
        }

        return [];
    }

    /**
     * The version a preview clones when the caller names none.
     *
     * 🛑 §8.6.14's `projects.default_version_id` is consulted **first**, and
     * the migration that added it says why in as many words: it is an
     * "explicit pointer, not derived". Deriving one here was not a weaker
     * heuristic, it was a different answer — the fallback ordering below
     * prefers a published `release` over a published `channel`, so a project
     * whose operator set `latest` as the default would have previewed an
     * older release's mounts *and its visibility*, with no indication that
     * the pointer had been ignored.
     *
     * The derivation survives as a fallback only, for a project with no
     * pointer set yet, and `active` is still required of the pointer: a
     * default version that has been deactivated is not a base to clone.
     */
    private function defaultVersionFor(Project $project): ?ProjectVersion
    {
        $pointer = $project->default_version_id;

        if (is_string($pointer) && $pointer !== '') {
            $explicit = ProjectVersion::query()
                ->where('id', $pointer)
                ->whereNull('deleted_at')
                ->where('kind', '!=', 'preview')
                ->where('active', true)
                ->first();

            if ($explicit instanceof ProjectVersion) {
                return $explicit;
            }
        }

        return ProjectVersion::query()
            ->where('project_id', $project->id)
            ->whereNull('deleted_at')
            ->where('kind', '!=', 'preview')
            ->where('active', true)
            ->orderByRaw('published DESC')
            ->orderByRaw("kind = 'release' DESC")
            ->orderBy('created_at')
            ->first();
    }
}
