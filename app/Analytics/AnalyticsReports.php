<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Analytics;

use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * 🛑 The read side, and §8.17.5's k-anonymity threshold.
 *
 * > §8.17.5: "The system MUST report page traffic and search queries, with
 * > k-anonymity thresholds on displayed queries (**a query seen by fewer than k
 * > visitors is never shown**) and query redaction before storage."
 *
 * ## 🛑 The threshold is over distinct visitors, not over searches
 *
 * `COUNT(DISTINCT visitor_hash) >= k`, never `SUM(searches) >= k`. The
 * difference is the whole protection and it is not subtle: one person searching
 * their own name forty times is **one visitor**, and a threshold counting
 * searches would publish it on the fortieth. The column that makes this
 * countable is the visitor hash in the rollup key, which is why §8.17.3 puts it
 * there.
 *
 * ## 🛑 The threshold is a floor, not a preference
 *
 * {@see self::threshold()} clamps to {@see self::MIN_K}. An operator who sets
 * `DOCUP_ANALYTICS_K_ANONYMITY=1` gets 5, because a threshold of 1 is not a
 * threshold — it is the feature turned off while the configuration still says
 * it is on. §9.4's rule that a committed gate may not be lowered applies to
 * this number for the same reason it applies to a coverage percentage, and
 * `docup:doctor` reports the clamp so an operator is not left believing a value
 * that is not in force.
 *
 * There is no cap in the other direction: an operator who wants 50 may have 50.
 *
 * ## 🛑 Every method here is filtered in SQL
 *
 * Not fetched and filtered in PHP. A `HAVING` clause that is part of the query
 * cannot be forgotten by a caller, cannot be skipped by a caller in a hurry,
 * and — the reason that actually matters — means the suppressed rows are never
 * materialised into a PHP array that an exporter, a debug dump or a log line
 * could later print. §8.17.5's "never shown" is a property of what leaves this
 * class, so nothing below it leaves the database.
 *
 * ## Tenancy
 *
 * Every method takes a project id and filters on it. These tables carry no
 * `organisation_id` (see the migration's note), so there is no global scope to
 * rely on and the caller's project is the whole of the authorisation — which is
 * checked by the dashboard controller through §12's capability model before it
 * gets here, exactly as it is for every other per-project read.
 */
final class AnalyticsReports
{
    /**
     * 🛑 §8.17.5's floor. Not configurable downward.
     *
     * 5 is the conventional minimum for a published audience statistic, and the
     * number matters less than the fact that there is one: the failure mode
     * being prevented is an operator who, wanting to see why a page gets no
     * traffic, sets the threshold to 1 and finds a colleague's search for their
     * own medical condition.
     */
    public const int MIN_K = 5;

    /** Rows returned by a list, so a report cannot become an export by accident. */
    public const int MAX_ROWS = 100;

    /** Searches readers made in the documentation. */
    public const string READERS = 'reader';

    /** Searches AI agents made for somebody, over MCP (§8.24.14). */
    public const string AGENTS = 'agent';

    /**
     * Daily traffic for a project: views and unique visitors per UTC day.
     *
     * @return list<array{day: string, views: int, visitors: int}>
     */
    public function dailyTraffic(string $projectId, CarbonImmutable $from, CarbonImmutable $to): array
    {
        /** @var list<object{day: string, views: int|string, visitors: int|string}> $rows */
        $rows = DB::table('page_views')
            ->selectRaw('`day`, SUM(`views`) AS `views`, COUNT(DISTINCT `visitor_hash`) AS `visitors`')
            ->where('project_id', $projectId)
            ->whereBetween('day', [$from->toDateString(), $to->toDateString()])
            ->groupBy('day')
            ->orderBy('day')
            ->get()
            ->all();

        return array_map(
            static fn (object $row): array => [
                'day' => (string) $row->day,
                'views' => (int) $row->views,
                'visitors' => (int) $row->visitors,
            ],
            $rows,
        );
    }

    /**
     * The busiest pages in a window.
     *
     * 🛑 No k-threshold here, and the asymmetry with queries is deliberate.
     * §8.17.5 puts the threshold on "displayed **queries**", and the reason is
     * what each column is: a path is a document the operator published, and a
     * query is a sentence a reader composed. Suppressing a page with four
     * readers would hide the operator's own content from them while protecting
     * nobody, because the path reveals nothing a reader typed.
     *
     * The visitor count is still reported per path, because "one visitor read
     * this forty times" and "forty visitors read this once" are different facts
     * about a documentation page.
     *
     * 🛑 **Visitor-days, and named so (RM-145, D1-14).** The visitor hash is
     * salted per day (§8.17.3), so one reader on seven days is seven hashes,
     * and `COUNT(DISTINCT visitor_hash)` over a window counts each reader once
     * per day they came. That is a real figure — reader-days of attention —
     * but it is not "visitors", and the column said it was. A unique-visitor
     * count over a window is not a figure this installation can produce, by
     * design.
     *
     * @return list<array{path: string, views: int, visitor_days: int}>
     */
    public function topPages(string $projectId, CarbonImmutable $from, CarbonImmutable $to): array
    {
        /** @var list<object{path: string, views: int|string, visitor_days: int|string}> $rows */
        $rows = DB::table('page_views')
            /*
             * 🛑 By the hash, which is case- and accent-exact. The path column's
             * collation ignores both, so `/API/` and `/api/` were added together
             * under one spelling (RM-797, B33-19). The same in every report here.
             */
            ->selectRaw('ANY_VALUE(`path`) AS `path`, SUM(`views`) AS `views`, COUNT(DISTINCT `visitor_hash`) AS `visitor_days`')
            ->where('project_id', $projectId)
            ->whereBetween('day', [$from->toDateString(), $to->toDateString()])
            ->groupBy('path_hash')
            ->orderByDesc('views')
            ->limit(self::MAX_ROWS)
            ->get()
            ->all();

        return array_map(
            static fn (object $row): array => [
                'path' => (string) $row->path,
                'views' => (int) $row->views,
                'visitor_days' => (int) $row->visitor_days,
            ],
            $rows,
        );
    }

    /**
     * 🛑 §8.17.8's "per-domain breakdown dimension, so N domains serving the
     * same content produce one comprehensible figure".
     *
     * The figure is comprehensible because the join is to `domains` and the
     * grouping is per host: an operator serving one project on four hosts sees
     * four rows that sum to the project total, rather than one number they
     * cannot attribute or four separate reports they have to add up themselves.
     *
     * Visitor-days, for the reason {@see self::topPages()} gives.
     *
     * @return list<array{host: string, views: int, visitor_days: int}>
     */
    public function byDomain(string $projectId, CarbonImmutable $from, CarbonImmutable $to): array
    {
        /** @var list<object{host: string|null, views: int|string, visitor_days: int|string}> $rows */
        $rows = DB::table('page_views')
            ->join('domains', 'domains.id', '=', 'page_views.domain_id')
            ->selectRaw('`domains`.`host` AS `host`, SUM(`page_views`.`views`) AS `views`, COUNT(DISTINCT `page_views`.`visitor_hash`) AS `visitor_days`')
            ->where('page_views.project_id', $projectId)
            ->whereBetween('page_views.day', [$from->toDateString(), $to->toDateString()])
            ->groupBy('domains.host')
            ->orderByDesc('views')
            ->limit(self::MAX_ROWS)
            ->get()
            ->all();

        return array_map(
            static fn (object $row): array => [
                'host' => (string) ($row->host ?? ''),
                'views' => (int) $row->views,
                'visitor_days' => (int) $row->visitor_days,
            ],
            $rows,
        );
    }

    /**
     * 🛑 §8.17.5's displayed search queries, k-anonymous.
     *
     * The `HAVING` clause is the requirement. Everything below the threshold
     * stays in the database and is never materialised — see the class note for
     * why that is stronger than filtering the result.
     *
     * 🛑 The threshold is applied **within a single UTC day**, and that is
     * the only boundary on which it means anything.
     *
     * The first version grouped by (query) across the whole window and counted
     * `COUNT(DISTINCT visitor_hash)` over it, reasoning that summing the daily
     * rows first would let seven appearances of one person clear a threshold of
     * five. The reasoning was right and the implementation contradicted it,
     * because {@see DailySalt} gives each day its own salt: the
     * same reader hashes to a DIFFERENT value every day, by design and as
     * §8.17.3 requires. So one person searching on seven days produced seven
     * distinct hashes, `COUNT(DISTINCT)` returned 7, and the query was
     * published - the exact failure the docblock claimed to prevent, with the
     * salt rotation supplying the distinctness.
     *
     * Cross-day visitor counting is not merely unimplemented here; it is
     * **impossible**, and deliberately so. Within one day the hashes are
     * comparable and distinct hashes mean distinct visitors (erring toward
     * merging, since §8.17.2 truncates the address first), so the day is the
     * largest window over which k-anonymity is a real property. A query is
     * therefore released only if some single day in the window saw it from k
     * or more distinct visitors.
     *
     * §The figure returned is named `peak_daily_visitors` rather than
     * `visitors` for the same reason: an operator shown "visitors: 6" beside a
     * seven-day window will read it as six people that week and it is not
     * that number, nor is that number knowable.
     *
     * @param  string  $source  {@see READERS} or {@see AGENTS}; §8.24.14 reports them apart
     * @return list<array{query: string, searches: int, peak_daily_visitors: int, zero_result_searches: int}>
     */
    public function topQueries(string $projectId, CarbonImmutable $from, CarbonImmutable $to, string $source = self::READERS): array
    {
        /** @var list<object{query: string, searches: int|string, peak: int|string, zero: int|string}> $rows */
        $rows = DB::query()
            ->fromSub($this->daily($projectId, $from, $to, $source), 'daily')
            ->selectRaw(
                '`query`, '.
                'SUM(`searches`) AS `searches`, '.
                'SUM(`zero`) AS `zero`, '.
                'MAX(`visitors`) AS `peak`',
            )
            ->groupBy('query')
            /*
             * 🛑 MAX of the per-day counts, never SUM. Summing would add up
             * the same person's seven daily identities again one level out and
             * reintroduce the defect this subquery exists to remove.
             */
            ->havingRaw('MAX(`visitors`) >= ?', [$this->threshold()])
            ->orderByDesc('searches')
            ->limit(self::MAX_ROWS)
            ->get()
            ->all();

        return array_map(
            static fn (object $row): array => [
                'query' => (string) $row->query,
                'searches' => (int) $row->searches,
                'peak_daily_visitors' => (int) $row->peak,
                'zero_result_searches' => (int) $row->zero,
            ],
            $rows,
        );
    }

    /**
     * How many distinct queries were suppressed by the threshold.
     *
     * 🛑 A count and nothing else — no queries, no visitor counts, no
     * examples. It exists so the admin UI can say "and 94 queries seen by fewer
     * than 5 visitors are not shown", which is the honest alternative to a
     * silently short list. An operator who does not know the list is truncated
     * will conclude their readers search for nothing, and the next thing they
     * do is look for a setting to turn the threshold off.
     *
     * @param  string  $source  {@see READERS} or {@see AGENTS}
     */
    public function suppressedQueryCount(string $projectId, CarbonImmutable $from, CarbonImmutable $to, string $source = self::READERS): int
    {
        /** @var object{total: int|string}|null $row */
        $row = DB::query()
            ->fromSub(
                /*
                 * 🛑 The same per-day boundary as {@see self::topQueries()},
                 * and it has to be: a query suppressed there but counted as
                 * released here (or the reverse) would make the "and N further
                 * queries are withheld" line disagree with the list above it,
                 * and an operator reconciling the two would conclude the
                 * threshold is arbitrary.
                 */
                DB::query()
                    ->fromSub($this->daily($projectId, $from, $to, $source), 'daily')
                    ->select('query')
                    ->groupBy('query')
                    ->havingRaw('MAX(`visitors`) < ?', [$this->threshold()]),
                'below',
            )
            ->selectRaw('COUNT(*) AS `total`')
            ->first();

        return $row === null ? 0 : (int) $row->total;
    }

    /**
     * One row per (query, day): that day's searches, zero-result searches and
     * distinct visitors.
     *
     * 🛑 Shared by both callers deliberately. The k-anonymity boundary is
     * the one thing in this class that must not be stated twice, because two
     * copies are two things to keep in step and the cost of them drifting is a
     * query published to somebody it identifies.
     */
    private function daily(string $projectId, CarbonImmutable $from, CarbonImmutable $to, string $source): Builder
    {
        return DB::table('search_queries')
            ->selectRaw(
                '`query`, '.
                'SUM(`searches`) AS `searches`, '.
                'SUM(`zero_result_searches`) AS `zero`, '.
                'COUNT(DISTINCT `visitor_hash`) AS `visitors`',
            )
            ->where('source', $source)
            ->where('project_id', $projectId)
            ->whereBetween('day', [$from->toDateString(), $to->toDateString()])
            ->groupBy('query', 'day');
    }

    /**
     * §8.17.7's "was this page helpful", per page.
     *
     * @return list<array{path: string, helpful: int, unhelpful: int}>
     */
    public function feedback(string $projectId, CarbonImmutable $from, CarbonImmutable $to): array
    {
        /** @var list<object{path: string, helpful: int|string, unhelpful: int|string}> $rows */
        $rows = DB::table('page_feedback')
            ->selectRaw(
                'ANY_VALUE(`path`) AS `path`, '.
                'SUM(CASE WHEN `helpful` = 1 THEN 1 ELSE 0 END) AS `helpful`, '.
                'SUM(CASE WHEN `helpful` = 0 THEN 1 ELSE 0 END) AS `unhelpful`',
            )
            ->where('project_id', $projectId)
            ->whereBetween('day', [$from->toDateString(), $to->toDateString()])
            ->groupBy('path_hash')
            ->orderByDesc('unhelpful')
            ->limit(self::MAX_ROWS)
            ->get()
            ->all();

        return array_map(
            static fn (object $row): array => [
                'path' => (string) $row->path,
                'helpful' => (int) $row->helpful,
                'unhelpful' => (int) $row->unhelpful,
            ],
            $rows,
        );
    }

    /**
     * §8.17.7's broken links, worst first.
     *
     * Ordered by hits because the operator's question is "which broken link is
     * costing me the most readers", and grouped by (path, referrer) because the
     * answer has two halves: the page that is missing, and the page that still
     * points at it.
     *
     * @return list<array{path: string, referer: string|null, hits: int}>
     */
    public function brokenLinks(string $projectId, CarbonImmutable $from, CarbonImmutable $to): array
    {
        /** @var list<object{path: string, referer: string|null, hits: int|string}> $rows */
        $rows = DB::table('broken_links')
            ->selectRaw('ANY_VALUE(`path`) AS `path`, ANY_VALUE(`referer`) AS `referer`, SUM(`hits`) AS `hits`')
            ->where('project_id', $projectId)
            ->whereBetween('day', [$from->toDateString(), $to->toDateString()])
            ->groupBy('path_hash', 'referer_hash')
            ->orderByDesc('hits')
            ->limit(self::MAX_ROWS)
            ->get()
            ->all();

        return array_map(
            static fn (object $row): array => [
                'path' => (string) $row->path,
                'referer' => $row->referer === null ? null : (string) $row->referer,
                'hits' => (int) $row->hits,
            ],
            $rows,
        );
    }

    /**
     * The k in force, which is not necessarily the k configured.
     *
     * 🛑 Public so the admin UI can state the number it is applying and
     * `doctor` can report a clamp. A threshold an operator cannot see is one
     * they will assume is whatever they typed.
     */
    public function threshold(): int
    {
        /*
         * Narrowed rather than cast, per the level-9 idiom in
         * {@see \App\Branding\Assets\AssetIntake::maxPixels()}. The fallback is
         * the floor itself: a k-threshold nobody can parse must not become 0,
         * because 0 would publish every single-visitor query in the
         * installation.
         */
        $configured = config('analytics.k_anonymity');

        return max(self::MIN_K, is_numeric($configured) ? (int) $configured : self::MIN_K);
    }
}
