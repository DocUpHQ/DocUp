<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Analytics;

use App\Mcp\McpPrincipal;
use App\Support\Uuid;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * 🛑 The single write path for everything §8.17 records.
 *
 * Four tables, one class, and the reason is the one §4.3/7 gives for having one
 * `EffectiveAccess`: the rules that make these rows lawful — the gate, the
 * visitor hash, the day boundary, the redaction — must be applied to every
 * write, and the way to guarantee that is for there to be only one place a
 * write happens. A second recorder written later by somebody adding a feature
 * is how the fifth table ends up with a raw query column in it.
 *
 * ## 🛑 Why these are raw `INSERT … ON DUPLICATE KEY UPDATE` statements
 *
 * Laravel's `upsert()` **sets** the listed columns to the new values. What
 * §8.17.3's rollup needs is `views = views + 1`, which is an increment of the
 * stored value — a different statement, not a different argument. Writing it
 * with `upsert()` would silently replace the count with 1 on every repeat view,
 * and every figure in the admin UI would be "distinct visitor-pages" wearing
 * the label "views".
 *
 * The row-alias form (`AS new`) rather than the deprecated `VALUES()` function:
 * MySQL 8.0.20 deprecated the latter and §11.1 targets 8.4 LTS.
 *
 * ## 🛑 Why nothing here is wrapped in a transaction
 *
 * Each statement is one atomic upsert against one row, and a page view that
 * fails to record must not fail the request that triggered it. A transaction
 * spanning two of these would introduce a lock an unauthenticated caller could
 * hold, on a table every reader writes to — which is a denial of service
 * wearing the costume of correctness.
 */
