<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Analytics;

use App\Audit\ActorType;
use App\Audit\Audit;
use App\Models\Project;
use Illuminate\Support\Facades\DB;

/**
 * A project's two analytics switches, set with their audit row (§8.17.1,
 * §8.22.4).
 *
 * One writer for the dashboard and the API (RM-634): the switches were the
 * dashboard's alone, so a script could not turn collection on or off.
 */
final class AnalyticsSwitches
{
    /**
     * 🛑 The change and its audit row in ONE transaction. The audit once came
     * after the save, so a failure in between left collection switched with no
     * record of who did it; for a privacy switch that is the one fact somebody
     * may later have to establish (§8.22.4). Retrying is no repair: a second
     * attempt reads the new values as its `from` and records no change.
     *
     * @param  string|null  $actorId  raw 16 bytes, the person or the token's owner; null for the system
     */
    public static function set(Project $project, bool $analytics, bool $brokenLinks, ?string $actorId): void
    {
        $before = [
            'analytics_enabled' => $project->analytics_enabled,
            'broken_link_reports_enabled' => $project->broken_link_reports_enabled,
        ];

        $mode = config('analytics.consent.mode');
        $consentMode = is_string($mode) ? $mode : '';

        DB::transaction(static function () use ($project, $analytics, $brokenLinks, $actorId, $before, $consentMode): void {
            $project->forceFill([
                'analytics_enabled' => $analytics,
                'broken_link_reports_enabled' => $brokenLinks,
            ])->save();

            Audit::record(
                action: 'project.analytics.changed',
                actorType: $actorId === null ? ActorType::System : ActorType::User,
                organisationId: $project->organisation_id,
                actorId: $actorId,
                subjectType: 'project',
                subjectId: $project->id,
                payload: [
                    'from' => $before,
                    'to' => ['analytics_enabled' => $analytics, 'broken_link_reports_enabled' => $brokenLinks],
                    // The consent mode at the moment of the change: "on" and
                    // "on in `assumed` mode" are different facts about one date.
                    'consent_mode' => $consentMode,
                ],
            );
        });
    }
}
