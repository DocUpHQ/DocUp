<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Versions;

use App\Artifacts\Quotas;
use App\Audit\ActorType;
use App\Audit\Audit;
use App\Auth\AccessLevel;
use App\Builds\RefResolver;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Models\Repository;
use App\Source\GitLogins;
use App\Support\Invalidation;
use App\Support\Uuid;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * §8.6.1: branches and tags become reader-selectable versions, without a
 * human.
 *
 * > "The system MUST discover versions from git branches and tags and MUST
 * > create a reader-selectable version without human action."
 *
 * 🛑 **Nothing here deletes a version** (§8.6.15): "the version MUST be
 * deactivated rather than silently deleted, its URLs MUST continue to
 * resolve until an operator or an automation rule removes it, and removal
 * MUST be an automation-rule action (`delete_version`) triggered by ref
 * disappearance rather than by ref creation. Nothing may delete
 * reader-visible URLs without either an explicit rule or an explicit
 * action." A sync that ran against a provider having a bad morning would
 * otherwise take a project's documentation off the internet.
 *
 * 🛑 **Nothing here reactivates one either.** A ref that comes back brings
 * its version back into `ref_disappeared_at = null`, but an `active` an
 * operator turned off stays off — the two are different facts, which is why
 * §8.6.15 gets its own column rather than overloading `active`.
 *
 * 🛑 **A ref is gone only when a whole list says so.** A push names one ref and
 * says nothing about the rest, and one repository's list says nothing about
 * another's ({@see ProjectRefs}). Reading either as the project's complete list
 * hid every other version, and let a `delete_version` rule delete them
 * (RM-449, RM-461).
 */
