<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Doctor\Checks;

use App\Auth\Scope;
use App\Console\Doctor\DoctorCheck;
use App\Console\Doctor\DoctorReport;
use App\Search\SearchDriver;
use App\Search\SearchEngine;
use App\Search\SearchRetention;
use Illuminate\Support\Facades\DB;

/**
 * The doctor's "Search engine" check (SPEC 8.16.2).
 */
final class SearchCheck implements DoctorCheck
{
    public function run(DoctorReport $report): void
    {
        /** @var SearchEngine $engine */
        $engine = app(SearchEngine::class);
        $limits = $engine->limits();

        $report->pass(
            'Search engine',
            sprintf(
                '%s; shortest indexed word %d character%s, %d stopwords, no stemming%s. '
                .'A two-character term such as `go` is not in the index at all.',
                $engine->driver()->label(),
                $limits->minTokenSize,
                $limits->minTokenSize === 1 ? '' : 's',
                $limits->stopwordCount,
                $limits->typoTolerance ? ', typo tolerance on' : ', no typo tolerance',
            ),
            'SPEC 8.16.2',
        );

        /*
         * 🛑 Reachability, as a FAILURE for the optional engine only.
         *
         * §8.16.1 makes the default engine serviceless precisely so that the
         * optional one's outage is survivable — and the default engine is the
         * database this command is already talking to, so it cannot be
         * unreachable without everything else having failed first. An
         * unreachable Meilisearch, though, means every search returns nothing
         * while every page still renders, which is the kind of outage nobody
         * notices for a week.
         */
        if ($engine->driver()->needsAService() && ! $engine->isReachable()) {
            $report->fail(
                'Search engine reachable',
                $engine->driver()->label().' is configured and not answering. Search returns nothing.',
                'SPEC 8.16.1',
            );
        }

        /* 🛑 §8.16.1's "doctor warning at the threshold". */
        $threshold = config('docup.search.meilisearch_recommended_above_sections');
        $threshold = is_numeric($threshold) ? (int) $threshold : 200_000;
        $sections = $engine->sectionCount();

        /*
         * 🛑 The figures in this message were measured, replaced once, and
         * are the reason this row exists at all — so they are worth guarding.
         *
         * It used to say "p95 80 ms against 10 ms unfiltered at that size",
         * taken from §8.16.11's measurement at ~200,000 sections. Phase 37 ran
         * §9.2's own scale (`docup:perf:seed`, 500,004 sections) and found the
         * **`MATCH` predicate alone costs ~199 ms** there - a bare `COUNT(*)`
         * over the corpus for a rare term, no ranking, no scope filter, no
         * rows returned. §9.2's whole 200 ms budget goes on the index lookup.
         * The shipped query, with §8.16.3's three-level boost, measured 774 ms.
         *
         * 🛑 Narrowing the scope does not recover it: the same term over one
         * project's 10,000 sections measured 195.56 ms, and five builds against
         * twenty were indistinguishable. The cost tracks the corpus, not the
         * reader's reach, which is why this row is about the driver and not
         * about how much a reader may see.
         *
         * An operator reads this row to decide whether to run another service.
         * Quoting 80 ms where the floor is 199 ms is not a stale number, it is
         * advice that would keep somebody on a driver that cannot meet the
         * budget at this size. §18.4's consequence column pre-decided this
         * case, and this is it being applied.
         */
        if ($engine->driver() === SearchDriver::MysqlFulltext && $sections > $threshold) {
            $report->warn(
                'Search index size',
                sprintf(
                    'about %s sections, above the %s at which Meilisearch is recommended. '
                    .'Measured at 500,004 sections: the full-text index lookup alone costs about '
                    .'199 ms there - before ranking, before the reader scope, before PHP - which is '
                    .'the whole of the 200 ms search budget in SPEC 9.2. The ranked query measured '
                    .'774 ms. Reducing what a reader may search does not help: one project of '
                    .'10,000 sections measured the same as the whole corpus, because the cost '
                    .'tracks the index rather than the scope. Above this threshold Meilisearch is '
                    .'the recommended driver, not an alternative one: set '
                    .'DOCUP_SEARCH_DRIVER=meilisearch.',
                    number_format($sections),
                    number_format($threshold),
                ),
                'SPEC 8.16.1',
            );
        } else {
            $report->pass(
                'Search index size',
                sprintf('about %s sections, below the %s threshold', number_format($sections), number_format($threshold)),
                'SPEC 8.16.1',
            );
        }

        /*
         * 🛑 §8.12.21's gate, per project, as a WARNING.
         *
         * "A project's search MUST be disabled while its search generation lags
         * its policy generation" — a condition that persists until a reindex
         * runs and looks like an empty corpus from every other angle. A warning
         * rather than a failure: the installation is working as specified and
         * failing closed, which is correct behaviour and not a fault. What is
         * wrong is nobody knowing, which is what this line is for.
         */
        $stale = DB::table('projects')
            ->whereColumn('search_policy_generation', '<', 'policy_generation')
            ->where('search_generation', '>', 0)
            ->count();

        if ($stale > 0) {
            $report->warn(
                'Search generation gate',
                sprintf(
                    '%d project%s ha%s search DISABLED because its index predates the current policy. '
                    .'Disabled rather than stale, because stale results would be documents the new policy '
                    .'refuses. Run `docup:search-index` to re-enable.',
                    $stale,
                    $stale === 1 ? '' : 's',
                    $stale === 1 ? 's' : 've',
                ),
                'SPEC 8.12.21',
            );
        } else {
            $report->pass('Search generation gate', 'no project has search disabled', 'SPEC 8.12.21');
        }

        /*
         * §8.16.11's measured 28%: "50 republish cycles grew the index by 28%
         * and it plateaued there rather than reclaiming, with only
         * `OPTIMIZE TABLE` recovering the space." Reported because it does not
         * get better on its own and §10.9 puts the rebuild in a maintenance
         * window an application cannot choose.
         */
        $footprint = app(SearchRetention::class)->tableFootprint();

        if ($footprint['free_ratio'] >= 0.20) {
            $report->warn(
                'Search index reclaimable space',
                sprintf(
                    '%.0f%% of search_documents is reclaimable. §8.16.11 measured this plateauing near 28%% '
                    .'rather than recovering; only OPTIMIZE TABLE returns it, and it locks the table. '
                    .'Run `docup:search-retention --optimize` in a maintenance window.',
                    $footprint['free_ratio'] * 100,
                ),
                'SPEC 8.16.11',
            );
        } else {
            /*
             * Reported either way (Phase 46: the README is true of the code). Absent below the
             * threshold, the number of checks `doctor` prints depended on how
             * fragmented this database's index happened to be: a fresh CI
             * database printed one fewer than a long-lived one, against a
             * README that states the count and a test that asserts it.
             */
            $report->pass(
                'Search index reclaimable space',
                sprintf(
                    '%.0f%% of search_documents is reclaimable, under the 20%% at which a rebuild is worth its lock.',
                    $footprint['free_ratio'] * 100,
                ),
                'SPEC 8.16.11',
            );
        }
    }
}
