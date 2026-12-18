<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Dashboard;

use App\Auth\Capability;
use App\Models\Build;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Models\User;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The top bar's search: the projects, versions and builds of one
 * organisation that this person may open (§17 P48 D2b; RM-325).
 *
 * 🛑 Two fences, in this order. `tenant`'s organisation scope (§8.2.1) keeps
 * every query inside the organisation in the address, so another tenant's
 * rows are never read. Then §12.1's gate decides, project by project, which
 * of those this person may view, and nothing under a project they may not
 * view is searched at all, not even counted. A result is therefore never a
 * link to a 404, and the absence of a result says nothing about a project
 * the person cannot see.
 *
 * Read-only, and only what the pages it leads to already show (§8.19.1).
 */
final class OrganisationSearchController
{
    /** Results shown for each kind; enough to choose from, few enough to read. */
    public const int LIMIT = 10;

    /** The longest query read. Longer is cut: no name is longer than this. */
    public const int MAX_QUERY = 100;

    /**
     * Render the results for `?q=`.
     *
     * @throws NotFoundHttpException when the request reached here without an organisation or a person
     */
    public function __invoke(Request $request): Response
    {
        $organisation = $request->attributes->get('organisation');
        $user = $request->user();
        abort_unless($organisation instanceof Organisation && $user instanceof User, 404);

        $raw = $request->query('q');
        $query = mb_substr(trim(is_string($raw) ? $raw : ''), 0, self::MAX_QUERY);
        $base = '/o/'.$organisation->slug.'/projects/';

        $results = $query === ''
            ? ['projects' => [], 'versions' => [], 'builds' => [], 'more' => false]
            : $this->search($user, $query, $base);

        return Inertia::render('Organisations/Search', [
            'organisation' => ['slug' => (string) $organisation->slug, 'name' => (string) $organisation->name],
            'query' => $query,
            ...$results,
            'limit' => self::LIMIT,
            't' => [
                ...(array) __('dashboard.find'),
                'states' => __('dashboard.overview.states'),
            ],
        ]);
    }

    /**
     * @return array{projects: list<array{name: string, slug: string, href: string}>, versions: list<array{slug: string, language: string, project: string, href: string}>, builds: list<array{id: string, project: string, version: string, state: string, finished_at: string|null, href: string}>, more: bool}
     */
    private function search(User $user, string $query, string $base): array
    {
        // §12.1: the gate is the only call site, asked once per project.
        /** @var array<string, Project> $viewable */
        $viewable = Project::query()
            ->orderBy('slug')
            ->get()
            ->filter(static fn (Project $project): bool => $user->can(Capability::ProjectView->value, $project) === true)
            ->keyBy(static fn (Project $project): string => $project->id)
            ->all();

        if ($viewable === []) {
            return ['projects' => [], 'versions' => [], 'builds' => [], 'more' => false];
        }

        $ids = array_keys($viewable);
        $like = '%'.self::escapeLike(mb_strtolower($query)).'%';
        $more = false;

        $projects = [];
        foreach ($viewable as $project) {
            if (str_contains(mb_strtolower((string) $project->name), mb_strtolower($query))
                || str_contains(mb_strtolower((string) $project->slug), mb_strtolower($query))) {
                $projects[] = [
                    'name' => (string) $project->name,
                    'slug' => (string) $project->slug,
                    'href' => $base.$project->slug,
                ];
            }
        }
        if (count($projects) > self::LIMIT) {
            $projects = array_slice($projects, 0, self::LIMIT);
            $more = true;
        }

        $versionRows = ProjectVersion::query()
            ->whereIn('project_id', $ids)
            ->whereRaw('LOWER(slug) LIKE ?', [$like])
            ->orderBy('slug')
            ->limit(self::LIMIT + 1)
            ->get();
        $more = $more || $versionRows->count() > self::LIMIT;

        $versions = [];
        foreach ($versionRows->take(self::LIMIT) as $version) {
            $project = $viewable[$version->project_id];
            $versions[] = [
                'slug' => (string) $version->slug,
                'language' => (string) $version->language,
                'project' => (string) $project->name,
                'href' => $base.$project->slug.'/versions',
            ];
        }

        return [
            'projects' => $projects,
            'versions' => $versions,
            ...$this->builds($query, $ids, $viewable, $base, $more),
        ];
    }

    /**
     * Builds, by any run of their identifier's hex. The list and a build's
     * page name a build by its last eight characters, so that is what a
     * person types. Anything that is not hex matches no build.
     *
     * @param  list<string>  $ids
     * @param  array<string, Project>  $viewable
     * @return array{builds: list<array{id: string, project: string, version: string, state: string, finished_at: string|null, href: string}>, more: bool}
     */
    private function builds(string $query, array $ids, array $viewable, string $base, bool $more): array
    {
        if (preg_match('/\A[0-9a-f]{4,32}\z/i', $query) !== 1) {
            return ['builds' => [], 'more' => $more];
        }

        $rows = Build::query()
            ->with('projectVersion')
            ->whereIn('project_version_id', ProjectVersion::query()->whereIn('project_id', $ids)->select('id'))
            // Hex only, checked above: the pattern cannot carry a wildcard.
            ->whereRaw('LOWER(HEX(id)) LIKE ?', ['%'.strtolower($query).'%'])
            ->orderByDesc('created_at')
            ->limit(self::LIMIT + 1)
            ->get();

        $builds = [];
        foreach ($rows->take(self::LIMIT) as $build) {
            $version = $build->projectVersion;

            if (! $version instanceof ProjectVersion) {
                continue;
            }

            $project = $viewable[$version->project_id];
            $hex = bin2hex($build->id);
            $builds[] = [
                'id' => $hex,
                'project' => (string) $project->name,
                'version' => (string) $version->slug,
                'state' => (string) $build->state,
                'finished_at' => $build->finished_at?->toIso8601String(),
                'href' => $base.$project->slug.'/builds/'.$hex,
            ];
        }

        return ['builds' => $builds, 'more' => $more || $rows->count() > self::LIMIT];
    }

    /** `%` and `_` in a query are characters to find, not wildcards. */
    private static function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }
}