final readonly class RefSync
{
    /**
     * @param  RefResolver  $refs  a ref's commit, read without git (§8.5.1)
     * @param  GitLogins  $logins  what a private repository is read with
     * @param  ProjectRefs  $known  which repository showed which ref (§8.6.15)
     * @param  SlugReservations  $slugs  the addresses of deleted versions (§8.2.8)
     * @param  ChannelResolver  $channels  what `stable` and `latest` point at (§8.6.4)
     * @param  DefaultVersionPointer  $defaultPointer  the project's default version (§8.6.14)
     */
    public function __construct(
        private RefResolver $refs,
        private GitLogins $logins,
        private ProjectRefs $known = new ProjectRefs,
        private SlugReservations $slugs = new SlugReservations,
        private ChannelResolver $channels = new ChannelResolver,
        private DefaultVersionPointer $defaultPointer = new DefaultVersionPointer,
    ) {}

    /**
     * Synchronise one project's versions against one repository's refs.
     *
     * @param  list<DiscoveredRef>|null  $refs  already-discovered refs, or null to advertise
     * @param  bool  $complete  whether `$refs` is everything the repository has.
     *                          False for a push, which names the ref that moved
     */
    public function sync(
        Project $project,
        Repository $repository,
        ?array $refs = null,
        bool $complete = true,
    ): SyncOutcome {
        $discovered = $refs ?? $this->discover($repository);
        $defaultBranch = $repository->default_branch;

        /*
         * 🛑 Not the previews. A preview carries its pull request's branch name,
         * which for a fork is a name from somebody else's repository. It lives
         * and ends with the pull request (§8.20.1), not with this list.
         */
        $existing = ProjectVersion::query()
            ->where('project_id', $project->id)
            ->where('kind', '!=', 'preview')
            ->whereNotNull('ref_name')
            ->get()
            ->keyBy(static fn (ProjectVersion $version): string => $version->ref_kind.':'.$version->ref_name);

        $deleted = $this->slugs->refsOf($project);

        $created = [];
        $updated = [];
        $returned = [];
        $refused = [];
        $quotas = app(Quotas::class);

        foreach ($discovered as $ref) {
            $key = ProjectRefs::key($ref);
            $version = $existing->get($key);

            if ($version instanceof ProjectVersion) {
                if ($version->ref_disappeared_at !== null || $version->unlisted_by_sync) {
                    $returned[] = $version;
                }

                $updated[] = $this->refresh($version, $ref);

                continue;
            }

            /*
             * 🛑 §8.6.7, RM-450: somebody deleted this version while its branch or
             * tag was still in the repository. The repository still having it is
             * not a reason to publish it again.
             */
            if ($deleted[$key]['present'] ?? false) {
                continue;
            }

            /*
             * 🛑 §8.8.10's versions-per-project quota (RM-272). A full
             * project gains no version from a new branch or tag. The ref is
             * reported and audited rather than skipped silently, because the
             * author's next push would otherwise build nothing for a branch
             * they can see in their repository, and nobody would know why.
             */
            if (! $quotas->versionSlotAvailable($project->id)) {
                $refused[] = $ref->name;

                Audit::record(
                    action: 'version.quota_exceeded',
                    actorType: ActorType::System,
                    subjectType: 'project',
                    subjectId: $project->id,
                    organisationId: $project->organisation_id,
                    payload: ['ref' => $ref->name, 'kind' => $ref->kind->value, 'limit' => $quotas->versionLimit()],
                );

                continue;
            }

            $created[] = $this->create($project, $ref, $defaultBranch, $deleted[$key]['slug'] ?? null);
        }

        $disappeared = $complete
            ? $this->settleGone($project, $repository, $existing, $deleted, $discovered)
            : [];

        $this->known->seen($project, $repository, $discovered);
        $this->repoint($project, $repository, $created !== [] || $returned !== [] || $disappeared !== []);

        return new SyncOutcome($created, $updated, $disappeared, $refused);
    }

    /**
     * 🛑 §8.6.4, §8.6.14: work out `stable`, `latest` and the default again.
     *
     * Here, because a sync is what brings the tag that `stable` should move to.
     * Left to the next change somebody made by hand, a release was pushed and
     * built while the menu and the search went on calling the old one stable
     * (RM-451).
     */
    private function repoint(Project $project, Repository $repository, bool $changed): void
    {
        /** @var list<ProjectVersion> $versions */
        $versions = array_values(
            ProjectVersion::query()->where('project_id', $project->id)->orderBy('id')->get()->all(),
        );

        $channels = $this->channels->reconcile(
            $project,
            $versions,
            $this->known->decidesLatest($project, $repository) ? $repository->default_branch : null,
        );

        $this->defaultPointer->reconcile($project, $versions, $channels);

        // The version list and the channels are in the routing snapshot (§8.9.1).
        if ($changed || $channels->moved !== []) {
            Invalidation::bumpRouting(
                projectId: $project->id,
                cause: 'version pointer change',
                organisationId: $project->organisation_id,
            );
        }
    }

    /**
     * Hide the versions whose ref is gone, and let go of the deleted ones'.
     *
     * @param  Collection<string, ProjectVersion>  $existing
     * @param  array<string, array{slug: string, present: bool}>  $deleted
     * @param  list<DiscoveredRef>  $advertised
     * @return list<ProjectVersion> the versions hidden now
     */
    private function settleGone(
        Project $project,
        Repository $repository,
        Collection $existing,
        array $deleted,
        array $advertised,
    ): array {
        $candidates = array_values(array_unique([...$existing->keys()->all(), ...array_keys($deleted)]));
        $gone = $this->known->gone($project, $repository, $candidates, $advertised);

        foreach (array_intersect($gone, array_keys($deleted)) as $key) {
            [$kind, $name] = explode(':', $key, 2);
            $this->slugs->refGone($project, $kind, $name);
        }

        return $this->deactivateDisappeared($project, $existing, $gone);
    }

    /**
     * The refs a repository advertises, as values.
     *
     * 🛑 An annotated tag appears twice — once for the tag object and once
     * peeled to its commit as `<name>^{}` — and the peeled entry is the one
     * a build wants. {@see DiscoveredRef::fromAdvertisement()} drops the
     * peeled line so the tag is created once; this merges the commit back in
     * afterwards, so the version records the commit the tag resolves to
     * rather than the hash of the tag object itself.
     *
     * @return list<DiscoveredRef>
     */
    public function discover(Repository $repository): array
    {
        $advertised = $this->refs->advertise($repository->clone_url, $this->logins->for($repository));

        $refs = [];
        $peeled = [];

        foreach ($advertised as $name => $sha) {
            if (str_starts_with($name, 'refs/tags/') && str_ends_with($name, '^{}')) {
                $peeled[substr($name, strlen('refs/tags/'), -3)] = $sha;

                continue;
            }

            $ref = DiscoveredRef::fromAdvertisement($name, $sha);

            if ($ref instanceof DiscoveredRef) {
                $refs[] = $ref;
            }
        }

        foreach ($refs as $index => $ref) {
            if ($ref->kind === RefKind::Tag && isset($peeled[$ref->name])) {
                $refs[$index] = $ref->withCommit($peeled[$ref->name]);
            }
        }

        return $refs;
    }

    /**
     * 🛑 §8.6.3's private inheritance, which is the one rule here that
     * cannot be got wrong quietly.
     *
     * > "A newly discovered version MUST inherit `private` whenever the
     * > project has ever had a non-public access rule, so that making a
     * > project public can never retroactively expose a version, and a new
     * > branch on a private project is never born public."
     *
     * **Ever**, not *is*. A project that was private in March and is public
     * today still has content written under the old understanding, and a
     * branch created tomorrow must not be born public because somebody
     * flipped a switch in between. `projects.has_ever_been_guarded` is a
     * latch that nothing clears; this reads it and the current visibility,
     * and takes the more restrictive of the two.
     */
    public static function bornVisibility(Project $project): AccessLevel
    {
        $current = $project->visibility;

        if ($project->has_ever_been_guarded) {
            /*
             * `restricted` rather than merely "not public": §12.3's lattice
             * makes `restricted` the narrowest level, and §8.6.3's purpose
             * is that a new version is never *more* visible than the project
             * has ever been. An operator who wants it wider says so.
             */
            return AccessLevel::Restricted;
        }

        return $current;
    }

    /**
     * @param  string|null  $formerSlug  the address this branch or tag had before its
     *                                   version was deleted. It may have it back: the
     *                                   same documentation at the same address is not
     *                                   what §8.2.8 forbids
     */
    private function create(
        Project $project,
        DiscoveredRef $ref,
        ?string $defaultBranch,
        ?string $formerSlug = null,
    ): ProjectVersion {
        if ($formerSlug !== null) {
            $former = ProjectVersion::onlyTrashed()
                ->where('project_id', $project->id)
                ->where('language', 'en')
                ->where('slug', $formerSlug)
                ->first();

            $this->slugs->release($project, 'en', $formerSlug);

            if ($former instanceof ProjectVersion) {
                return $this->restore($project, $former, $ref);
            }
        }

        $slug = $formerSlug ?? VersionSlug::fromRef($ref->name, $this->slugs->taken($project->id, 'en'));

        $version = new ProjectVersion;
        $version->forceFill([
            'id' => Uuid::v7(),
            'organisation_id' => $project->organisation_id,
            'project_id' => $project->id,
            'slug' => $slug,
            'ref_name' => $ref->name,
            'ref_kind' => $ref->kind->value,
            'ref_commit_sha' => self::commitOf($ref),
            'ref_seen_at' => now(),
            'kind' => $ref->kind->versionKind(),

            /*
             * §8.6.12's language. `en` for a discovered ref, because a git
             * branch carries no language and guessing one from its name
             * would make `fr-fixes` a French translation. A translation is
             * configured, not inferred.
             */
            'language' => 'en',

            /*
             * §8.6.2's four axes, set independently at birth.
             *
             * 🛑 `active` yes and `published` NO. §8.6.1 asks for a
             * "reader-selectable version", which this is — it is in the
             * project's version list the moment it exists — but `published`
             * is §8.8.4's pointer flip and belongs to the build that
             * produces something to point at. A version born published with
             * no manifest is a 404 that claims to be a page.
             */
            'active' => true,
            'listed' => true,
            'published' => false,
            'visibility' => self::bornVisibility($project),

            /*
             * 🛑 §8.8.7: "`publish_mode` MUST default to `auto` for
             * channel-kind versions and `manual` for release-kind
             * versions."
             *
             * Applied HERE because a column default cannot say two things,
             * and this is where a version first learns its kind.
             * Without it, {@see ProjectVersion::defaultPublishModeFor()} goes
             * uncalled, every tag-born version is created `auto`, and §8.8.7's
             * gate never engages on a real release.
             */
            'publish_mode' => ProjectVersion::defaultPublishModeFor($ref->kind->versionKind()),
        ])->save();

        Audit::record(
            action: 'version.discovered',
            actorType: ActorType::System,
            subjectType: 'project_version',
            subjectId: $version->id,
            organisationId: $project->organisation_id,
            payload: [
                'ref' => $ref->name,
                'kind' => $ref->kind->value,
                'slug' => $slug,
                'visibility' => $version->visibility->value,
                'default_branch' => $defaultBranch,
            ],
        );

        return $version;
    }

    /**
     * Bring back a version that was deleted after its ref went, now the ref is back.
     *
     * Its files went when it was deleted, so it has nothing to serve until the
     * next build. Who may read it is the narrower of what it had and what a new
     * version gets, because the project may have been closed since (§8.6.3).
     */
    private function restore(Project $project, ProjectVersion $version, DiscoveredRef $ref): ProjectVersion
    {
        $born = self::bornVisibility($project);

        $version->forceFill([
            'deleted_at' => null,
            'active' => true,
            'listed' => true,
            'unlisted_by_sync' => false,
            'ref_commit_sha' => self::commitOf($ref) ?? $version->ref_commit_sha,
            'ref_seen_at' => now(),
            'ref_disappeared_at' => null,
            'visibility' => ($version->visibility === AccessLevel::Public ? $born : $version->visibility)->value,
        ])->save();

        Audit::record(
            action: 'version.restored',
            actorType: ActorType::System,
            subjectType: 'project_version',
            subjectId: $version->id,
            organisationId: $project->organisation_id,
            payload: [
                'ref' => $ref->name,
                'kind' => $ref->kind->value,
                'slug' => $version->slug,
                'visibility' => $version->visibility->value,
            ],
        );

        return $version;
    }

    /**
     * The commit a ref names, when it is one (RM-591, §8.19.3).
     *
     * 🛑 Checked here, where every source's refs are written. A generic push
     * may leave its commit out, which blanked the version's recorded commit,
     * and one with 64 characters or more answered 500 after its delivery was
     * recorded, so it could never be sent again. Null keeps what was there.
     */
    private static function commitOf(DiscoveredRef $ref): ?string
    {
        return preg_match('/^[0-9a-f]{40}$/', strtolower($ref->commitSha)) === 1 ? strtolower($ref->commitSha) : null;
    }

    /** A ref we already had: record that it is still there, and where it points. */
    private function refresh(ProjectVersion $version, DiscoveredRef $ref): ProjectVersion
    {
        $back = $version->ref_disappeared_at !== null || $version->unlisted_by_sync;

        $version->forceFill([
            'ref_commit_sha' => self::commitOf($ref) ?? $version->ref_commit_sha,
            'ref_seen_at' => now(),

            /*
             * 🛑 Cleared, with the hiding a sync did for the same reason, and
             * nothing else is. A ref that came back is not a version somebody
             * reactivated: if an operator deactivated or hid it, that decision
             * stands. §8.6.15 separates "the ref disappeared" from "the version
             * is off" precisely so one cannot undo the other.
             */
            'ref_disappeared_at' => null,
            'listed' => $version->listed || $version->unlisted_by_sync,
            'unlisted_by_sync' => false,
        ])->save();

        if ($back) {
            Audit::record(
                action: 'version.ref_returned',
                actorType: ActorType::System,
                subjectType: 'project_version',
                subjectId: $version->id,
                organisationId: $version->organisation_id,
                payload: ['ref' => $ref->name, 'slug' => $version->slug, 'listed' => $version->listed],
            );
        }

        return $version;
    }

    /**
     * 🛑 §8.6.15: deactivate, never delete.
     *
     * @param  Collection<string, ProjectVersion>  $existing
     * @param  list<string>  $missing  `kind:name` of each ref no repository has
     * @return list<ProjectVersion>
     */
    private function deactivateDisappeared(Project $project, Collection $existing, array $missing): array
    {
        $gone = [];

        foreach ($existing as $key => $version) {
            if (! in_array($key, $missing, true) || $version->ref_disappeared_at !== null) {
                continue;
            }

            DB::transaction(function () use ($version): void {
                $version->forceFill([
                    'ref_disappeared_at' => now(),

                    /*
                     * Deactivated, so it leaves the flyout and stops being
                     * built — and still resolvable, because §8.6.15 says its
                     * URLs "MUST continue to resolve until an operator or an
                     * automation rule removes it".
                     *
                     * 🛑 Those two sentences look contradictory and are not.
                     * `active` is what §8.6.2 calls an axis and what
                     * `SnapshotVersion::isServable()` reads, so turning it
                     * off WOULD stop the URLs resolving. The version
                     * therefore keeps `active` and loses `listed`: absent
                     * from the list, reachable by the link somebody already
                     * has. That is exactly §8.6.2's `hidden`, which is the
                     * state this requirement is describing without naming.
                     */
                    'listed' => false,

                    // So the version is listed again when its ref returns, and
                    // one a person had already hidden is not.
                    'unlisted_by_sync' => $version->listed,
                ])->save();
            });

            Audit::record(
                action: 'version.ref_disappeared',
                actorType: ActorType::System,
                subjectType: 'project_version',
                subjectId: $version->id,
                organisationId: $project->organisation_id,
                payload: [
                    'ref' => $version->ref_name,
                    'kind' => $version->ref_kind,
                    'slug' => $version->slug,
                    'note' => 'hidden, not deleted (§8.6.15); its URLs still resolve',
                ],
            );

            $gone[] = $version;
        }

        return $gone;
    }
}
