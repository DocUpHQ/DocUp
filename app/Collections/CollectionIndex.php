<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Collections;

use App\Access\ReaderGate;
use App\Auth\AccessLevel;
use App\Auth\OrganisationContext;
use App\Models\Collection;
use App\Models\CollectionProject;
use App\Serving\ManifestReader;
use App\Serving\RoutingSnapshotLoader;
use Illuminate\Support\Facades\DB;

/**
 * 🛑 The anonymous reader's view of a collection (§8.2.7, §8.12.8).
 *
 * > "🛑 Private projects MUST be absent from it, and their absence MUST be
 * > indistinguishable from non-existence." (§8.2.7, of the project index; a
 * > collection index is the same promise over a smaller set.)
 *
 * 🛑 **Two filters, and the second is the decision.** The stored columns
 * §8.12.8 intersects come first, because they are cheap and fail closed: a
 * member that is not public by its project and its mount is absent without
 * a policy read. What survives is then decided by `EffectiveAccess`,
 * through {@see ReaderGate::anonymousMayRead()}, at the member's default
 * version root, with that version's visibility and the root component's
 * ceiling (RM-495). The columns alone listed a member whose reader policy
 * refuses anonymous readers, or whose default version is private, and
 * §4.3/7 gives that decision one call site, which this is.
 *
 * Anonymous, not the reader in front of the page. The addons payload is
 * per reader, but a member list that grew when a reader signed in would tell
 * them which private projects share the collection, which is §8.2.7's
 * disclosure by another route.
 *
 * Fail-closed is the right direction for the error: a member wrongly absent
 * is a missing link, a member wrongly present is a disclosure.
 */
