<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Projects;

use App\Analytics\AnalyticsReports;
use App\Analytics\AnalyticsRetention;
use App\Analytics\AnalyticsTarget;
use App\Audit\ActorType;
use App\Audit\Audit;
use App\Auth\Capability;
use App\Http\Middleware\ResolveOrganisation;
use App\Models\Project;
use App\Models\User;
use App\Projects\ProjectNavigation;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * 🛑 §8.17.7's "surface both in the admin UI", and §8.17.1's two switches.
 *
 * ## 🛑 The capability is `project.update`, not `project.policy.simulate`
 *
 * The neighbouring {@see SearchSettingsController} uses
 * {@see Capability::ProjectPolicySimulate}, and copying it here would have been
 * the obvious thing. It is narrower on purpose.
 *
 * §6's role table gives "analytics" to the **project admin**, whose capability
 * is `project.update`. `project.policy.simulate` is additionally held by the
 * installation auditor and the installation security admin — and an auditor has
 * no business reading what readers searched for, even redacted and even
 * k-anonymous. An auditor who needs to verify that §8.17.5's threshold is
 * applied can read `AnalyticsReports` and `config/analytics.php`; they do not
 * need the rows.
 *
 * The same capability governs the read and the write, because the read is the
 * reason the write exists: an operator switching measurement on is accepting a
 * controller obligation under ePrivacy, and that is an administrative act
 * rather than an observation.
 *
 * ## 🛑 The page states the threshold and the suppressed count
 *
 * §8.17.5's threshold is invisible from a short list. An operator who does not
 * know that 94 queries were withheld will conclude their readers search for
 * nothing — and the next thing they look for is the setting that turns the
 * threshold off. So the number in force and the count suppressed are both
 * rendered, which is what makes the floor in {@see AnalyticsReports::MIN_K}
 * defensible rather than merely imposed.
 *
 * ## The window
 *
 * 🛑 Clamped to the retention in force. A date range reaching past retention
 * would render an authoritative-looking zero for days whose rows were purged
 * exactly as the privacy notice promised, and "traffic collapsed in August" is
 * a worse answer than "we do not keep August".
 */
final class AnalyticsController
{
    /** Windows the UI offers, in days. */
    private const array WINDOWS = [7, 28, 90];

    /**
     * @param  string  $organisationSlug  the `{organisation}` route parameter,
     *                                    already resolved and authorised by
     *                                    {@see ResolveOrganisation}. Declared
     *                                    because route parameters bind by
     *                                    POSITION.
     */
    public function show(
        Request $request,
        string $organisationSlug,
        Project $project,
        AnalyticsReports $reports,
        AnalyticsRetention $retention,
    ): Response {
        $this->authorise($request, $project);

        $days = $this->windowFrom($request, $retention);
        $to = CarbonImmutable::now('UTC')->startOfDay();
        $from = $to->subDays($days - 1);

        /*
         * Through the named constructor rather than reading the raw key again
         * here. {@see AnalyticsTarget::fromModel()} is where the BINARY(16)
         * narrowing lives, and a second site casting the same attribute is a
         * second site that can get it wrong.
         */
        $projectId = AnalyticsTarget::fromModel($project)->projectId;

        return Inertia::render('Projects/Analytics', [
            'nav' => ProjectNavigation::for($request->user(), $organisationSlug, $project, 'analytics'),
            'project' => [
                'uuid' => $project->uuid,
                'slug' => $project->slug,
                'name' => $project->name,
            ],

            /* §8.17.1's two switches, as the project has them. */
            'settings' => [
                'analytics_enabled' => $project->analytics_enabled,
                'broken_link_reports_enabled' => $project->broken_link_reports_enabled,

                /*
                 * 🛑 The installation switch is reported, and reported as not
                 * overridable. A project admin who turns their own switch on
                 * and sees no data needs to know the operator has not enabled
                 * measurement at all — otherwise the only available conclusion
                 * is that the feature is broken.
                 */
                'installation_enabled' => config('analytics.enabled') === true,
                'consent_mode' => config('analytics.consent.mode') === 'assumed' ? 'assumed' : 'required',
            ],

            'window' => [
                'days' => $days,
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
                'options' => $this->windowOptions($retention),
                'retention_days' => $retention->retentionDays(),
            ],

            /*
             * 🛑 §8.17.5's threshold, stated. See the class note: a withheld
             * list that does not say it is withheld reads as an empty one.
             */
            'k_anonymity' => $reports->threshold(),
            'suppressed_queries' => $reports->suppressedQueryCount($projectId, $from, $to),

            'traffic' => $reports->dailyTraffic($projectId, $from, $to),
            'pages' => $reports->topPages($projectId, $from, $to),

            /* §8.17.8's per-domain dimension. */
            'domains' => $reports->byDomain($projectId, $from, $to),

            'queries' => $reports->topQueries($projectId, $from, $to),
            // §8.24.14: what AI agents looked for, and missed, under the same threshold.
            'agent_queries' => $reports->topQueries($projectId, $from, $to, AnalyticsReports::AGENTS),
            'suppressed_agent_queries' => $reports->suppressedQueryCount($projectId, $from, $to, AnalyticsReports::AGENTS),
            'feedback' => $reports->feedback($projectId, $from, $to),
            'broken_links' => $reports->brokenLinks($projectId, $from, $to),
            // §9.5.2: the page's copy comes from the message file (RM-71).
            't' => __('dashboard.analytics'),
        ]);
    }

