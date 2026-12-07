<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Automation;

use App\Audit\ActorType;
use App\Audit\Audit;
use App\Models\BuildSchedule;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Support\Changes;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * §8.5.4's native per-version cron, as a write path (§8.19.1).
 *
 * 🛑 **`next_run_at` is computed here, not by the runner.** The scheduler
 * selects rows whose `next_run_at` has passed, so a row created without one
 * would never be selected and a schedule an operator configured would simply
 * not exist — the silent-never-fires failure again, in the shape where there
 * is not even a rule to inspect. Computing it at the write also means a
 * malformed expression is refused with somebody present rather than discovered
 * by a cron tick at 03:00.
 *
 * 🛑 **The timezone is stored, not resolved to UTC.** §8.5.4 requires stated
 * DST semantics, and "every weekday at 09:00 in Europe/London" is not any
 * fixed UTC time — collapsing it at the write would silently move the build an
 * hour twice a year, which is exactly the behaviour the requirement names.
 */
final class BuildSchedules
{
    /**
     * Create a schedule.
     *
     * @param  ProjectVersion|null  $version  null schedules the project's default version
     * @param  string|null  $actorId  raw 16 bytes, or null for the system
     *
     * @throws AutomationRefused
     */
    public function create(
        Project $project,
        ?ProjectVersion $version,
        string $cronExpression,
        string $timezone = 'UTC',
        bool $enabled = true,
        ?string $actorId = null,
    ): BuildSchedule {
        $this->assertUsable($cronExpression, $timezone);

        if ($version instanceof ProjectVersion && $version->project_id !== $project->id) {
            throw AutomationRefused::of(AutomationRejection::VersionNotInProject, $version->slug);
        }

        return DB::transaction(function () use ($project, $version, $cronExpression, $timezone, $enabled, $actorId): BuildSchedule {
            $schedule = new BuildSchedule;

            $schedule->forceFill([
                'organisation_id' => $project->organisation_id,
                'project_id' => $project->id,
                'project_version_id' => $version?->id,
                'cron_expression' => $cronExpression,
                'timezone' => $timezone,
                'enabled' => $enabled,
                'next_run_at' => $this->nextRun($cronExpression, $timezone),
            ])->save();

            Audit::record(
                action: 'schedule.created',
                actorType: $actorId === null ? ActorType::System : ActorType::User,
                organisationId: $project->organisation_id,
                actorId: $actorId,
                subjectType: 'build_schedule',
                subjectId: $schedule->id,
                payload: [
                    'cron_expression' => $cronExpression,
                    'timezone' => $timezone,
                    'enabled' => $enabled,
                ],
            );

            return $schedule;
        });
    }

    /**
     * Change a schedule.
     *
     * 🛑 `next_run_at` is recomputed whenever the expression or the zone
     * moves, and left alone otherwise. Recomputing it on an unrelated edit
     * would skip an imminent run — an operator disabling and re-enabling a
     * schedule at 08:59 would lose the 09:00 build and have no way to tell.
     *
     * @param  array<string, mixed>  $changes
     * @param  string|null  $actorId  raw 16 bytes, or null for the system
     *
     * @throws AutomationRefused
     */
    public function update(BuildSchedule $schedule, array $changes, ?string $actorId = null): BuildSchedule
    {
        $expression = Changes::string($changes, 'cron_expression', $schedule->cron_expression);
        $timezone = Changes::string($changes, 'timezone', $schedule->timezone);

        $this->assertUsable($expression, $timezone);

        $rescheduled = $expression !== $schedule->cron_expression || $timezone !== $schedule->timezone;

        return DB::transaction(function () use ($schedule, $changes, $expression, $timezone, $rescheduled, $actorId): BuildSchedule {
            $attributes = [
                'cron_expression' => $expression,
                'timezone' => $timezone,
                'enabled' => Changes::bool($changes, 'enabled', $schedule->enabled),
            ];

            if ($rescheduled) {
                $attributes['next_run_at'] = $this->nextRun($expression, $timezone);
            }

            $schedule->forceFill($attributes)->save();

            Audit::record(
                action: 'schedule.updated',
                actorType: $actorId === null ? ActorType::System : ActorType::User,
                organisationId: $schedule->organisation_id,
                actorId: $actorId,
                subjectType: 'build_schedule',
                subjectId: $schedule->id,
                payload: [
                    'cron_expression' => $expression,
                    'timezone' => $timezone,
                    'enabled' => $schedule->enabled,
                    'rescheduled' => $rescheduled,
                ],
            );

            return $schedule;
        });
    }

    /**
     * Delete a schedule.
     *
     * @param  string|null  $actorId  raw 16 bytes, or null for the system
     */
    public function delete(BuildSchedule $schedule, ?string $actorId = null): void
    {
        DB::transaction(function () use ($schedule, $actorId): void {
            $schedule->delete();

            Audit::record(
                action: 'schedule.deleted',
                actorType: $actorId === null ? ActorType::System : ActorType::User,
                organisationId: $schedule->organisation_id,
                actorId: $actorId,
                subjectType: 'build_schedule',
                subjectId: $schedule->id,
                payload: ['cron_expression' => $schedule->cron_expression],
            );
        });
    }

    /** @throws AutomationRefused */
    private function assertUsable(string $expression, string $timezone): void
    {
        if (! in_array($timezone, \DateTimeZone::listIdentifiers(), true)) {
            throw AutomationRefused::of(AutomationRejection::TimezoneUnknown, $timezone);
        }

        if (! CronSchedule::isValid($expression, $timezone)) {
            throw AutomationRefused::of(AutomationRejection::CronExpressionUnusable, $expression);
        }
    }

    private function nextRun(string $expression, string $timezone): ?CarbonImmutable
    {
        /*
         * `CarbonImmutable::now()` rather than an injected clock, because
         * Laravel's `travelTo()` moves it and a clock interface here would
         * be a seam only the tests use — which is the seam that rots.
         */
        return (new CronSchedule($expression, $timezone))->nextAfter(CarbonImmutable::now());
    }
}
