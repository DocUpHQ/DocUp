<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Dashboard;

use App\Auth\AccessLevel;
use App\Models\Build;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Models\User;
use App\Projects\ProjectListing;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * An organisation's front page in the dashboard: its figures and its latest
 * builds (RM-318, §17 P48).
 *
 * 🛑 Every query runs inside `tenant`'s organisation scope (§8.2.1), so the
 * figures cannot count another tenant's rows. The counts are of the same rows
 * the project list already shows to anyone who can open the organisation; the
 * builds list is filtered by `project.view`, because a build names a version
 * and its state, which is more than a count.
 */
final class OrganisationOverviewController
{
    /** Enough builds to see what is happening, few enough to stay a summary. */
    public const int RECENT = 8;

    /** The window the build figures cover, in days. */
    public const int WINDOW_DAYS = 7;

    /**
     * Render the overview.
     *
     * @throws NotFoundHttpException when the request reached here without an organisation or a person
     */
    public function __invoke(Request $request): Response
    {
        $organisation = $request->attributes->get('organisation');
        $user = $request->user();
        abort_unless($organisation instanceof Organisation && $user instanceof User, 404);

        $since = now()->subDays(self::WINDOW_DAYS);

        /*
         * 🛑 RM-615 (§8.2.9): somebody without organisation.view sees counts
         * of the projects they may see listed, not of the whole organisation.
         */
        $visible = ProjectListing::seesEveryProject($user, $organisation)
            ? null
            : ProjectListing::for($user, $organisation)->pluck('id')->all();

        $projects = Project::query()->when($visible !== null, static fn ($query) => $query->whereIn('id', $visible));
        $versions = ProjectVersion::query()->when($visible !== null, static fn ($query) => $query->whereIn('project_id', $visible));
        $builds = Build::query()
            ->where('created_at', '>=', $since)
            ->when($visible !== null, static fn ($query) => $query->whereIn('project_version_id', (clone $versions)->select('id')));

        $public = (clone $projects)->where('visibility', AccessLevel::Public->value)->count();

        return Inertia::render('Organisations/Overview', [
            'organisation' => ['slug' => (string) $organisation->slug, 'name' => (string) $organisation->name],
            'stats' => [
                'projects' => (clone $projects)->count(),
                'public_projects' => $public,
                'versions' => (clone $versions)->where('active', true)->count(),
                'builds' => (clone $builds)->count(),
                'published' => (clone $builds)->where('state', 'published')->count(),
                'failed' => (clone $builds)->where('state', 'failed')->count(),
            ],
            // RM-784 (B38-10): the plural form is chosen here; French has one for 0 and 1.
            'public_projects_note' => trans_choice('dashboard.overview.public_projects', $public, ['count' => $public]),
            'window_days' => self::WINDOW_DAYS,
            'recent_builds' => $this->recentBuilds($user),
            't' => __('dashboard.overview'),
        ]);
    }

    /**
     * The latest builds of projects this person may see.
     *
     * @return list<array{id: string, project: string, project_slug: string, version: string, state: string, at: string|null}>
     */
    private function recentBuilds(User $user): array
    {
        $rows = [];

        /*
         * 🛑 §12.1, decided before the limit rather than after it. The newest
         * 24 builds were read and then filtered, so somebody whose one
         * project is quiet in a busy organisation saw no builds at all while
         * the figures above counted them (RM-806, B20-11).
         */
        $viewable = array_map(static fn (Project $project): string => $project->id, ProjectListing::viewable($user, Project::query()->get()));

        if ($viewable === []) {
            return [];
        }

        $candidates = Build::query()
            ->with('projectVersion.project')
            ->whereIn('project_version_id', ProjectVersion::query()->whereIn('project_id', $viewable)->select('id'))
            ->orderByDesc('created_at')
            ->limit(self::RECENT)
            ->get();

        foreach ($candidates as $build) {
            $version = $build->projectVersion;
            $project = $version?->project;

            if (! $version instanceof ProjectVersion || ! $project instanceof Project) {
                continue;
            }

            $at = $build->finished_at ?? $build->created_at;

            $rows[] = [
                'id' => (string) $build->uuid,
                'project' => (string) $project->name,
                'project_slug' => (string) $project->slug,
                'version' => (string) $version->slug,
                'state' => (string) $build->state,
                'at' => $at?->toIso8601String(),
            ];

            if (count($rows) === self::RECENT) {
                break;
            }
        }

        return $rows;
    }
}
