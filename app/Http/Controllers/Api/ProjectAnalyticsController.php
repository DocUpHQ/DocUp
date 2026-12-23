<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Analytics\AnalyticsReports;
use App\Analytics\AnalyticsRetention;
use App\Analytics\AnalyticsSwitches;
use App\Analytics\AnalyticsTarget;
use App\Api\Presenter;
use App\Http\Controllers\Api\Concerns\ResolvesApiSubjects;
use App\Http\Controllers\Api\Concerns\ResolvesTokenActor;
use App\Models\Project;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * §8.19.1's "analytics": a project's §8.17 reports over the API
 * (RM-26 O-05).
 *
 * 🛑 **Read-only, and `project.update`.** The same report the dashboard's
 * analytics page shows, under the same capability and for the same reason
 * (§6 gives analytics to the project admin; an auditor has no business reading
 * what readers searched for). There is no write: the two measurement
 * switches stay on the dashboard, because enabling measurement is the act by
 * which an operator takes on §8.17.1's controller obligation, and that act has
 * an audit row and a person behind it.
 *
 * 🛑 The k-anonymity threshold is applied inside {@see AnalyticsReports}, so
 * this controller cannot answer a query row the dashboard would withhold.
 */
final class ProjectAnalyticsController
{
    use ResolvesApiSubjects;
    use ResolvesTokenActor;

    /** The window when none is asked for: four weeks, as the dashboard's default. */
    private const int DEFAULT_DAYS = 28;

    /**
     * @param  AnalyticsReports  $reports  the reports, with their k-anonymity threshold (§8.17.5)
     * @param  AnalyticsRetention  $retention  how far back the reports may reach (§8.17.4)
     */
    public function __construct(
        private readonly AnalyticsReports $reports,
        private readonly AnalyticsRetention $retention,
    ) {}

    /**
     * 🛑 §8.19.1's parity (RM-634): turn the project's analytics and broken-link
     * reports on or off, as the dashboard does, and answer with the report.
     * The switches were the dashboard's alone, so no script could set them.
     *
     * @throws ValidationException when either switch is missing or not a boolean
     */
    public function update(Request $request, string $project): JsonResponse
    {
        $resolved = $this->locate(Project::class, $project);

        $validated = $request->validate([
            'analytics_enabled' => ['required', 'boolean'],
            'broken_link_reports_enabled' => ['required', 'boolean'],
        ]);

        AnalyticsSwitches::set($resolved, (bool) $validated['analytics_enabled'], (bool) $validated['broken_link_reports_enabled'], $this->actor($request));

        return $this->show($request, $project);
    }

    /** A project's analytics reports over a window, four weeks when none is asked for (§8.17). */
    public function show(Request $request, string $project): JsonResponse
    {
        $resolved = $this->locate(Project::class, $project);
        $retained = max(1, $this->retention->retentionDays());

        $validated = $request->validate([
            'days' => ['sometimes', 'integer', 'min:1', 'max:'.$retained],
        ]);

        $days = isset($validated['days']) ? (int) $validated['days'] : min(self::DEFAULT_DAYS, $retained);
        $to = CarbonImmutable::now('UTC')->startOfDay();
        $from = $to->subDays($days - 1);
        $projectId = AnalyticsTarget::fromModel($resolved)->projectId;

        return new JsonResponse(['data' => Presenter::analyticsReport([
            'project_id' => $resolved->uuid,
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'days' => $days,
            'analytics_enabled' => (bool) $resolved->analytics_enabled,
            'broken_link_reports_enabled' => (bool) $resolved->broken_link_reports_enabled,
            'installation_enabled' => config('analytics.enabled') === true,
            'k_anonymity' => $this->reports->threshold(),
            'suppressed_queries' => $this->reports->suppressedQueryCount($projectId, $from, $to),
            'traffic' => $this->reports->dailyTraffic($projectId, $from, $to),
            'pages' => $this->reports->topPages($projectId, $from, $to),
            'domains' => $this->reports->byDomain($projectId, $from, $to),
            'queries' => $this->reports->topQueries($projectId, $from, $to),
            'agent_queries' => $this->reports->topQueries($projectId, $from, $to, AnalyticsReports::AGENTS),
            'suppressed_agent_queries' => $this->reports->suppressedQueryCount($projectId, $from, $to, AnalyticsReports::AGENTS),
            'feedback' => $this->reports->feedback($projectId, $from, $to),
            'broken_links' => $this->reports->brokenLinks($projectId, $from, $to),
        ])]);
    }
}
