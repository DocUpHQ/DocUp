<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Builds;

use App\Models\Build;
use App\Models\Project;

/**
 * A project's latest builds for the dashboard, with §8.5.23's queue position
 * and estimated wait (RM-110 A-11).
 *
 * > §8.5.23: "a queued build MUST show its queue position and an estimated
 * > start time, in the UI and the API".
 *
 * The API carries both, and this page shows them. The figures come
 * from {@see BuildProgress}, the object the API serialises, so the page and
 * the endpoint cannot give an operator two different positions for one build.
 */
final class RecentBuilds
{
    /** Enough to see a queue forming, few enough that the page stays a page. */
    public const int LIMIT = 10;

    /**
     * @return list<array{id: string, version: string, state: string, queued_at: string|null, started_at: string|null, finished_at: string|null, queue_position: int|null, running: int, estimated_wait_seconds: int|null, median_duration_seconds: int|null}>
     */
    public function forProject(Project $project): array
    {
        $builds = Build::query()
            ->join('project_versions', 'project_versions.id', '=', 'builds.project_version_id')
            ->where('project_versions.project_id', $project->id)
            ->orderByDesc('builds.created_at')
            ->limit(self::LIMIT)
            ->get(['builds.*', 'project_versions.slug as version_slug']);

        $rows = [];
        $all = array_values($builds->all());
        $progresses = $all === [] ? [] : BuildProgress::ofEach($all);

        foreach ($all as $i => $build) {
            $progress = $progresses[$i];
            // A joined column, so the model has no cast for it: typed here rather than trusted.
            $versionSlug = $build->getAttribute('version_slug');

            $rows[] = [
                'id' => bin2hex($build->id),
                'version' => is_string($versionSlug) ? $versionSlug : '',
                'state' => (string) $build->state,
                'queued_at' => $build->queued_at?->toJSON(),
                'started_at' => $build->started_at?->toJSON(),
                'finished_at' => $build->finished_at?->toJSON(),
                'queue_position' => $progress->position,
                'running' => $progress->running,
                'estimated_wait_seconds' => $progress->estimatedWaitSeconds,
                'median_duration_seconds' => $progress->medianDurationSeconds,
            ];
        }

        return $rows;
    }
}