final readonly class AnalyticsRecorder
{
    /**
     * @param  AnalyticsGate  $gate  whether analytics may record at all (§8.17.1)
     * @param  VisitorHash  $visitors  the daily visitor hash (§8.17.3)
     */
    public function __construct(
        private AnalyticsGate $gate,
        private VisitorHash $visitors,
    ) {}

    /**
     * §8.17.3's page-view rollup, and §8.17.8's per-domain dimension.
     *
     * @param  string  $domainId  the resolved domain's raw UUID bytes
     * @param  string  $path  the canonicalised document path
     */
    public function pageView(Request $request, AnalyticsTarget $target, string $domainId, string $path): AnalyticsRefusal
    {
        /*
         * 🛑 The evidence is written here, per method, and is never derived
         * from the request. A beacon only exists because the chrome runtime
         * decided consent allowed it ({@see ConsentEvidence::Arrival}), and a
         * caller who could nominate that evidence for an arbitrary request
         * could nominate it for a request nobody consented to.
         */
        $decision = $this->gate->decide($request, $target, ConsentEvidence::Arrival);

        if (! $decision->recorded()) {
            return $decision;
        }

        $day = $this->day();
        $visitor = $this->visitors->for($request, $target->projectId, $day);

        if ($visitor === null) {
            return AnalyticsRefusal::NoVisitor;
        }

        $this->increment(
            'page_views',
            [
                'project_id' => $target->projectId,
                'domain_id' => $domainId,
                'day' => $day->toDateString(),
                'path' => self::fit($path, AnalyticsContract::PATH_BYTES),
                'visitor_hash' => $visitor,
            ],
            'views',
            day: $day,
        );

        return AnalyticsRefusal::Permitted;
    }

    /**
     * §8.17.5's search-query rollup, redacted before it reaches a column.
     *
     * 🛑 `$query` is what the reader typed and is redacted **here**, not by the
     * caller. The search controller holds the raw string because it has to run
     * the search with it; this is the boundary it may not cross, and putting
     * the redaction on this side of the boundary means a second call site
     * cannot forget it.
     */
    public function searchQuery(Request $request, AnalyticsTarget $target, string $query, int $resultsFound): AnalyticsRefusal
    {
        /*
         * 🛑 {@see ConsentEvidence::Parameter}, because a search request is one
         * the reader made to get an answer and would have made whether or not
         * they agreed to be counted. Its arrival therefore says nothing about
         * consent, and in `required` mode the assertion has to be on it
         * explicitly — which is what §8.17.1's amended scope requires, since
         * the row this writes carries the same `visitor_hash` a page view does.
         *
         * The search still answers. Measurement is refused here, after the
         * results exist and in a method whose return value the controller
         * discards, so a reader who has not consented is counted by nothing and
         * loses nothing.
         */
        $decision = $this->gate->decide($request, $target, ConsentEvidence::Parameter);

        if (! $decision->recorded()) {
            return $decision;
        }

        $redacted = QueryRedactor::redact($query);

        if ($redacted === '') {
            return AnalyticsRefusal::NothingToRecord;
        }

        $day = $this->day();
        $visitor = $this->visitors->for($request, $target->projectId, $day);

        if ($visitor === null) {
            return AnalyticsRefusal::NoVisitor;
        }

        $this->increment(
            'search_queries',
            [
                'project_id' => $target->projectId,
                'day' => $day->toDateString(),
                'query' => $redacted,
                'visitor_hash' => $visitor,
            ],
            'searches',
            ['results_found' => max(0, $resultsFound)],
            /*
             * 🛑 Counted as it happens, because it cannot be recovered
             * later. `results_found` holds only the latest outcome, so a
             * report that derived "found nothing" from it would be reading one
             * search's result and applying it to every search in the row - see
             * the column's comment in the migration for the two ways that goes
             * wrong.
             */
            ['zero_result_searches' => $resultsFound <= 0 ? 1 : 0],
            day: $day,
        );

        return AnalyticsRefusal::Permitted;
    }

    /**
     * §8.24.14's agent searches: what an agent looked for in one project.
     *
     * The same table, redaction and day as a reader's search, under its own
     * `source`, so neither changes the other's figures. 🛑 `$principal` is
     * hashed with the day's salt and never stored: k-anonymity counts distinct
     * principals (§8.24.14).
     *
     * @param  string  $principal  who the agent acts as, from {@see McpPrincipal::key()}
     */
    public function agentSearch(Request $request, AnalyticsTarget $target, string $principal, string $query, int $resultsFound): AnalyticsRefusal
    {
        $decision = $this->gate->decideAgent($request, $target);

        if (! $decision->recorded()) {
            return $decision;
        }

        $redacted = QueryRedactor::redact($query);

        if ($redacted === '') {
            return AnalyticsRefusal::NothingToRecord;
        }

        $day = $this->day();
        $visitor = $this->visitors->forAgent($principal, $target->projectId, $day);

        if ($visitor === null) {
            return AnalyticsRefusal::NoVisitor;
        }

        $this->increment(
            'search_queries',
            [
                'project_id' => $target->projectId,
                'day' => $day->toDateString(),
                'query' => $redacted,
                'visitor_hash' => $visitor,
                'source' => 'agent',
            ],
            'searches',
            ['results_found' => max(0, $resultsFound)],
            ['zero_result_searches' => $resultsFound <= 0 ? 1 : 0],
            day: $day,
        );

        return AnalyticsRefusal::Permitted;
    }

    /**
     * §8.17.7's "was this page helpful".
     *
     * 🛑 The only one of the four that **replaces** rather than increments: a
     * reader who clicks "no" and then "yes" has changed their answer, not cast
     * a second vote. The unique index is (day, project, path, visitor), so the
     * ratio an operator reads is one answer per reader per page per day, which
     * is the only reading of it that means anything.
     */
    public function feedback(Request $request, AnalyticsTarget $target, string $path, bool $helpful): AnalyticsRefusal
    {
        /* Beacon-borne, so the request's existence is the assertion — as above. */
        $decision = $this->gate->decide($request, $target, ConsentEvidence::Arrival);

        if (! $decision->recorded()) {
            return $decision;
        }

        $day = $this->day();
        $visitor = $this->visitors->for($request, $target->projectId, $day);

        if ($visitor === null) {
            return AnalyticsRefusal::NoVisitor;
        }

        $now = self::stamp($day);

        DB::table('page_feedback')->upsert(
            [[
                'id' => Uuid::v7(),
                'project_id' => $target->projectId,
                'day' => $day->toDateString(),
                'path' => self::fit($path, AnalyticsContract::PATH_BYTES),
                'visitor_hash' => $visitor,
                'helpful' => $helpful,
                'created_at' => $now,
                'updated_at' => $now,
            ]],
            ['day', 'project_id', 'path_hash', 'visitor_hash'],
            /*
             * 🛑 `created_at` is deliberately not in the update list. A reader
             * changing their answer has not created a new piece of feedback,
             * and overwriting the original timestamp would lose the only record
             * of when the page was first judged.
             */
            ['helpful', 'updated_at'],
        );

        return AnalyticsRefusal::Permitted;
    }

    /**
     * §8.17.7's 404/`Referer` broken-link report.
     *
     * 🛑 No visitor hash, by design — see the `broken_links` table comment. The
     * gate call is {@see AnalyticsGate::decideBrokenLink()}, which checks a
     * different switch and ignores the objection headers because there is
     * nothing here to object to.
     */
    public function brokenLink(Request $request, AnalyticsTarget $target, string $path, ?string $referer): AnalyticsRefusal
    {
        $decision = $this->gate->decideBrokenLink($request, $target);

        if (! $decision->recorded()) {
            return $decision;
        }

        $day = $this->day();

        $this->increment(
            'broken_links',
            [
                'project_id' => $target->projectId,
                'day' => $day->toDateString(),
                'path' => self::fit($path, AnalyticsContract::PATH_BYTES),
                'referer' => RefererTrimmer::trim($referer),
            ],
            'hits',
            day: $day,
        );

        return AnalyticsRefusal::Permitted;
    }

    /**
     * 🛑 §8.17.4: "The analytics day boundary MUST be **UTC**".
     *
     * Read here rather than taken from `now()`, which follows `app.timezone`.
     * An installation configured for `Europe/London` would otherwise put a
     * March-to-October view an hour either side of the boundary into the wrong
     * day — and the documentation's promise that the boundary is UTC would be
     * true of the column's name and false of its contents.
     *
     * 🛑 Returns the instant, and each caller reads the clock ONCE and uses
     * that one value for both the salt and the row. The first version called
     * this twice per write - once inside {@see VisitorHash::for()} for the
     * salt, once for the `day` column - so a request that crossed UTC midnight
     * between the two reads was hashed with yesterday's salt and filed under
     * today. That reader's next request would hash differently and count as a
     * second visitor, inflating the one figure §8.17.6's threshold is applied
     * to: the distinct-visitor count that decides whether a query is published.
     */
    private function day(): CarbonImmutable
    {
        return CarbonImmutable::now('UTC');
    }

    /**
     * One rollup upsert: insert the row, or increment `$counter` on the
     * existing one.
     *
     * @param  array<string, string|bool|int|null>  $key  the unique tuple, plus the stored payload
     * @param  string  $counter  the column incremented by one on conflict
     * @param  array<string, int>  $latest  columns replaced with the newest value
     * @param  array<string, int>  $stepped  further counters, each incremented
     *                                       by its own amount - 0 is a legal
     *                                       step and means "this occurrence
     *                                       does not count"
     */
    private function increment(
        string $table,
        array $key,
        string $counter,
        array $latest = [],
        array $stepped = [],
        ?CarbonImmutable $day = null,
    ): void {
        $now = self::stamp($day);

        $columns = [
            'id',
            ...array_keys($key),
            $counter,
            ...array_keys($latest),
            ...array_keys($stepped),
            'created_at',
            'updated_at',
        ];

        $values = [
            Uuid::v7(),
            ...array_values($key),
            1,
            ...array_values($latest),
            ...array_values($stepped),
            $now,
            $now,
        ];

        $placeholders = implode(', ', array_fill(0, count($columns), '?'));
        $quoted = implode(', ', array_map(static fn (string $c): string => '`'.$c.'`', $columns));

        /*
         * 🛑 The counter's own column is qualified with the TABLE, not left
         * bare. MySQL 8.4 rejects a bare `views` in this clause as ambiguous
         * once a row alias is declared — "Column 'views' in field list is
         * ambiguous", SQLSTATE 23000 — because the alias supplies a column of
         * the same name. So the existing row is `table`.`column` and the
         * incoming row is `new`.`column`, and the asymmetry is the whole point
         * of the form: one side is what is stored and the other is what just
         * arrived.
         *
         * Cost an hour of a slow test suite, because the failure surfaced as a
         * 500 the exception renderer took half a minute to draw rather than as
         * a SQL error anybody could read.
         */
        $updates = [
            '`'.$counter.'` = `'.$table.'`.`'.$counter.'` + 1',
            '`updated_at` = `new`.`updated_at`',
        ];

        foreach (array_keys($latest) as $column) {
            $updates[] = '`'.$column.'` = `new`.`'.$column.'`';
        }

        /*
         * 🛑 `new`.`column` on the right, not the literal step. The value
         * is already bound as a parameter for the INSERT half, and reusing it
         * from the row alias keeps this statement free of interpolated
         * integers - the same reason the counter above is `table`.`column`
         * rather than a bare name.
         */
        foreach (array_keys($stepped) as $column) {
            $updates[] = '`'.$column.'` = `'.$table.'`.`'.$column.'` + `new`.`'.$column.'`';
        }

        DB::statement(
            'INSERT INTO `'.$table.'` ('.$quoted.') VALUES ('.$placeholders.') AS `new` '.
            'ON DUPLICATE KEY UPDATE '.implode(', ', $updates),
            $values,
        );
    }

    /**
     * 🛑 A rollup row's timestamps carry the DAY, not the moment.
     *
     * §8.17.3's shape is "daily rollups only", and the `page_views` column
     * comment in the migration says the counter exists "so there is no
     * per-request trail to reconstruct an order of visits from". `timestamps()`
     * quietly undid that: the row is keyed by (day, project, path, visitor), so
     * `created_at` held the moment that visitor FIRST opened that page and
     * `updated_at` the moment they last did. Comparing those two columns across
     * a visitor's rows for one day orders their visits to the minute - which is
     * the per-request trail, assembled from the metadata instead of from rows.
     *
     * Truncating to midnight UTC removes the ordering and costs nothing the
     * design uses: the `day` column already carries time at the only resolution
     * §8.17.4 promises, and no report reads these two columns. They are kept
     * rather than dropped because the upsert's row alias writes `updated_at`
     * and because §8.22.7 classifies them.
     *
     * Null means no day was supplied, which no caller does today; `now()` then
     * keeps the previous behaviour rather than silently inventing a date.
     */
    private static function stamp(?CarbonImmutable $day): Carbon|CarbonImmutable
    {
        return $day instanceof CarbonImmutable ? $day->startOfDay() : now();
    }

    /**
     * Truncate to a column's width, on character boundaries.
     *
     * 🛑 `mb_strcut` rather than `substr`: cutting a UTF-8 path mid-sequence
     * produces bytes MySQL rejects under `utf8mb4` with "Incorrect string
     * value", so a reader opening a page whose path is long and non-ASCII would
     * make the beacon 500 rather than record nothing. The paths this sees are
     * already canonicalised and well under the limit; this is the guard for the
     * case that is not.
     */
    private static function fit(string $value, int $bytes): string
    {
        return mb_strcut($value, 0, $bytes);
    }
}
