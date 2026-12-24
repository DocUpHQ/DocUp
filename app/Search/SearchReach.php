<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Search;

use App\Auth\OrganisationContext;
use App\Models\Collection;
use App\Serving\RoutingSnapshot;
use App\Serving\SnapshotMount;
use Illuminate\Support\Facades\DB;

/**
 * 🛑 §8.16.10's reach: which mounts a query is allowed to *look* at, before
 * anybody asks whether this reader may read them.
 *
 * > §8.16.10: "Search MUST support project, collection and version filters,
 * > cross-project search within a collection, a public search API, and search
 * > analytics."
 *
 * This class turns §8.16.12's scope *requests* into a set of mounts, and
 * then hands that set to {@see SearchScopes}, which authorises every
 * version of every one of them through the one function.
 *
 * ## 🛑 Reach is not access, and keeping them apart is the design
 *
 * Nothing here decides what a reader may read. A mount this class returns is a
 * mount `EffectiveAccess` will be asked about, once per version, exactly as the
 * single-project path already does — so widening reach cannot widen access, and
 * the worst a bug here can do is make a search look in a place that then
 * refuses it. The reverse split would have been the dangerous one: a class that
 * both chose the projects and decided the answer could skip the second step for
 * the ones it had already "checked".
 *
 * ## 🛑 Every mount comes from the host's own routing snapshot
 *
 * Not from the collection, and not from the database's idea of where a project
 * lives. §8.9.4 forbids a request header selecting a project and §8.16.5 computes
 * result URLs from the manifest's mount table, so a project that is not mounted
 * on *this* host has no URL this search could emit —
 * {@see SearchResult::$href} is origin-relative because "a documentation search
 * answers on the documentation host". Reaching a project mounted elsewhere
 * would mean inventing a cross-origin URL for a reader who may not be able to
 * authenticate there, which is §8.12.14's whole subject.
 *
 * So the collection decides *membership* and the snapshot decides *presence*,
 * and a member absent from this host is absent from the search. That is also
 * why there is no federation across installations here: §17 puts it out of
 * scope for Phase 30 in as many words.
 */
