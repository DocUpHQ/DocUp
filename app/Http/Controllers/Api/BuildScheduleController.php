<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Api\Presenter;
use App\Automation\BuildSchedules;
use App\Http\Controllers\Api\Concerns\ResolvesApiSubjects;
use App\Http\Controllers\Api\Concerns\ResolvesTokenActor;
use App\Models\BuildSchedule;
use App\Models\Project;
use App\Models\ProjectVersion;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * §8.5.4's build schedules (§8.19.1).
 *
 * 🛑 The response publishes `next_run_at`, which is the only way a caller can
 * tell a schedule apart from a schedule that will never fire. §8.5.4's DST
 * semantics are stated rather than derived, so "every day at 09:00
 * Europe/London" has an answer the API has to be able to show — an operator
 * who cannot see the next occurrence has to wait until tomorrow to find out
 * whether they typed the cron expression they meant.
 */
final class BuildScheduleController
{
    use ResolvesApiSubjects;
    use ResolvesTokenActor;

    /** @param  BuildSchedules  $schedules  the write path for build schedules (§8.5.4) */
    public function __construct(private readonly BuildSchedules $schedules) {}

    /** A project's build schedules, each with its next run (§8.5.4). */
    public function index(Request $request, string $project): JsonResponse
    {
        $resolved = $this->locate(Project::class, $project);

        /** @var list<BuildSchedule> $schedules */
        $schedules = array_values(
            BuildSchedule::query()
                ->where('project_id', $resolved->id)
                ->orderBy('created_at')
                ->get()
                ->all(),
        );

        return new JsonResponse([
            'data' => array_map(static fn (BuildSchedule $s): array => Presenter::buildSchedule($s), $schedules),
        ]);
    }

    /** Add a build schedule to a project (§8.5.4). */
    public function store(Request $request, string $project): JsonResponse
    {
        $validated = $request->validate([
            'cron_expression' => ['required', 'string', 'max:255'],
            'timezone' => ['sometimes', 'string', 'max:64'],
            /*
             * The version is named by slug or identifier and resolved as a
             * pair with the project, so a slug that exists in another project
             * is a 404 rather than somebody else's version on this project's
             * schedule.
             */
            'version' => ['sometimes', 'nullable', 'string', 'max:255'],
            'enabled' => ['sometimes', 'boolean'],
        ]);

        $resolved = $this->locate(Project::class, $project);

        $version = null;

        if (isset($validated['version'])) {
            $version = $this->locateVersion($project, (string) $validated['version']);
        }

        $schedule = $this->schedules->create(
            project: $resolved,
            version: $version instanceof ProjectVersion ? $version : null,
            cronExpression: (string) $validated['cron_expression'],
            timezone: (string) ($validated['timezone'] ?? 'UTC'),
            enabled: (bool) ($validated['enabled'] ?? true),
            actorId: $this->actor($request),
        );

        return new JsonResponse(['data' => Presenter::buildSchedule($schedule)], 201);
    }

    /** One of a project's build schedules (§8.5.4). */
    public function show(Request $request, string $project, string $schedule): JsonResponse
    {
        $resolved = $this->locate(Project::class, $project);

        return new JsonResponse([
            'data' => Presenter::buildSchedule(
                $this->locateWithin(BuildSchedule::class, $schedule, 'project_id', $resolved->id),
            ),
        ]);
    }

    /** Change one of a project's build schedules (§8.5.4). */
    public function update(Request $request, string $project, string $schedule): JsonResponse
    {
        $validated = $request->validate([
            'cron_expression' => ['sometimes', 'string', 'max:255'],
            'timezone' => ['sometimes', 'string', 'max:64'],
            'enabled' => ['sometimes', 'boolean'],
        ]);

        $resolved = $this->locate(Project::class, $project);

        $updated = $this->schedules->update(
            $this->locateWithin(BuildSchedule::class, $schedule, 'project_id', $resolved->id),
            $validated,
            $this->actor($request),
        );

        return new JsonResponse(['data' => Presenter::buildSchedule($updated)]);
    }

    /** Delete one of a project's build schedules (§8.5.4). */
    public function destroy(Request $request, string $project, string $schedule): JsonResponse
    {
        $resolved = $this->locate(Project::class, $project);

        $this->schedules->delete(
            $this->locateWithin(BuildSchedule::class, $schedule, 'project_id', $resolved->id),
            $this->actor($request),
        );

        return new JsonResponse(null, 204);
    }
}
