<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Seo;

use App\Auth\OrganisationContext;
use App\Serving\CanonicalLocations;
use Illuminate\Support\Facades\DB;

/**
 * 🛑 §8.2.7's visibility-filtered project index — the single query behind it.
 *
 * > "The system MUST serve a visibility-filtered project index at the
 * > documentation apex and at the dashboard root for anonymous visitors, with
 * > installation branding, its own `robots.txt` and `sitemap.xml`. 🛑 Private
 * > projects MUST be absent from it, and their absence MUST be
 * > indistinguishable from non-existence."
 *
 * **One method, no parameters, and that is the design.** There is no
 * `forPrincipal()`, no `includePrivate` flag and no optional argument, because
 * the index is not a listing of what *you* may see — it is the installation's
 * statement of what *exists publicly*, and §8.12.23 makes a load-bearing
 * decision out of exactly that:
 *
 * > "A 401 challenge is permitted in exactly two cases: … (b) the resource's
 * > **existence is already public**, because the project appears in the
 * > visibility-filtered index of §8.2.7."
 *
 * 🛑 So an index that varied by principal would make the 401-versus-404
 * decision vary by principal too, and §8.11-era work spent a whole phase
 * establishing that the denial outcome is decided by authorisation state and
 * never by anything the client supplies. A member's own list of projects is
 * the dashboard, behind authentication; it is not this.
 *
 * **Four conditions, each for a different reason.** A project appears when:
 *
 * 1. `projects.visibility = 'public'` — §8.2.10's single kill switch, which
 *    §12.3 evaluates first and which dominates version visibility.
 * 2. it is not soft-deleted — §8.2.8 reserves the slug against reuse, so a
 *    deleted project's row survives and would otherwise keep being listed.
 * 3. it has at least one **published** version that is itself `public` —
 *    because the page is a set of links, and a link to a project with nothing
 *    published is a 404 published to a crawler.
 * 4. it has a canonical mount that can serve — {@see CanonicalLocations}
 *    answers null for a deleted mount or a suspended host, and §8.10.6
 *    forbids serving those at all.
 *
 * **Not cached, deliberately.** A visibility-filtered list is precisely where
 * a stale cache entry becomes a disclosure: §8.12.13 treats a visibility
 * change as an access-stopping event requiring an epoch bump, and there is no
 * installation-wide epoch to key this on — the per-project `routing_epoch`
 * cannot invalidate a list whose membership *changed*. The query is one
 * indexed pass over `projects` joined to `project_versions`, and the
 * per-project canonical lookup is already cached by epoch. If this ever needs
 * a cache, it needs an epoch of its own first, and that is an amendment
 * (§1.1), not an optimisation.
 */
final readonly class PublicProjectIndex
{
    /**
     * 🛑 The most rows the page and the sitemap will carry.
     *
     * Not a performance guard — a **termination** guard. §9.2 budgets the
     * apex page like any other public response, and `Sitemap::MAX_URLS` is
     * 50,000 by the protocol's own limit. An installation past this ceiling
     * has outgrown a single flat index and needs §8.2.5's collections, which
     * is a design conversation and not something to discover as a timeout.
     *
     * Ordered by name before the limit is applied, so which rows are dropped
     * is deterministic rather than whatever the optimiser returned first.
     */
    public const int CEILING = 2_000;

    /**
     * @param  OrganisationContext  $context  reads across organisations
     * @param  CanonicalLocations  $canonical  a project's canonical mount (§8.10.3)
     */
    public function __construct(
        private OrganisationContext $context,
        private CanonicalLocations $canonical,
    ) {}

    /**
     * Every publicly-existing project, ordered by name.
     *
     * @return list<PublicProjectEntry>
     */
    public function entries(): array
    {
        $entries = [];

        foreach ($this->rows() as $row) {
            $location = $this->canonical->for($row->id, (int) $row->routing_epoch);

            /*
             * 🛑 Condition 4, and it is a `continue` rather than a fallback.
             * A project whose canonical mount is gone has no public URL, and
             * building one from the request host would publish an alias as
             * the original — {@see CanonicalLocations} says the same thing
             * about §8.11.9's canonical link, for the same reason.
             */
            if ($location === null) {
                continue;
            }

            $entries[] = new PublicProjectEntry(
                name: (string) $row->name,
                description: $row->description === null ? null : (string) $row->description,
                url: $location->origin.$this->path($location->pathPrefix),
            );
        }

        return $entries;
    }

    /**
     * The candidate rows: conditions 1, 2 and 3.
     *
     * @return list<object{id: string, name: string, description: string|null, routing_epoch: int|string}>
     */
    private function rows(): array
    {
        /** @var list<object{id: string, name: string, description: string|null, routing_epoch: int|string}> */
        return $this->context->acrossAllOrganisations(fn (): array => DB::table('projects')
            ->where('projects.visibility', 'public')
            ->whereNull('projects.deleted_at')
            /*
             * 🛑 `whereExists`, not a join. A join would return one row per
             * published version and the page would list a project four
             * times; `DISTINCT` would hide that behind a keyword instead of
             * saying that the question is "is there at least one".
             */
            ->whereExists(fn ($query) => $query
                ->select(DB::raw('1'))
                ->from('project_versions')
                ->whereColumn('project_versions.project_id', 'projects.id')
                ->where('project_versions.published', true)
                // 🛑 Active, and not a preview: a project whose only version was
                // deactivated was still named here, linking to a 404, and a
                // pull request's preview is no project's documentation
                // (RM-796, B28-15).
                ->where('project_versions.active', true)
                ->where('project_versions.kind', '!=', 'preview')
                ->where('project_versions.visibility', 'public')
                ->whereNull('project_versions.deleted_at')
                ->whereNotNull('project_versions.published_manifest_id'))
            ->orderBy('projects.name')
            ->orderBy('projects.id')
            ->limit(self::CEILING)
            ->get(['projects.id', 'projects.name', 'projects.description', 'projects.routing_epoch'])
            ->all());
    }

    /**
     * A mount prefix as a URL path: always absolute, always one trailing slash.
     *
     * The root mount stores `''`, which would make `https://host` without it —
     * a URL a crawler will follow to a redirect rather than the document.
     */
    private function path(string $prefix): string
    {
        $trimmed = trim($prefix, '/');

        return $trimmed === '' ? '/' : '/'.$trimmed.'/';
    }
}