final readonly class CollectionIndex
{
    /**
     * @param  OrganisationContext  $context  reads across organisations
     * @param  ReaderGate  $gate  §8.12.21's gate, asked for an anonymous reader
     * @param  ManifestReader  $manifests  the root component's ceiling (§8.7.7)
     */
    public function __construct(
        private OrganisationContext $context,
        private ReaderGate $gate,
        private ManifestReader $manifests,
    ) {}

    /**
     * The collection a project belongs to, or leads, with the members an
     * anonymous reader may see; null when it is in none.
     *
     * A project in two collections shows the one it joined first, so the
     * answer does not change when a later collection is made.
     *
     * @param  string  $projectId  raw 16 bytes
     * @return array{slug: string, name: string, members: list<CollectionMember>}|null
     */
    public function forProject(string $projectId): ?array
    {
        $collection = $this->context->acrossAllOrganisations(function () use ($projectId): ?Collection {
            $membership = CollectionProject::query()
                ->where('project_id', $projectId)
                ->orderBy('created_at')
                ->first();

            if ($membership !== null) {
                return Collection::query()->whereKey($membership->collection_id)->first();
            }

            return Collection::query()->where('parent_project_id', $projectId)->first();
        });

        if (! $collection instanceof Collection) {
            return null;
        }

        return [
            'slug' => (string) $collection->slug,
            'name' => (string) $collection->name,
            'members' => $this->publicMembersOf($collection),
        ];
    }

    /**
     * The members an anonymous reader may see, in presentation order.
     *
     * The parent project is included — it is part of the collection a reader
     * sees, even though it is not a `collection_projects` row — and is
     * subject to exactly the same filter. A private parent with public
     * members yields an index of the members and no parent, which is correct:
     * nothing about the parent's existence is revealed.
     *
     * @return list<CollectionMember>
     */
    public function publicMembersOf(Collection $collection): array
    {
        return $this->context->acrossAllOrganisations(function () use ($collection): array {
            $members = [];

            foreach ($this->rowsFor($collection) as $row) {
                $visibility = AccessLevel::tryFrom((string) $row->visibility);

                if ($visibility === null) {
                    continue;
                }

                /*
                 * 🛑 §8.12.8's intersection, on the read side: the member is
                 * public only if *both* the project and the mount it is
                 * served through are. A project at `public` reached through a
                 * mount whose exposure narrows it to `members` is not a
                 * public page, and listing it would advertise a URL that is
                 * about to refuse the reader.
                 */
                if (MountExposure::effective($visibility, (string) $row->mount_exposure) !== AccessLevel::Public) {
                    continue;
                }

                /*
                 * 🛑 §8.10.6 again: a member whose host cannot serve is not
                 * in the index. Its absence here matches its absence from
                 * the resolver, which is the only way the index and the site
                 * can agree.
                 */
                if (! RoutingSnapshotLoader::canServe(
                    (string) $row->kind,
                    (string) $row->state,
                    $row->verified_at === null ? null : (string) $row->verified_at,
                )) {
                    continue;
                }

                if (! $this->anonymousMayOpen($row)) {
                    continue;
                }

                $members[] = new CollectionMember(
                    alias: (string) $row->alias,
                    projectSlug: (string) $row->slug,
                    name: (string) $row->name,
                    href: 'https://'.$row->host.'/'.($row->path_prefix === '' ? '' : $row->path_prefix.'/'),
                    isParent: (bool) $row->is_parent,
                );
            }

            return $members;
        });
    }

    /**
     * 🛑 Whether an anonymous reader landing on the member's root would be
     * let in: its default version, decided by `EffectiveAccess`.
     *
     * The root redirects to the default version (§8.9.7), so that is the
     * page the link opens. A member with no default version, or one that
     * has published nothing, is absent: the link would be a 404.
     *
     * @param  object{project_id: string, visibility: string, mount_exposure: string, authz_epoch: int|string|null, version_slug: string|null, version_visibility: string|null, version_language: string|null, published_manifest_id: string|null}  $row
     */
    private function anonymousMayOpen(object $row): bool
    {
        if (! is_string($row->version_slug) || ! is_string($row->version_visibility) || ! is_string($row->published_manifest_id)) {
            return false;
        }

        return $this->gate->anonymousMayRead(
            projectId: $row->project_id,
            projectVisibility: $row->visibility,
            versionVisibility: $row->version_visibility,
            mountExposure: $row->mount_exposure,
            versionSlug: $row->version_slug,
            authzEpoch: (int) $row->authz_epoch,
            componentCeiling: $this->manifests->ceilingForPath($row->published_manifest_id, ''),
            language: $row->version_language ?? 'en',
        );
    }

    /**
     * Parent and members as one ordered row set.
     *
     * One query rather than two, because the parent is filtered by the same
     * rules and a second query would be a second place to forget one of them.
     * The parent sorts first — it is the collection's root and a flyout that
     * listed it between two members would read as a sibling.
     *
     * @return list<object{alias: string, project_id: string, authz_epoch: int|string|null, version_slug: string|null, version_visibility: string|null, version_language: string|null, published_manifest_id: string|null, slug: string, name: string, visibility: string, mount_exposure: string, path_prefix: string, host: string, kind: string, state: string, verified_at: string|null, is_parent: int, position: int}>
     */
    private function rowsFor(Collection $collection): array
    {
        /*
         * An inner join on the mount, so a member with no
         * `domain_mount_id` is absent. That is correct rather than
         * incidental: an unmounted membership has no URL, and a reader-facing
         * index entry whose link went nowhere would be worse than no entry.
         */
        $members = DB::table('collection_projects')
            ->join('projects', 'projects.id', '=', 'collection_projects.project_id')
            ->leftJoin('project_versions as default_versions', 'default_versions.id', '=', 'projects.default_version_id')
            ->join('domain_mounts', 'domain_mounts.id', '=', 'collection_projects.domain_mount_id')
            ->join('domains', 'domains.id', '=', 'domain_mounts.domain_id')
            ->where('collection_projects.collection_id', $collection->id)
            ->whereNull('projects.deleted_at')
            ->select([
                'collection_projects.alias',
                'projects.id as project_id',
                'projects.authz_epoch',
                'default_versions.slug as version_slug',
                'default_versions.visibility as version_visibility',
                'default_versions.language as version_language',
                'default_versions.published_manifest_id',
                'projects.slug',
                'projects.name',
                'projects.visibility',
                'domain_mounts.mount_exposure',
                'domain_mounts.path_prefix',
                'domains.host',
                'domains.kind',
                'domains.state',
                'domains.verified_at',
                DB::raw('0 as is_parent'),
                'collection_projects.position',
            ]);

        if (is_string($collection->parent_project_id)) {
            $parent = DB::table('projects')
                ->join('domain_mounts', 'domain_mounts.project_id', '=', 'projects.id')
                ->join('domains', 'domains.id', '=', 'domain_mounts.domain_id')
                ->leftJoin('project_versions as default_versions', 'default_versions.id', '=', 'projects.default_version_id')
                ->where('projects.id', $collection->parent_project_id)
                ->where('domain_mounts.mode', 'canonical')
                ->whereNull('projects.deleted_at')
                ->select([
                    DB::raw("'' as alias"),
                    'projects.id as project_id',
                    'projects.authz_epoch',
                    'default_versions.slug as version_slug',
                    'default_versions.visibility as version_visibility',
                    'default_versions.language as version_language',
                    'default_versions.published_manifest_id',
                    'projects.slug',
                    'projects.name',
                    'projects.visibility',
                    'domain_mounts.mount_exposure',
                    'domain_mounts.path_prefix',
                    'domains.host',
                    'domains.kind',
                    'domains.state',
                    'domains.verified_at',
                    DB::raw('1 as is_parent'),
                    DB::raw('0 as position'),
                ]);

            $members = $parent->unionAll($members);
        }

        /** @var list<object{alias: string, project_id: string, authz_epoch: int|string|null, version_slug: string|null, version_visibility: string|null, version_language: string|null, published_manifest_id: string|null, slug: string, name: string, visibility: string, mount_exposure: string, path_prefix: string, host: string, kind: string, state: string, verified_at: string|null, is_parent: int, position: int}> */
        return $members
            ->orderByDesc('is_parent')
            ->orderBy('position')
            ->orderBy('alias')
            ->get()
            ->all();
    }
}
