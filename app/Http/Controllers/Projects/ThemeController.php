<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Projects;

use App\Branding\ThemeScope;
use App\Http\Controllers\Concerns\ServesThemeScreen;
use App\Http\Controllers\Projects\Concerns\ResolvesThemeSubjects;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Projects\ProjectNavigation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Response;

/**
 * 🛑 The dashboard's theme screen (RM-19 D1-01): §8.14.6's draft,
 * preview and publish, and §8.14.11's upload, for one project.
 *
 * This screen and the API v3 routes beside it are the branding service
 * layer's callers, without which an operator could brand nothing without
 * writing code. Both reach the same services, so a rule cannot hold on one
 * surface and not the other:
 *
 * - a draft is validated when it is saved, by {@see ThemeRevisions::draft()};
 * - a preview is {@see ThemeDelivery::previewOf()} on the chosen version,
 *   exactly what the API's preview answers and what publication will deliver;
 * - publication is refused below 3:1 unless overridden with a reason, by
 *   {@see ThemeRevisions::publish()}, which audits the override;
 * - an upload goes through {@see AssetIntake::accept()} and nothing else.
 *
 * The capability is `project.update`, as on the API, and as on the analytics
 * screen a person without it gets a 404 rather than a 403, so the screen does
 * not confirm that the project exists.
 *
 * The screen itself is {@see ServesThemeScreen}, which the organisation and
 * installation theme screens share (RM-660); this controller adds the
 * project, its versions and the gate.
 */
final class ThemeController
{
    use ResolvesThemeSubjects;
    use ServesThemeScreen;

    /**
     * The screen, with a preview when `?preview=<revision>` names one.
     *
     * @param  string  $organisationSlug  bound by ResolveOrganisation
     */
    public function show(Request $request, string $organisationSlug, Project $project): Response
    {
        $this->authorise($request, $project);

        $versions = ProjectVersion::query()
            ->where('project_id', $project->id)
            ->orderBy('language')
            ->orderBy('slug')
            ->get(['id', 'slug', 'language']);

        return $this->themeScreen(
            request: $request,
            scope: ThemeScope::project($project),
            component: 'Projects/Theme',
            props: [
                'nav' => ProjectNavigation::for($request->user(), $organisationSlug, $project, 'theme'),
                'project' => [
                    'uuid' => $project->uuid,
                    'slug' => $project->slug,
                    'name' => $project->name,
                ],
            ],
            // A version of THIS project or nothing: the pair, never the slug alone.
            versionNamed: static fn (string $slug): ?ProjectVersion => ProjectVersion::query()
                ->where('project_id', $project->id)
                ->where('slug', $slug)
                ->orderBy('language')
                ->first(),
            versions: array_values($versions->map(static fn (ProjectVersion $version): array => [
                'slug' => (string) $version->slug,
                'language' => (string) $version->language,
            ])->all()),
        );
    }

    /**
     * Save a draft from the editor's JSON, then show its preview.
     *
     * @param  string  $organisationSlug  bound by ResolveOrganisation
     */
    public function store(Request $request, string $organisationSlug, Project $project): RedirectResponse
    {
        $actor = $this->authorise($request, $project);

        // Back to the theme screen by its route, not by the request's own URL:
        // the target is then built from the route table, never from input.
        return $this->themeDraft(
            $request,
            ThemeScope::project($project),
            $actor,
            route('organisations.projects.theme', ['organisation' => $organisationSlug, 'project' => $project]),
        );
    }
}
