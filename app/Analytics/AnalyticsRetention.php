<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Analytics;

use App\Retention\Retention;
use App\Retention\RetentionClass;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * 🛑 §8.17.4's retention, and §20.3's 25-month ceiling.
 *
 * > §8.17.4: "Default retention MUST be 90 days, with **day-91 rows purged by a
 * > scheduled job**. 🛑 The analytics day boundary MUST be **UTC**, and the
 * > documentation MUST state that changing it later breaks historical
 * > comparability."
 *
 * ## 🛑 The ceiling is enforced here, not trusted from configuration
 *
 * §20.3's row gives `page_views` a maximum of 25 months, and §8.17.2 names
 * "collected-data retention ≤25 months" as a condition of the audience-
 * measurement profile the product documents. A configuration value above it is
 * **clamped**, not honoured — because the alternative is a product that
 * documents a profile it does not meet, which is worse than a product with no
 * profile at all.
 *
 * The clamp is reported rather than silent: {@see self::clamped()} is what
 * `docup:doctor` prints, so an operator who set 3650 learns that 760 is in
 * force instead of discovering it when an auditor asks.
 *
 * ## 🛑 Batched deletes, like §8.16.11's sweep, and for a different reason
 *
 * The search sweep batches because its table cannot be partitioned. These
 * tables could be partitioned by day, and are not — partitioning requires the
 * partition key in every unique index, and `ALTER TABLE … ADD PARTITION` needs
 * privileges §8.13.1 deliberately keeps out of the application container, which
 * would make routine retention depend on a separate maintenance principal.
 *
 * So: batched deletes, bounded per run, on an indexed `day` predicate. The
 * cost is one index range scan per table per night.
 *
 * ## 🛑 The salt is rotated in the same job, and it is not the same thing
 *
 * {@see DailySalt::rotate()} destroys yesterday's salt. It runs here because
 * both are retention and both are nightly, and it is listed separately in the
 * output because they protect different things: purging rollups removes data
 * past its retention, and destroying the salt removes the ability to re-link
 * the rollups that remain. §8.22.9 is explicit that the second is what makes
 * reader erasure impossible, "and that is the point".
 *
 * 🛑 The salt is rotated **first**. If the purge fails — a lock, a timeout —
 * the salt is still gone, and a day of rollups kept one night too long is a
 * retention overrun of hours. The other order risks keeping a salt alive
 * because an unrelated delete failed, which is a re-identification window.
 */