final readonly class SearchReach
{
    /**
     * 🛑 The most mounts one query may reach.
     *
     * A collection grouping is a hosting shape (§8.2.6) and a portal host can
     * carry a lot of them. {@see SearchScopes::MAX_SCOPE_ROWS} caps the scope
     * *rows* that come back, but that cap is applied after the per-version gate
     * calls — and those calls are the cost: one `EffectiveAccess` evaluation per
     * version per mount. §9.2 budgets search at p95 < 200 ms, so the bound has
     * to be on the work rather than on the result.
     *
     * Sixty-four is a collection an operator built by hand; a portal larger
     * than that is one §8.16.1 already recommends Meilisearch to.
     *
     * 🛑 The truncation is **stated rather than silent** — `docs/operator/docs/
     * search.md`, "The ceiling: 64 mounts per query". Not in §8.16.12's
     * capability matrix, which an earlier draft of this comment claimed: that
     * matrix is per *driver* and lists query syntax a driver cannot support,
     * and this cap is neither. Filing a reach limit there would have told an
     * operator comparing engines that switching to Meilisearch lifts it, which
     * it does not.
     */
    public const int MAX_MOUNTS = 64;

    /** @param  OrganisationContext  $context  reads across organisations */
    public function __construct(private OrganisationContext $context) {}

    /**
     * The mounts this query may look at, resolved mount first.
     *
     * 🛑 The resolved mount is **always** in the set when the request does not
     * name a scope, and never silently absent when one does: a reader who asks
     * for `collection:x` while reading a project outside `x` gets nothing at all
     * rather than their own project's results, because answering a different
     * question than the one asked is the worst failure a filter can have.
     *
     * @param  RoutingSnapshot|null  $snapshot  the host's own snapshot, which is
     *                                          the only source of mounts here.
     *                                          🛑 Null for a caller with no host
     *                                          — the artisan command and the
     *                                          operator UI — and then every
     *                                          cross-project request reaches
     *                                          nothing. A caller that cannot
     *                                          see which projects share the host
     *                                          cannot tell whether it is
     *                                          answering the question that was
     *                                          asked, and silently searching one
     *                                          project instead of a collection
     *                                          answers a different question.
     * @param  SnapshotMount  $resolved  the mount the reader's path resolved to
     * @param  list<ScopeRequest>  $requests  §8.16.12's scope filters, as parsed
     * @return list<SnapshotMount> empty when the request reaches nothing, which
     *                             is a complete answer and not an error
     */
    public function forQuery(?RoutingSnapshot $snapshot, SnapshotMount $resolved, array $requests): array
    {
        $collections = [];
        $projects = [];
        $accessible = false;

        foreach ($requests as $request) {
            match ($request->kind) {
                ScopeKind::Collection => $collections[] = $request->slug,
                ScopeKind::Project => $projects[] = $request->slug,
                ScopeKind::Accessible => $accessible = true,
            };
        }

        $siblings = $snapshot instanceof RoutingSnapshot ? $snapshot->mounts : null;

        if ($collections !== []) {
            return $siblings === null ? [] : $this->withinCollections($siblings, $resolved, $collections, $projects);
        }

        if ($projects !== []) {
            return $siblings === null
                ? ($projects === [$resolved->project->slug] ? [$resolved] : [])
                : $this->namedProjects($siblings, $resolved, $projects);
        }

        if ($accessible) {
            /*
             * 🛑 §8.16.12's `self:me` — "the reader's own accessible set" —
             * which is satisfied by construction within one
             * project and meaningful only here.
             *
             * Every mount on the host is reached, and every version of every one
             * of them is then put to `EffectiveAccess`. So the set the reader
             * ends up searching *is* their accessible set on this host: not
             * because this class worked out what they may read, but because it
             * declined to narrow and let the one function answer. That is the
             * only honest way to implement "the reader's own accessible set" —
             * any shortcut here would be a second access decision.
             *
             * Bounded by the host rather than by the installation, for the
             * reason in the class docblock: a project mounted elsewhere has no
             * URL this search could return.
             */
            return $this->capped([$resolved, ...($siblings ?? [])]);
        }

        return [$resolved];
    }

    /**
     * Every mount whose project is a member of one of the named collections.
     *
     * 🛑 **The resolved project must itself be a member.** Otherwise a reader
     * on any public project could name any collection and learn from the result
     * count whether it exists and what is in it — §8.2.5 makes a collection a
     * presentation construct with no access column of its own, so there is no
     * per-collection permission to consult and the containment check is the
     * whole of the non-disclosure. A non-member asking gets an empty set, which
     * is indistinguishable from a collection with nothing matching.
     *
     * @param  list<SnapshotMount>  $siblings  every mount on the host
     * @param  list<string>  $slugs  collection slugs as typed
     * @param  list<string>  $projects  any `project:` filters, which narrow further
     * @return list<SnapshotMount>
     */
    private function withinCollections(
        array $siblings,
        SnapshotMount $resolved,
        array $slugs,
        array $projects,
    ): array {
        $members = $this->membersOf($slugs, $resolved->project->organisationId, candidates: self::projectIdsOf([$resolved, ...$siblings]));

        if (! in_array($resolved->project->id, $members, true)) {
            return [];
        }

        $mounts = [];

        foreach ([$resolved, ...$siblings] as $mount) {
            if (! in_array($mount->project->id, $members, true)) {
                continue;
            }

            if ($projects !== [] && ! in_array($mount->project->slug, $projects, true)) {
                /*
                 * `collection:api project:docup` is a narrowing of the
                 * collection, not a second set unioned with it. §8.16.12 gives
                 * the filters no boolean grammar at all, so the only reading
                 * that is not invented is intersection.
                 */
                continue;
            }

            $mounts[] = $mount;
        }

        return $this->capped($mounts);
    }

    /**
     * The mounts named by `project:` filters.
     *
     * 🛑 A project other than the resolved one is reachable **only** where the
     * two share a collection, because §8.16.10 gives cross-project search as
     * "cross-project search **within a collection**" and nothing wider. A
     * `project:` filter is otherwise a narrowing
     * of the resolved project, or nothing.
     *
     * @param  list<SnapshotMount>  $siblings  every mount on the host
     * @param  list<string>  $slugs  project slugs as typed
     * @return list<SnapshotMount>
     */
    private function namedProjects(array $siblings, SnapshotMount $resolved, array $slugs): array
    {
        if ($slugs === [$resolved->project->slug]) {
            return [$resolved];
        }

        $shared = $this->collectionsOf($resolved->project->id, $resolved->project->organisationId);

        if ($shared === []) {
            /*
             * The resolved project is in no collection, so there is nothing to
             * search across. A filter naming another project narrows to
             * nothing; one naming this project is the line above.
             */
            return in_array($resolved->project->slug, $slugs, true) ? [$resolved] : [];
        }

        $members = $this->membersOf($shared, $resolved->project->organisationId, bySlug: false, candidates: self::projectIdsOf([$resolved, ...$siblings]));
        $mounts = [];

        foreach ([$resolved, ...$siblings] as $mount) {
            if (! in_array($mount->project->slug, $slugs, true)) {
                continue;
            }

            if (! in_array($mount->project->id, $members, true)) {
                /*
                 * Named, mounted on this host, and not in any collection the
                 * reader's own project belongs to. Unreachable, and silently:
                 * refusing out loud would confirm the project exists.
                 */
                continue;
            }

            $mounts[] = $mount;
        }

        return $this->capped($mounts);
    }

    /**
     * The project ids in the named collections.
     *
     * 🛑 Read **across organisations** with an explicit `organisation_id`
     * predicate, which is the pattern {@see SearchScopes::rowsFor()} states the
     * reason for: on the serving path the tenant was already decided by the
     * host, and re-deriving it would be a second answer to a settled question.
     * The predicate is what scopes the read, and it came from the routing
     * snapshot rather than from the reader.
     *
     * @param  list<string>  $slugs  collection slugs, or ids when `$bySlug` is false
     * @param  list<string>  $candidates  raw ids of the projects mounted on this host
     * @return list<string> raw 16-byte project ids
     */
    private function membersOf(array $slugs, ?string $organisationId, bool $bySlug = true, array $candidates = []): array
    {
        if ($slugs === [] || $organisationId === null || $candidates === []) {
            return [];
        }

        /** @var list<string> */
        return $this->context->acrossAllOrganisations(function () use ($slugs, $organisationId, $bySlug, $candidates): array {
            $collections = DB::table('collections')
                ->where('organisation_id', $organisationId)
                ->whereIn($bySlug ? 'slug' : 'id', $slugs)
                ->pluck('id')
                ->all();

            if ($collections === []) {
                return [];
            }

            /*
             * 🛑 Asked about the projects mounted on this host, not read
             * whole and cut. A limit with no order kept some 256 members of a
             * 300-project portal, and a reader on one of the rest always got
             * nothing (RM-796, B28-12). The candidates bound the query as the
             * limit did, without leaving anyone out.
             */
            $rows = DB::table('collection_projects')
                ->where('organisation_id', $organisationId)
                ->whereIn('collection_id', $collections)
                ->whereIn('project_id', $candidates)
                ->pluck('project_id')
                ->all();

            $out = [];

            foreach ($rows as $id) {
                if (is_string($id)) {
                    $out[] = $id;
                }
            }

            return $out;
        });
    }

    /**
     * The collections one project belongs to.
     *
     * @return list<string> raw 16-byte collection ids
     */
    private function collectionsOf(string $projectId, ?string $organisationId): array
    {
        if ($organisationId === null) {
            return [];
        }

        /** @var list<string> */
        return $this->context->acrossAllOrganisations(function () use ($projectId, $organisationId): array {
            $rows = DB::table('collection_projects')
                ->where('organisation_id', $organisationId)
                ->where('project_id', $projectId)
                ->limit(self::MAX_MOUNTS)
                ->pluck('collection_id')
                ->all();

            $out = [];

            foreach ($rows as $id) {
                if (is_string($id)) {
                    $out[] = $id;
                }
            }

            return $out;
        });
    }

    /**
     * One mount per project, in a deterministic order, capped.
     *
     * 🛑 Deduplicated **by project**, not by mount. A project mounted twice on
     * one host — §8.2.6's path-prefix portal beside its own canonical mount — is
     * one index and one authorisation answer, and reaching it twice would
     * double every result it contributed. {@see AuthorisedScope::documentKeys()}
     * deduplicates build keys for the engine's filter, but the per-version gate
     * calls would already have been made twice, so the saving is here.
     *
     * Ordered by the project's slug after the resolved mount, so two identical
     * queries reach the same set in the same order and a truncated set is
     * truncated the same way. {@see Collection::PROJECTS_SEGMENT} ordering —
     * the member `position` — is a presentation concern and deliberately not
     * used: a reordering in the admin UI must not change which projects a
     * capped search can see.
     *
     * @param  list<SnapshotMount>  $mounts
     * @return list<SnapshotMount>
     */
    private function capped(array $mounts): array
    {
        $seen = [];
        $out = [];

        foreach ($mounts as $mount) {
            if (isset($seen[$mount->project->id])) {
                continue;
            }

            $seen[$mount->project->id] = true;
            $out[] = $mount;
        }

        $first = array_slice($out, 0, 1);
        $rest = array_slice($out, 1);

        usort($rest, static fn (SnapshotMount $a, SnapshotMount $b): int => strcmp($a->project->slug, $b->project->slug));

        return array_slice([...$first, ...$rest], 0, self::MAX_MOUNTS);
    }

    /**
     * The raw project ids of some mounts.
     *
     * @param  list<SnapshotMount>  $mounts
     * @return list<string>
     */
    private static function projectIdsOf(array $mounts): array
    {
        return array_values(array_unique(array_map(static fn (SnapshotMount $mount): string => $mount->project->id, $mounts)));
    }
}
