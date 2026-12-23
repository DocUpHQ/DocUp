<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Composition;

use App\Artifacts\Publisher;
use App\Audit\ActorType;
use App\Audit\Audit;
use App\Auth\AccessLevel;
use App\Models\Component;
use App\Models\ComponentMount;
use App\Models\ComponentSource;
use App\Models\ProjectVersion;
use App\Models\Repository;
use App\Support\Invalidation;
use App\Support\Uuid;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * §8.7.1's component identity, and the move that proves it was worth
 * having.
 *
 * > "The unit a repository contributes MUST be a **component**: an
 * > organisation-scoped, repository-independent identity,
 * > `UNIQUE (organisation_id, key)`, whose current location is a child
 * > `component_sources` row of `(repository_id, source_path, module)`.
 * > Moving, renaming, splitting or re-hosting a repository MUST require
 * > **no change to any consuming project's mounts**. Binding component
 * > identity to the repository is the one lifecycle case that cannot be
 * > fixed later without touching every consumer."
 *
 * 🛑 The whole design is in {@see moveSource()}, which updates one row and
 * is asserted to leave every `component_mounts` row untouched. Everything
 * else here exists so that method has something to move.
 */
final readonly class Components
{
    /**
     * Register a component.
     *
     * @param  string  $key  §8.7.1's organisation-scoped identity
     * @param  string|null  $ownerTeamId  raw 16 bytes; null means organisation-owned
     * @param  string|null  $actorId  raw 16 bytes
     *
     * @throws CompositionRefused
     */
    public function register(
        string $organisationId,
        string $key,
        string $name,
        AccessLevel $minAccess = AccessLevel::Members,
        ?string $ownerTeamId = null,
        string $defaultBaseUrlMode = 'relative',
        ?string $actorId = null,
    ): Component {
        /*
         * 🛑 A key is addressable by itself. The API looks a component up by
         * id first when the reference is UUID-shaped, so a key copied from
         * another component's id made every later request by that key, a
         * DELETE included, act on the other one; and a slash cannot travel in
         * a path segment (RM-781, B34-9). Here, so every caller is held to it.
         */
        if (Str::isUuid($key) || str_contains($key, '/')) {
            throw CompositionRefused::of(
                CompositionRejection::ComponentKeyUnaddressable,
                '"'.$key.'" cannot be a component key: it is shaped like an identifier or holds a slash',
            );
        }

        // §8.22.4 (RM-521): the change and its audit event commit together, or neither does.
        return DB::transaction(function () use ($organisationId, $key, $name, $minAccess, $ownerTeamId, $defaultBaseUrlMode, $actorId): Component {
            $component = new Component;

            try {
                $component->forceFill([
                    'id' => Uuid::v7(),
                    'organisation_id' => $organisationId,
                    'key' => $key,
                    'owner_team_id' => $ownerTeamId,
                    'name' => $name,

                    /*
                     * 🛑 `members` by default, not `public`. §8.7.7 makes this a
                     * confidentiality ceiling owned by the source, and a default
                     * of `public` would mean every component registered without
                     * a thought could be mounted on a public project. Defaults
                     * decide what most installations end up with; this one is
                     * the restrictive direction on purpose, and loosening it is
                     * §8.7.7's "separate audited action".
                     */
                    'min_access' => $minAccess->value,
                    'default_base_url_mode' => $defaultBaseUrlMode,
                    'state' => 'active',
                ])->save();
            } catch (UniqueConstraintViolationException) {
                throw CompositionRefused::of(
                    CompositionRejection::ComponentKeyTaken,
                    '"'.$key.'" is already a component key in this organisation',
                );
            }

            Audit::record(
                action: 'component.registered',
                actorType: $actorId === null ? ActorType::System : ActorType::User,
                organisationId: $organisationId,
                actorId: $actorId,
                subjectType: 'component',
                subjectId: $component->id,
                payload: ['key' => $key, 'min_access' => $minAccess->value],
            );

            return $component;
        });
    }

    /**
     * Attach a repository and a path to a component (§8.7.1's child row).
     *
     * @param  string  $sourcePath  '' for the repository root
     * @param  list<string>|null  $pathFilters  §8.5.4's gating, per source
     * @param  string|null  $actorId  raw 16 bytes
     *
     * @throws CompositionRefused when that path of that repository is already another component's source
     */
    public function attachSource(
        Component $component,
        Repository $repository,
        string $sourcePath = '',
        string $module = 'ROOT',
        ?array $pathFilters = null,
        ?string $actorId = null,
    ): ComponentSource {
        // §8.22.4 (RM-521): the change and its audit event commit together, or neither does.
        return DB::transaction(function () use ($component, $repository, $sourcePath, $module, $pathFilters, $actorId): ComponentSource {
            /*
             * 🛑 A detached source is only soft-deleted and still holds §10.2's
             * unique key (RM-582). Attaching it again inserted a second row and
             * answered 500 for the thirty days until the purge; it is brought
             * back instead. One still attached elsewhere is refused by name.
             */
            $existing = ComponentSource::withTrashed()
                ->where('repository_id', $repository->id)
                ->where('source_path', $sourcePath)
                ->where('module', $module)
                ->lockForUpdate()
                ->first();

            if ($existing instanceof ComponentSource && ! $existing->trashed()) {
                throw CompositionRefused::of(
                    CompositionRejection::SourceTaken,
                    '"'.($sourcePath === '' ? '/' : $sourcePath).'" of this repository is already a source of another component',
                );
            }

            $source = $existing ?? new ComponentSource;

            $source->forceFill([
                'id' => $existing instanceof ComponentSource ? $existing->id : Uuid::v7(),
                'deleted_at' => null,
                'organisation_id' => $component->organisation_id,
                'component_id' => $component->id,
                'repository_id' => $repository->id,
                'source_path' => $sourcePath,
                'module' => $module,
                'priority' => 100,

                /*
                 * §8.5.4's changed-path gating, held per SOURCE rather than per
                 * project. A monorepo's three components each have their own
                 * subtree, and "did this push touch my subtree?" is a question
                 * about the source, not about whoever happens to mount it —
                 * which is what lets one push rebuild exactly the components it
                 * changed however many projects consume them.
                 *
                 * Null means "derive from `source_path`", which is the right
                 * answer for the overwhelming majority: a component rooted at
                 * `docs/api` is dirty when `docs/api/**` changes.
                 */
                'path_filters' => $pathFilters,
                'state' => 'active',
            ])->save();

            Audit::record(
                action: 'component.source.attached',
                actorType: $actorId === null ? ActorType::System : ActorType::User,
                organisationId: $component->organisation_id,
                actorId: $actorId,
                subjectType: 'component_source',
                subjectId: $source->id,
                payload: [
                    'component' => $component->key,
                    'repository' => Uuid::toText($repository->id),
                    'source_path' => $sourcePath,
                    'restored' => $existing instanceof ComponentSource,
                ],
            );

            return $source;
        });
    }

    /**
     * 🛑 §8.7.1's lifecycle case: move a component to a different
     * repository, or to a different path inside one.
     *
     * > "Moving, renaming, splitting or re-hosting a repository MUST require
     * > **no change to any consuming project's mounts**."
     *
     * One row changes. Every `component_mounts` row pointing at this
     * component is untouched, every published manifest goes on serving, and
     * no consuming project is notified because nothing about the component's
     * identity changed — only where its bytes come from next time.
     *
     * The alternative design, which §8.7.1 names and rejects, is identity as
     * a child of the repository: then this operation would re-point every
     * consumer by hand, and §8.7.1 calls that "the one lifecycle case that
     * cannot be fixed later".
     *
     * 🛑 **The content key changes and that is correct.** The new location
     * has a different commit, so §8.7.9's key differs and the next build is
     * a real build rather than a reuse. What must NOT change is the mounts,
     * and
     * `ComponentLifecycleTest::test_moving_a_component_to_another_repository_touches_no_mount()`
     * asserts exactly that.
     *
     * @param  string|null  $actorId  raw 16 bytes
     */
    public function moveSource(
        ComponentSource $source,
        Repository $destination,
        ?string $sourcePath = null,
        ?string $actorId = null,
    ): ComponentSource {
        // §8.22.4 (RM-521): the change and its audit event commit together, or neither does.
        return DB::transaction(function () use ($source, $destination, $sourcePath, $actorId): ComponentSource {
            $from = [
                'repository' => Uuid::toText($source->repository_id),
                'source_path' => $source->source_path,
            ];

            $source->forceFill([
                'repository_id' => $destination->id,
                'source_path' => $sourcePath ?? $source->source_path,
            ])->save();

            Audit::record(
                action: 'component.source.moved',
                actorType: $actorId === null ? ActorType::System : ActorType::User,
                organisationId: $source->organisation_id,
                actorId: $actorId,
                subjectType: 'component_source',
                subjectId: $source->id,
                payload: [
                    'from' => $from,
                    'to' => [
                        'repository' => Uuid::toText($destination->id),
                        'source_path' => $source->source_path,
                    ],
                    // The number a reader of the audit log actually wants: how
                    // many consumers this did NOT disturb.
                    'mounts_unchanged' => $this->mountCountFor($source->component_id),
                ],
            );

            return $source;
        });
    }

    /**
     * 🛑 §8.7.7's change of ceiling, which is a separate audited action.
     *
     * > "Loosening a ceiling MUST be a separate audited action that
     * > re-validates every existing mount and unpublishes any version it
     * > would declassify."
     *
     * **Loosening can declassify (B-01).** Every mount was validated against a
     * stricter ceiling when it was made, but that holds only while the version's
     * visibility stands still. A version flipped to public after a
     * `restricted` component was mounted in it is protected inside that
     * mount by the ceiling alone (§18.23, and the read-side re-evaluation
     * that exists for it), and the publish-time backstop refuses to publish
     * it again — until the ceiling is loosened. Then the re-snapshot below
     * hands the next publication, a webhook build as readily as a person, a
     * manifest that serves the component to everybody the version admits.
     *
     * So every mount is re-validated, and each published version the
     * loosening would declassify ({@see MountPolicy::declassifies()}) is
     * withdrawn through the publisher's own machinery
     * ({@see Publisher::unpublish()}): readers get a 404 and the version is
     * pinned against automatic republication, so it returns only when a
     * person republishes it under the new ceiling or unpins it. A version
     * the ceiling never protected — its own visibility already at least as
     * strict — loses nothing and stays published.
     *
     * **Tightening** has the opposite shape: the version is fine and the
     * mount is not. It is refused while any mount would be orphaned, naming
     * the versions, rather than unpublishing live documentation behind an
     * operator's back.
     *
     * 🛑 One transaction, with the component row locked first. That is the
     * lock {@see Mounts::attach()} takes before it snapshots the ceiling, so
     * a mount made concurrently is either among those re-validated here or is
     * made afterwards against the new ceiling — never made against the old
     * one and missed by both. The withdrawals, the new ceiling, the
     * re-snapshot and the audit then commit together or not at all.
     *
     * @param  Publisher|null  $publisher  defaulted from the container: it
     *                                     needs the artifact store, and the
     *                                     callers that never loosen should not
     *                                     have to build one
     * @param  string|null  $actorId  raw 16 bytes
     *
     * @throws CompositionRefused
     */
    public function setMinAccess(
        Component $component,
        AccessLevel $level,
        MountPolicy $policy = new MountPolicy,
        ?string $actorId = null,
        ?Publisher $publisher = null,
    ): Component {
        $locked = DB::transaction(function () use ($component, $level, $policy, $actorId, $publisher): Component {
            $locked = Component::query()->whereKey($component->id)->lockForUpdate()->firstOrFail();
            $previous = $locked->min_access;

            // In version order, so two changes reaching the same versions
            // lock them in the same order.
            /** @var list<ComponentMount> $mounts */
            $mounts = array_values(
                ComponentMount::query()
                    ->with('projectVersion')
                    ->where('component_id', $locked->id)
                    ->orderBy('project_version_id')
                    ->get()
                    ->all(),
            );

            if ($level->stricter($previous)) {
                $this->refuseOrphaningMounts($mounts, $level, $policy);
            }

            $unpublished = $previous->stricter($level)
                ? $this->withdrawDeclassified($locked, $mounts, $level, $policy, $actorId, $publisher)
                : [];

            $locked->forceFill(['min_access' => $level->value])->save();

            /*
             * 🛑 Re-validated mounts get a fresh snapshot. §8.7.7 denormalises
             * the ceiling into the manifest, and a snapshot left at the old
             * value would mean the serving path re-checking against a number
             * nobody holds any more. Safe to write for the versions withdrawn
             * above: what reaches a reader next is a deliberate republish.
             */
            ComponentMount::query()
                ->where('component_id', $locked->id)
                ->update(['min_access_snapshot' => $level->value]);

            if ($level->stricter($previous)) {
                self::settleTightened($locked, $actorId);
            }

            Audit::record(
                action: $level->stricter($previous) ? 'component.ceiling.tightened' : 'component.ceiling.loosened',
                actorType: $actorId === null ? ActorType::System : ActorType::User,
                organisationId: $locked->organisation_id,
                actorId: $actorId,
                subjectType: 'component',
                subjectId: $locked->id,
                payload: [
                    'from' => $previous->value,
                    'to' => $level->value,
                    // §8.22.5: identifiers only. Each also carries its own
                    // `version.unpublished` event.
                    'unpublished' => $unpublished,
                ],
            );

            return $locked;
        });

        // The caller's model, brought up to the row it just changed.
        $component->setRawAttributes($locked->getAttributes(), sync: true);

        return $component;
    }

    /**
     * 🛑 A tightened ceiling is an access change, so it moves `authz_epoch` like
     * every other (§10.8, RM-447): the crawler files that name the component's
     * pages are written again.
     *
     * Every project that still serves or could roll back to the component, found
     * through what was published and not through `component_mounts`: a component
     * detached since the last publish is still in the published manifest.
     */
    private static function settleTightened(Component $component, ?string $actorId): void
    {
        $projects = DB::table('manifest_builds')
            ->join('project_version_manifests', 'project_version_manifests.id', '=', 'manifest_builds.manifest_id')
            ->join('project_versions', 'project_versions.id', '=', 'project_version_manifests.project_version_id')
            ->where('manifest_builds.component_id', $component->id)
            ->distinct()
            ->pluck('project_versions.project_id');

        foreach ($projects as $projectId) {
            if (is_string($projectId)) {
                Invalidation::bumpAuthz($projectId, 'component ceiling', organisationId: $component->organisation_id, actorId: $actorId);
            }
        }
    }

    /**
     * Refuse a tightening that would leave a mount above its version.
     *
     * @param  list<ComponentMount>  $mounts
     *
     * @throws CompositionRefused
     */
    private function refuseOrphaningMounts(array $mounts, AccessLevel $level, MountPolicy $policy): void
    {
        $blocked = [];

        foreach ($mounts as $mount) {
            $version = $mount->projectVersion;

            if (! $version instanceof ProjectVersion) {
                continue;
            }

            if ($level->stricter($policy->effectiveVisibility($version))) {
                $blocked[] = Uuid::toText($version->id);
            }
        }

        if ($blocked !== []) {
            throw CompositionRefused::of(
                CompositionRejection::CeilingTighteningWouldOrphanMounts,
                count($blocked).' mounted version(s) would become invalid: '.implode(', ', $blocked),
            );
        }
    }

    /**
     * 🛑 §8.7.7's "unpublishes any version it would declassify".
     *
     * The ceiling a mount was last held to is the stricter of its snapshot
     * and the component's previous ceiling. They agree whenever this class
     * wrote both; where an older writer left them apart, the stricter one is
     * the protection a reader may have been relying on, and assuming the
     * looser would be assuming the disclosure away.
     *
     * Only a PUBLISHED version is withdrawn: only a published one has readers
     * whose view the loosening changes, and only a published one can be
     * unpublished. One that is not published could not have been published
     * past the old ceiling — {@see Mounts::assertPublishable()} refuses it —
     * so whatever it serves first, it serves under the new one.
     *
     * @param  Component  $component  the locked row, still at its previous
     *                                ceiling
     * @param  list<ComponentMount>  $mounts
     * @param  string|null  $actorId  raw 16 bytes
     * @return list<string> the withdrawn versions, as UUID text
     */
    private function withdrawDeclassified(
        Component $component,
        array $mounts,
        AccessLevel $level,
        MountPolicy $policy,
        ?string $actorId,
        ?Publisher $publisher,
    ): array {
        $unpublished = [];

        foreach ($mounts as $mount) {
            $version = $mount->projectVersion;

            if (! $version instanceof ProjectVersion || ! $version->published) {
                continue;
            }

            $previous = $component->min_access;
            $heldTo = $mount->min_access_snapshot->stricter($previous) ? $mount->min_access_snapshot : $previous;

            if (! $policy->declassifies($heldTo, $level, $version)) {
                continue;
            }

            $publisher ??= app(Publisher::class);

            /*
             * The pin's reason is what the person who finds the version
             * withdrawn reads first, so it names the component and the way
             * back. A component key is at most 100 characters, which keeps
             * this inside `pinned_reason`'s 255.
             */
            $withdrawn = $publisher->unpublish(
                version: $version,
                reasonCode: 'component.ceiling_loosened',
                reason: '§8.7.7: component '.$component->key
                    .' loosened to '.$level->value.' would declassify this version. Republish it deliberately, or unpin.',
                actorId: $actorId,
            );

            if ($withdrawn) {
                $unpublished[] = Uuid::toText($version->id);
            }
        }

        return $unpublished;
    }

    /** @param string $componentId raw 16 bytes */
    private function mountCountFor(string $componentId): int
    {
        return ComponentMount::query()->where('component_id', $componentId)->count();
    }
}
