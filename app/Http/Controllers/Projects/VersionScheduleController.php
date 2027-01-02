<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Projects;

use App\Auth\Capability;
use App\Automation\AutomationRefused;
use App\Automation\AutomationRejection;
use App\Automation\BuildSchedules;
use App\Http\Controllers\Projects\Concerns\ResolvesProjectSubjects;
use App\Models\BuildSchedule;
use App\Models\Project;
use App\Support\Uuid;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * §8.5.3's build schedules, from the Versions page (RM-418).
 *
 * `docup:schedules:run` fires due schedules and the API makes them, but
 * nothing on a page could, so a nightly rebuild needed a
 * token and a script. Each write is the API's route of the same name through
 * the same {@see BuildSchedules}, with the capability that route asks
 * (`project.update`), so the cron and time zone rules, the next run and the
 * `schedule.created` and `schedule.deleted` audit events cannot differ
 * between a click and a script.
 */
final class VersionScheduleController
{
    use ResolvesProjectSubjects;

    /** @param  BuildSchedules  $schedules  the API's own writer, audits and all */
    public function __construct(private readonly BuildSchedules $schedules) {}

    /**
     * Add a schedule to one version, or to whichever is the default.
     *
     * @param  string  $organisationSlug  bound by ResolveOrganisation; declared because route parameters bind by position
     *
     * @throws NotFoundHttpException when the person may not change the project, or the version is not this project's
     * @throws ValidationException when the expression or the time zone cannot be used
     */
    public function store(Request $request, string $organisationSlug, Project $project): RedirectResponse
    {
        $actor = $this->authorised($request, $project, Capability::ProjectUpdate);

        // The API's rules for the same fields (Api\BuildScheduleController::store).
        $validated = $request->validate([
            'version' => ['nullable', 'string', 'max:255'],
            'cron_expression' => ['required', 'string', 'max:120'],
            'timezone' => ['required', 'string', 'max:64'],
        ]);

        $version = isset($validated['version']) && $validated['version'] !== ''
            ? $this->versionOf($project, (string) $validated['version'])
            : null;

        try {
            $this->schedules->create(
                project: $project,
                version: $version,
                cronExpression: trim((string) $validated['cron_expression']),
                timezone: trim((string) $validated['timezone']),
                actorId: $actor->id,
            );
        } catch (AutomationRefused $refused) {
            throw ValidationException::withMessages(match ($refused->identifier()) {
                AutomationRejection::TimezoneUnknown->value => ['timezone' => (string) __('dashboard.versions.schedule_timezone_refused')],
                default => ['cron_expression' => (string) __('dashboard.versions.schedule_cron_refused')],
            });
        }

        return back()->with('status', (string) __('dashboard.versions.schedule_added'));
    }

    /**
     * Remove one of the project's schedules.
     *
     * @param  string  $organisationSlug  bound by ResolveOrganisation
     *
     * @throws NotFoundHttpException when the person may not change the project, or the schedule is not this project's
     */
    public function destroy(Request $request, string $organisationSlug, Project $project, string $schedule): RedirectResponse
    {
        $actor = $this->authorised($request, $project, Capability::ProjectUpdate);

        $id = Uuid::tryToBytes($schedule);
        // Resolved as a pair with the project, so another project's schedule is a 404 here.
        $found = $id === null ? null : BuildSchedule::query()->where('project_id', $project->id)->whereKey($id)->first();

        abort_unless($found instanceof BuildSchedule, 404);

        $this->schedules->delete($found, $actor->id);

        return back()->with('status', (string) __('dashboard.versions.schedule_removed'));
    }
}