final readonly class AnalyticsRetention
{
    /** Rows per delete statement. */
    public const int BATCH = 1_000;

    /** Statements per table per run, so one night cannot run unbounded. */
    public const int MAX_BATCHES = 200;

    /**
     * §20.3's minimum for the `page_views` and `search_queries` classes.
     *
     * 🛑 Documentation, not the figure in force. Since Phase 35 the bounds
     * and the default live in `config/retention.php`, which §8.22.8 makes the
     * one configuration block, and `RetentionRegistryTest` asserts this
     * constant still equals what that block says. Kept rather than deleted
     * because a bound named at the call site reads better than a lookup —
     * and kept HONEST by the test, which is the part that matters: §8.22.8's
     * whole rationale is that two places holding one number is how a
     * compliance claim quietly becomes false.
     */
    public const int MIN_DAYS = 1;

    /**
     * The documented default, mirroring `config/analytics.php`.
     *
     * Duplicated deliberately. It is reached only when the configured value
     * cannot be read as a number at all, and in that case the behaviour an
     * operator can predict is the one they would have had without setting the
     * variable - not MIN_DAYS, which would quietly destroy their data.
     *
     * 🛑 Since Phase 35 the fallback itself lives in `config/retention.php`;
     * see MIN_DAYS for what this constant is now for.
     */
    public const int DEFAULT_DAYS = 90;

    /**
     * §20.3's maximum: 25 months, the CNIL audience-measurement ceiling.
     *
     * 760 days rather than a month arithmetic, because retention is compared
     * against a `DATE` column and a fixed number of days is a number an
     * operator can check. 25 months is 760 or 762 days depending on where the
     * window falls; the shorter reading is the one that cannot overrun.
     */
    public const int MAX_DAYS = 760;

    /** The tables purged by day, with the retention class each belongs to. */
    public const array TABLES = [
        'page_views',
        'search_queries',
        'page_feedback',
        'broken_links',
    ];

    /**
     * @param  DailySalt  $salts  the visitor hash's daily salt (§8.17.3)
     * @param  Retention  $retention  the retention figure in force for each class (§20.3)
     */
    public function __construct(
        private DailySalt $salts,
        /*
         * 🛑 §8.22.8's one configuration block. Before Phase 35 this class
         * read `config('analytics.retention_days')` and carried its own
         * bounds, which made it the second place a §20.3 number lived.
         */
        private Retention $retention,
    ) {}

    /**
     * Run the nightly retention.
     *
     * @return array{retention_days: int, search_query_retention_days: int, clamped: bool, salts_destroyed: int, purged: array<string, int>, incomplete: list<string>}
     */
    public function run(?CarbonImmutable $now = null): array
    {
        $today = ($now ?? CarbonImmutable::now('UTC'))->startOfDay();
        $days = $this->retentionDays();
        $queryDays = $this->retention->days(RetentionClass::SearchQueries);

        /*
         * 🛑 §8.17.4's "day-91 rows", and the arithmetic written out because
         * it was wrong once.
         *
         * With a 90-day retention the days kept are `today - 89` through
         * `today` — 90 distinct days, counting today — so the first day to
         * delete is `today - 90`, which is the 91st day counting back. A
         * strictly-less-than predicate must therefore compare against
         * `today - 89`, not `today - 90`.
         *
         * The earlier version used `today - 90` with the same strict
         * comparison, which kept the 91st day and gave every installation 91
         * days of retention while its own comment claimed 90. It is spelled
         * out here because that error is invisible from the outside: every
         * test asserting "rows older than the retention are gone" passed, and
         * `RetentionTest` now asserts BOTH sides of the boundary for exactly
         * this reason.
         */
        $boundary = $today->subDays($days - 1)->toDateString();

        /*
         * 🛑 §20.3 lists `search_queries` as its own class, with its own
         * bounds and its own variable. It defaults to the `page_views`
         * figure, so an installation that never set the new variable sweeps
         * exactly as it did before — but an operator who wants pageview
         * rollups for two years and query strings for a quarter is asking
         * for something reasonable, and before Phase 35 one number answered
         * both.
         */
        $queryBoundary = $today->subDays($queryDays - 1)->toDateString();

        $destroyed = $this->salts->rotate($today);

        $purged = [];
        $incomplete = [];

        foreach (self::TABLES as $table) {
            [$deleted, $exhausted] = $this->purge(
                $table,
                $table === 'search_queries' ? $queryBoundary : $boundary,
            );

            $purged[$table] = $deleted;

            if ($exhausted) {
                $incomplete[] = $table;
            }
        }

        return [
            'retention_days' => $days,
            'search_query_retention_days' => $queryDays,
            'clamped' => $this->clamped(),
            'salts_destroyed' => $destroyed,
            'purged' => $purged,
            'incomplete' => $incomplete,
        ];
    }

    /** The retention in force for the `page_views` class, clamped to §20.3's bounds. */
    public function retentionDays(): int
    {
        return $this->retention->days(RetentionClass::PageViews);
    }

    /**
     * Whether the configured retention differs from the one in force.
     *
     * 🛑 Reported by `doctor`, because a clamp an operator cannot see is a
     * clamp they will assume did not happen — and the number they believe is
     * in force is the number they will quote in a privacy notice.
     */
    public function clamped(): bool
    {
        /*
         * An unparseable value reports as clamped, which is the truthful
         * answer: the figure in force is not the figure the operator wrote.
         */
        return $this->retention->clamped(RetentionClass::PageViews);
    }

    /**
     * Delete rows older than the boundary, in batches.
     *
     * @return array{0: int, 1: bool} rows deleted, and whether the run hit its
     *                                batch ceiling with work left
     */
    private function purge(string $table, string $boundary): array
    {
        $deleted = 0;

        for ($batch = 0; $batch < self::MAX_BATCHES; $batch++) {
            $rows = DB::table($table)
                ->where('day', '<', $boundary)
                ->limit(self::BATCH)
                ->delete();

            $deleted += $rows;

            if ($rows < self::BATCH) {
                return [$deleted, false];
            }
        }

        /*
         * 🛑 Reported, not retried. A run that fills every batch has more than
         * 200,000 expired rows in one table, which means either the job has not
         * run for a long time or the retention was just lowered by a lot. Both
         * are things an operator should be told about; neither is something to
         * fix by looping until the night is over on a table readers are writing
         * to.
         */
        return [$deleted, true];
    }
}