    /**
     * Turn §8.17's measurement on or off for this project.
     *
     * 🛑 Audited, both directions. §8.22 makes a configuration change an audit
     * event, and this one more than most: enabling it is the moment an operator
     * takes on a controller obligation, and disabling it is the moment they
     * stop — both are facts somebody may need to establish about a date in the
     * past, which is exactly what an audit log is for.
     */
    public function update(
        Request $request,
        string $organisationSlug,
        Project $project,
    ): RedirectResponse {
        $actor = $this->authorise($request, $project);

        $validated = $request->validate([
            'analytics_enabled' => ['required', 'boolean'],
            'broken_link_reports_enabled' => ['required', 'boolean'],
        ]);

        $before = [
            'analytics_enabled' => $project->analytics_enabled,
            'broken_link_reports_enabled' => $project->broken_link_reports_enabled,
        ];

        /*
         * 🛑 §8.22.4: the mutation and its audit row in ONE transaction, the
         * same way {@see \App\Http\Controllers\ProjectVisibilityController}
         * does it for the other project switch this family owns.
         *
         * It was two statements until review pointed at the gap. The audit is
         * written after the save, so an audit failure — the key unavailable,
         * the chain lock not acquired, the process stopped in between — left
         * collection switched on or off with no record that anybody had done
         * it. For a privacy switch that is the one fact somebody may later
         * have to establish, and "the setting changed and we cannot say who or
         * when" is the answer §8.22.4 exists to make impossible.
         *
         * Retrying is not a repair either: the second attempt reads a project
         * whose columns already hold the new values, so its `from` state would
         * record no change at all.
         */
        DB::transaction(function () use ($project, $validated, $actor, $before): void {
            $project->forceFill([
                'analytics_enabled' => (bool) $validated['analytics_enabled'],
                'broken_link_reports_enabled' => (bool) $validated['broken_link_reports_enabled'],
            ])->save();

            $this->audit($project, $actor, $validated, $before);
        });

        return back();
    }

    /**
     * The §8.22.4 audit row for a change to this project's analytics switches.
     *
     * Extracted so {@see self::update()}'s transaction closure stays readable;
     * it is called from inside that transaction and nowhere else.
     *
     * `$validated` is `array<string, mixed>` and not a declared shape, because
     * that is what `validate()` returns: the rules guarantee the two keys are
     * present and boolean-ish, not that PHPStan can see it. The `(bool)` casts
     * below are therefore real narrowing rather than decoration.
     *
     * @param  array<string, mixed>  $validated
     * @param  array{analytics_enabled: bool|null, broken_link_reports_enabled: bool|null}  $before
     */
    private function audit(Project $project, User $actor, array $validated, array $before): void
    {
        Audit::record(
            action: 'project.analytics.changed',
            actorType: ActorType::User,
            organisationId: $project->organisation_id,
            actorId: $actor->id,
            subjectType: 'project',
            subjectId: $project->id,
            payload: [
                'from' => $before,
                'to' => [
                    'analytics_enabled' => (bool) $validated['analytics_enabled'],
                    'broken_link_reports_enabled' => (bool) $validated['broken_link_reports_enabled'],
                ],
                /*
                 * The consent mode at the moment of the change, because
                 * "analytics was on" and "analytics was on in `assumed` mode"
                 * are different facts about the same date — and the second is
                 * the one somebody may later have to establish.
                 */
                'consent_mode' => (string) config('analytics.consent.mode'),
            ],
        );
    }

    /**
     * 🛑 404 and not 403, per §8.2.2 — the existence of another tenant's
     * project is not something this endpoint confirms.
     *
     * Returns the actor rather than nothing, so the audit entry in
     * {@see self::update()} does not have to re-derive a user this method has
     * already established. A second `$request->user()` would be a second
     * nullable read of a fact no longer in doubt, and the natural way to quiet
     * that is a `?->` which silently writes a null actor into an audit row.
     */
    private function authorise(Request $request, Project $project): User
    {
        $actor = $request->user();

        abort_unless(
            $actor instanceof User && $actor->can(Capability::ProjectUpdate->value, $project),
            404,
        );

        return $actor;
    }

    /** The requested window, clamped to the retention in force. */
    private function windowFrom(Request $request, AnalyticsRetention $retention): int
    {
        $requested = (int) $request->integer('days', self::WINDOWS[1]);
        $available = $this->windowOptions($retention);

        return in_array($requested, $available, true) ? $requested : (int) min($available);
    }

    /**
     * The windows that fit inside retention.
     *
     * 🛑 Always at least one option, even on an installation that has lowered
     * retention to a day: a page with an empty window selector is a page that
     * cannot be read at all, and §20.3's minimum for these classes is 1 day.
     *
     * @return non-empty-list<int>
     */
    private function windowOptions(AnalyticsRetention $retention): array
    {
        $days = $retention->retentionDays();

        $fits = array_values(array_filter(
            self::WINDOWS,
            static fn (int $window): bool => $window <= $days,
        ));

        return $fits === [] ? [$days] : $fits;
    }
}
