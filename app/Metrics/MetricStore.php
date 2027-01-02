<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Metrics;

use App\Builds\FailureClass;
use App\Console\Commands\DoctorCommand;
use App\Search\SearchPlaces;
use Illuminate\Support\Facades\Cache;

/**
 * The counters and histograms §15.1 needs accumulated between scrapes.
 *
 * Prometheus is a pull system with no memory of its own: between two scrapes
 * something must hold the running totals, and in a php-fpm binding nothing
 * survives a request. So they live in the cache store — Valkey in the shipped
 * profile (§11.1), which is also where §8.11.8's penalty box already keeps its
 * windows.
 *
 * ## 🛑 Why the buckets are stored non-cumulatively
 *
 * A Prometheus histogram is exposed cumulatively: `le="0.015"` counts every
 * observation at or below 15 ms, so the eleven buckets of
 * {@see Sli::Resolution} nest. The naive implementation increments every bucket
 * at or above the observed value — **eleven cache writes for one observation**,
 * on the serving path, for a metric whose own budget is 15 ms.
 *
 * This stores one bucket per observation and cumulates at scrape time, where
 * the arithmetic is free and happens once per scrape rather than once per
 * request. {@see Exposition} does the summing, and
 * `ExpositionTest::test_histogram_buckets_are_cumulative()` asserts the
 * exposed numbers are cumulative — the property that matters — rather than
 * asserting the storage shape, which is an implementation detail.
 *
 * ## 🛑 Why there is no series index
 *
 * Reading a metric back requires knowing which label combinations exist, and
 * the usual answer is a set maintained beside the counters. That set is a
 * read-modify-write on the hot path and a lost update loses a series.
 *
 * It is not needed here, and that is a property of §15.1's list rather than a
 * trick: every event-time SLI has either no labels or a label whose values are
 * a PHP enum ({@see FailureClass}). The one unbounded label the
 * requirement asks for — queue wait *by organisation* — belongs to a gauge that
 * {@see PulledGauges} reads from MySQL at scrape time, labels and all. So the
 * cardinality of this store is bounded at compile time, and an installation
 * with fifty thousand organisations adds no series to it.
 *
 * ## 🛑 Why every write is fail-open
 *
 * A metrics write that throws must never fail the request that triggered it.
 * Valkey being down is an observability outage; a documentation page 500ing
 * because its latency could not be recorded would be an availability outage
 * caused by the instrument. `MetricRecordingTest` asserts it by pointing the
 * store at a store that throws.
 *
 * Fail-open is not the same as silent, though (Q-18): a scrape during a
 * cache outage would otherwise report stale totals and no error. Every
 * failure goes to {@see SwallowedErrors} — a write leaves a
 * throttled log line, and a read that fails during a scrape is counted into
 * that scrape's `docup_metrics_collection_errors`, so a missing series has a
 * stated cause. {@see DoctorCommand} and the readiness probe still cover the
 * cache being reachable at all.
 */
final readonly class MetricStore
{
    /**
     * 🛑 Keys never expire, and that is deliberate.
     *
     * A Prometheus counter must not fall. `rate()` reads a decrease as a
     * counter reset — which it handles, treating the drop as a restart — so a
     * TTL would not corrupt the data, it would silently delete the history
     * between scrapes and report a rate of zero for a busy minute.
     *
     * The consequence is that the cache store must not evict these keys under
     * memory pressure, which `maxmemory-policy noeviction` or `volatile-*`
     * guarantees and `allkeys-lru` does not. `doctor` checks it, because the
     * symptom of getting it wrong is a graph with holes rather than an error.
     */
    private const string PREFIX = 'metrics:';

    /** Microseconds, so the sum can live in an integer counter. */
    private const int SUM_SCALE = 1_000_000;

    /** Under the prefix, so the never-evict requirement covers it too. */
    private const string SEARCH_BUSY_KEY = self::PREFIX.'search:busy';

    /**
     * Add to a counter.
     *
     * @param  array<string, string>  $labels  label name => value
     */
    public function increment(Sli $sli, array $labels = [], int $by = 1): void
    {
        $this->add(self::key($sli, $labels, 'c'), $by);
    }

    /**
     * Record one observation against a histogram.
     *
     * Three writes: the bucket the value falls in, the running sum and the
     * count. Not eleven — see the class docblock.
     *
     * @param  float  $value  in the metric's own unit (seconds, for all three
     *                        histograms in {@see Sli})
     * @param  array<string, string>  $labels
     */
    public function observe(Sli $sli, float $value, array $labels = []): void
    {
        $base = self::key($sli, $labels, 'h');

        $this->add($base.':b'.self::bucketIndex($sli, $value), 1);
        $this->add($base.':sum', (int) round($value * self::SUM_SCALE));
        $this->add($base.':count', 1);
    }

    /**
     * @param  array<string, string>  $labels
     */
    public function counter(Sli $sli, array $labels = []): int
    {
        return self::integer(self::read(self::key($sli, $labels, 'c')));
    }

    /**
     * One histogram's stored shape, non-cumulative.
     *
     * @param  array<string, string>  $labels
     * @return array{buckets: list<int>, sum: float, count: int} `buckets` is
     *                                                           one entry per boundary in {@see Sli::buckets()} plus a final
     *                                                           overflow entry for `+Inf`
     */
    public function histogram(Sli $sli, array $labels = []): array
    {
        $base = self::key($sli, $labels, 'h');
        $buckets = [];

        /* One past the boundary count: the last entry is the `+Inf` overflow. */
        for ($i = 0, $n = count($sli->buckets()); $i <= $n; $i++) {
            $buckets[] = self::integer(self::read($base.':b'.$i));
        }

        return [
            'buckets' => $buckets,
            'sum' => self::integer(self::read($base.':sum')) / self::SUM_SCALE,
            'count' => self::integer(self::read($base.':count')),
        ];
    }

    /**
     * Which bucket an observation falls in.
     *
     * The index of the first boundary the value is at or below, or the overflow
     * index when it exceeds every boundary. `<=` and not `<`, because `le` in
     * the exposition means "less than or equal" and a value exactly on §9.2's
     * budget is inside it.
     */
    private static function bucketIndex(Sli $sli, float $value): int
    {
        foreach ($sli->buckets() as $index => $boundary) {
            if ($value <= $boundary) {
                return $index;
            }
        }

        return count($sli->buckets());
    }

    /**
     * 🛑 Label values are part of a cache key, so they are escaped rather than
     * trusted.
     *
     * Today every label value is an enum case or an organisation id, but a
     * label value that contained the separator would collide two series into
     * one — and a metric quietly counting two things is worse than a metric
     * that is missing.
     *
     * @param  array<string, string>  $labels
     * @param  'c'|'h'  $kind
     */
    private static function key(Sli $sli, array $labels, string $kind): string
    {
        $key = self::PREFIX.$kind.':'.$sli->value;

        if ($labels === []) {
            return $key;
        }

        /* Sorted, so {a,b} and {b,a} are one series rather than two. */
        ksort($labels);

        foreach ($labels as $name => $value) {
            $key .= ':'.$name.'='.str_replace([':', '='], '_', $value);
        }

        return $key;
    }

    /** Fail-open, for the reason in the class docblock. */
    private function add(string $key, int $by): void
    {
        try {
            /*
             * `increment` on a missing key is driver-dependent — Redis creates
             * it, the array store returns false — so a miss is written
             * explicitly. The same shape as `PenaltyBox::record()`, which met
             * this first.
             */
            if (Cache::increment($key, $by) === false) {
                Cache::forever($key, $by);
            }
        } catch (\Throwable $failure) {
            /*
             * Not raised, and not logged once per observation: a cache outage
             * would produce a line per observation — on the serving path, at
             * request volume — which is a second outage wearing the costume of
             * diagnostics. {@see SwallowedErrors} logs once a minute per host
             * instead, and does not try to count this in the store that just
             * refused it.
             */
            SwallowedErrors::report(SwallowSite::MetricStoreWrite, $failure);
        }
    }

    /**
     * Count one error a fail-open path swallowed.
     *
     * Only {@see SwallowedErrors::report()} calls this; it is the persistent
     * half of what that class records.
     */
    public function countSwallowed(SwallowSite $site): void
    {
        $this->add(self::swallowedKey($site), 1);
    }

    /**
     * How many errors one site has swallowed, or null when the store could
     * not say.
     *
     * 🛑 Null and not zero, because the two mean different things to
     * Prometheus. A counter that reads as zero during an outage and as its
     * real value afterwards is a reset followed by a jump, and `increase()`
     * reads the jump as new errors — an alert firing for failures that
     * happened weeks ago. An absent sample is a gap, which is the truth.
     */
    public function swallowed(SwallowSite $site): ?int
    {
        try {
            return self::integer(Cache::get(self::swallowedKey($site)));
        } catch (\Throwable $unreadable) {
            SwallowedErrors::report(SwallowSite::MetricStoreRead, $unreadable);

            return null;
        }
    }

    /**
     * Count one search answered busy (RM-419).
     *
     * Only {@see SearchPlaces} calls this. Fail-open like every
     * write here: a store that cannot count must not turn a busy answer into
     * an error.
     */
    public function countSearchBusy(): void
    {
        $this->add(self::SEARCH_BUSY_KEY, 1);
    }

    /**
     * How many searches have been answered busy, or null when the store could
     * not say. Null and not zero, for the reason {@see self::swallowed()}
     * gives.
     */
    public function searchBusy(): ?int
    {
        try {
            return self::integer(Cache::get(self::SEARCH_BUSY_KEY));
        } catch (\Throwable $unreadable) {
            SwallowedErrors::report(SwallowSite::MetricStoreRead, $unreadable);

            return null;
        }
    }

    /**
     * Beside the SLI keys and under the same prefix, so the never-evict
     * requirement in {@see self::PREFIX} covers it: a count that is evicted is
     * a count that falls.
     */
    private static function swallowedKey(SwallowSite $site): string
    {
        return self::PREFIX.'swallowed:'.$site->value;
    }

    /**
     * One key, or null when it is absent or could not be read.
     *
     * The failure is reported rather than dropped, so a scrape can say how
     * many of its numbers it could not read ({@see Exposition}).
     */
    private static function read(string $key): mixed
    {
        try {
            return Cache::get($key);
        } catch (\Throwable $unreadable) {
            SwallowedErrors::report(SwallowSite::MetricStoreRead, $unreadable);

            return null;
        }
    }

    /** Cache drivers return counters as `int` or as a numeric string. */
    private static function integer(mixed $value): int
    {
        return is_int($value) ? $value : (is_numeric($value) ? (int) $value : 0);
    }
}
