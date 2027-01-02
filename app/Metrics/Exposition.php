<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Metrics;

use App\Builds\FailureClass;
use App\Enums\LimiterName;
use App\Mcp\McpMetrics;
use App\OAuth\TokenMetrics;

/**
 * §15.1's endpoint body: the Prometheus text exposition format, 0.0.4.
 *
 * ## 🛑 Why this is thirty lines of string building and not a dependency
 *
 * A Prometheus client library brings a registry, a storage abstraction and a
 * collector interface, and this endpoint needs none of them: {@see MetricStore}
 * is the storage, {@see Sli} is the registry, and the format is a documented
 * line protocol. §11.4 rejected Laravel Pulse over a Livewire dependency for a
 * feature that was wanted; accepting one here for a format that can be written
 * out in full would be the same mistake with less to show for it.
 *
 * The format is not negotiable, though, and the places it is easy to get subtly
 * wrong are marked below. A malformed exposition is rejected by the scraper
 * with a parse error, which is at least loud — but a *valid* exposition with
 * non-cumulative histogram buckets is accepted and silently produces nonsense
 * quantiles, and that is the failure this class is written to avoid.
 *
 * ## The full SLI list is always present; the series are not padded
 *
 * Every {@see Sli} case emits its `# HELP` and `# TYPE` on every scrape, even
 * with no data behind it: §15.1 asks for "a named SLI list", and a scrape is
 * where an operator discovers what this installation publishes. Samples are
 * emitted only where something was observed.
 *
 * 🛑 The alternative — a zero sample for every label combination — was rejected
 * on cardinality. {@see Sli::BuildDuration} alone would publish twelve series
 * of thirteen lines on an installation that has never built anything, and
 * Prometheus charges for series. New series appearing mid-life is a case
 * `rate()` already handles correctly.
 */
final readonly class Exposition
{
    /**
     * @param  MetricStore  $store  the counters kept between scrapes (§15.1)
     * @param  PulledGauges  $gauges  the gauges read from the database at scrape time (§15.1)
     */
    public function __construct(
        private MetricStore $store,
        private PulledGauges $gauges,
    ) {}

    /**
     * Render the whole exposition.
     *
     * @return string ending in a newline, which the format requires
     */
    public function render(): string
    {
        $startedAt = hrtime(true);

        /*
         * The store's unreadable keys, counted across this render only. The
         * tally is per process and only grows, so the difference is this
         * scrape's own failures, whatever the process did before it (Q-18).
         */
        $unreadBefore = SwallowedErrors::count(SwallowSite::MetricStoreRead);

        $pulled = $this->gauges->collect();
        $lines = [];

        foreach (Sli::all() as $sli) {
            $lines[] = '# HELP '.$sli->metric().' '.self::escapeHelp($sli->help());
            $lines[] = '# TYPE '.$sli->metric().' '.$sli->type()->value;

            foreach ($this->samplesFor($sli, $pulled['samples']) as $line) {
                $lines[] = $line;
            }
        }

        foreach ($this->swallowedLines() as $line) {
            $lines[] = $line;
        }

        foreach ($this->searchBusyLines() as $line) {
            $lines[] = $line;
        }

        $unread = SwallowedErrors::count(SwallowSite::MetricStoreRead) - $unreadBefore;

        foreach ($this->selfDescription($pulled['errors'] + $unread, $startedAt) as $line) {
            $lines[] = $line;
        }

        return implode("\n", $lines)."\n";
    }

    /**
     * @param  list<array{sli: Sli, labels: array<string, string>, value: float}>  $pulled
     * @return list<string>
     */
    private function samplesFor(Sli $sli, array $pulled): array
    {
        if (! $sli->recordedAtEventTime()) {
            $lines = [];

            foreach ($pulled as $sample) {
                if ($sample['sli'] === $sli) {
                    $lines[] = $sli->metric().self::labels($sample['labels']).' '.self::number($sample['value']);
                }
            }

            return $lines;
        }

        return $sli->type() === MetricType::Histogram
            ? $this->histogramLines($sli)
            : $this->counterLines($sli);
    }

    /** @return list<string> */
    private function counterLines(Sli $sli): array
    {
        $lines = [];

        foreach (self::counterLabelSets($sli) as $labels) {
            $value = $this->store->counter($sli, $labels);

            if ($value !== 0) {
                $lines[] = $sli->metric().self::labels($labels).' '.self::number((float) $value);
            }
        }

        return $lines;
    }

    /**
     * Which label combinations an event-time counter can hold, enumerated for
     * the reason {@see histogramLabelSets()} gives.
     *
     * @return list<array<string, string>>
     */
    private static function counterLabelSets(Sli $sli): array
    {
        return match ($sli) {
            Sli::McpRequests => McpMetrics::requestLabels(),
            Sli::AgentTokens => TokenMetrics::labels(),
            Sli::LimiterHits => array_map(static fn (LimiterName $limiter): array => ['limiter' => $limiter->value], LimiterName::cases()),
            default => [[]],
        };
    }

    /**
     * One histogram, cumulated.
     *
     * 🛑 **The running total, not the bucket's own count.** `le="0.015"` in the
     * exposition format means "observations at or below 15 ms", so each line
     * carries the sum of its own bucket and every bucket before it.
     * {@see MetricStore} stores them non-cumulatively — one write per
     * observation instead of eleven — and this is where that is paid back.
     *
     * Getting it wrong is the dangerous kind of wrong: the scrape parses, the
     * graphs draw, and `histogram_quantile` returns a plausible number that is
     * not the quantile. Asserted in `ExpositionTest` against a known set of
     * observations rather than against the storage shape.
     *
     * 🛑 `+Inf` is mandatory and must equal `_count`. A histogram whose last
     * bucket is finite claims nothing was observed above it, so a scraper
     * computing a high quantile clamps to that boundary instead of reporting
     * the tail — which is exactly the case §9.2's budget is about.
     *
     * @return list<string>
     */
    private function histogramLines(Sli $sli): array
    {
        $lines = [];

        foreach ($this->histogramLabelSets($sli) as $labels) {
            $histogram = $this->store->histogram($sli, $labels);

            if ($histogram['count'] === 0) {
                continue;
            }

            $running = 0;
            $boundaries = $sli->buckets();

            foreach ($boundaries as $index => $boundary) {
                $running += $histogram['buckets'][$index] ?? 0;
                $lines[] = $sli->metric().'_bucket'
                    .self::labels($labels + ['le' => self::number($boundary)])
                    .' '.$running;
            }

            /* The overflow bucket, which {@see MetricStore} keeps one past the
             * boundary list. Its running total is every observation. */
            $running += $histogram['buckets'][count($boundaries)] ?? 0;
            $lines[] = $sli->metric().'_bucket'.self::labels($labels + ['le' => '+Inf']).' '.$running;

            $lines[] = $sli->metric().'_sum'.self::labels($labels).' '.self::number($histogram['sum']);
            $lines[] = $sli->metric().'_count'.self::labels($labels).' '.$running;
        }

        return $lines;
    }

    /**
     * Which label combinations an event-time histogram can hold.
     *
     * Enumerated from PHP, never from the store — {@see MetricStore} explains
     * why that is possible and why it matters. `none` for a build that
     * succeeded: §15.1 asks for duration *by failure class*, and the builds that
     * did not fail are the baseline the classes are read against.
     *
     * @return list<array<string, string>>
     */
    private function histogramLabelSets(Sli $sli): array
    {
        if ($sli === Sli::McpDuration) {
            return McpMetrics::durationLabels();
        }

        if ($sli !== Sli::BuildDuration) {
            return [[]];
        }

        $sets = [['failure_class' => 'none']];

        foreach (FailureClass::cases() as $class) {
            $sets[] = ['failure_class' => $class->value];
        }

        return $sets;
    }

    /**
     * `docup_swallowed_errors_total`: what the fail-open paths caught (Q-18).
     *
     * Not a tenth SLI, for the reason {@see self::selfDescription()} gives
     * about its own two: §15.1's list is nine entries, and this one is about
     * the paths that are allowed to fail rather than about the installation's
     * service. It is the series to alert on — any increase means a trail, a
     * verdict or an announcement stopped being written while the request that
     * should have written it carried on.
     *
     * 🛑 Every counted site publishes a sample, zero included — the one place
     * this endpoint pads. The class docblock refuses padding on cardinality
     * grounds; here the budget is the {@see SwallowSite} enum, a handful of
     * series, and the alert needs them: `increase()` over a series that first
     * appears at 1 sees no increase, so the first swallowed error — the one
     * that matters — would never fire.
     *
     * A site whose count could not be read publishes nothing rather than zero
     * ({@see MetricStore::swallowed()} says why), and the read is counted as a
     * collection error.
     *
     * @return list<string>
     */
    private function swallowedLines(): array
    {
        $lines = [
            '# HELP docup_swallowed_errors_total Errors a fail-open path caught and survived, by the catch that caught them',
            '# TYPE docup_swallowed_errors_total counter',
        ];

        foreach (SwallowSite::cases() as $site) {
            if (! $site->counted()) {
                continue;
            }

            $value = $this->store->swallowed($site);

            if ($value !== null) {
                $lines[] = 'docup_swallowed_errors_total'.self::labels(['site' => $site->value]).' '.$value;
            }
        }

        return $lines;
    }

    /**
     * `docup_search_busy_total`: searches answered busy because every place
     * for one was taken (RM-419, §8.16.6).
     *
     * Not a tenth SLI, for the same reason as {@see self::swallowedLines()}:
     * §15.1's list is nine entries, and this counts a limit an operator set
     * rather than the service readers get. The log line says once a minute
     * that the limit is biting; this says how often, so it can be graphed and
     * alerted on as a rate.
     *
     * 🛑 Published as zero before the first refusal, for the reason
     * {@see self::swallowedLines()} pads: `increase()` over a series that
     * first appears at 1 sees no increase. Nothing when the store could not
     * say, and the read is counted as a collection error.
     *
     * @return list<string>
     */
    private function searchBusyLines(): array
    {
        $value = $this->store->searchBusy();

        return $value === null ? [] : [
            '# HELP docup_search_busy_total Searches answered busy because every place for one was taken',
            '# TYPE docup_search_busy_total counter',
            'docup_search_busy_total '.$value,
        ];
    }

    /**
     * The endpoint describing its own collection.
     *
     * Not a tenth SLI. §15.1's list is nine entries and these two are about the
     * instrument: a scrape duration that is climbing says a gauge query has
     * stopped being bounded, and a non-zero error count is why a series is
     * missing — a gauge query that threw, or a counter the
     * cache store would not return. Without the second, a failed collector is
     * indistinguishable from "nothing to report", which is the one thing a
     * monitoring endpoint must never be ambiguous about.
     *
     * @return list<string>
     */
    private function selfDescription(int $errors, int|float $startedAt): array
    {
        return [
            '# HELP docup_metrics_collection_errors Readings that could not be collected on this scrape: a gauge query, or a key the cache store would not return',
            '# TYPE docup_metrics_collection_errors gauge',
            'docup_metrics_collection_errors '.$errors,
            '# HELP docup_metrics_collection_duration_seconds Time spent collecting this exposition',
            '# TYPE docup_metrics_collection_duration_seconds gauge',
            'docup_metrics_collection_duration_seconds '.self::number((hrtime(true) - $startedAt) / 1_000_000_000),
        ];
    }

    /**
     * 🛑 Label values are escaped per the exposition format: backslash, double
     * quote and newline.
     *
     * Today's values are enum cases and organisation slugs, neither of which can
     * contain any of the three. It is done anyway because the format has no
     * recovery from a broken label — the scraper rejects the whole page, so one
     * bad character takes every metric down, not one.
     *
     * @param  array<string, string>  $labels
     */
    private static function labels(array $labels): string
    {
        if ($labels === []) {
            return '';
        }

        $pairs = [];

        foreach ($labels as $name => $value) {
            $escaped = str_replace(['\\', '"', "\n"], ['\\\\', '\\"', '\\n'], $value);
            $pairs[] = $name.'="'.$escaped.'"';
        }

        return '{'.implode(',', $pairs).'}';
    }

    /**
     * A number the format accepts.
     *
     * `0.015` and not `1.5E-2`: the format permits exponential notation, but a
     * `le` label is matched as a *string* by some tooling and `le="1.5E-2"` does
     * not join to `le="0.015"`. Fourteen significant digits, trailing zeros
     * trimmed, because a bucket boundary written `0.014999999999999999` makes
     * two series out of one.
     */
    private static function number(float $value): string
    {
        if (! is_finite($value)) {
            return $value > 0 ? '+Inf' : '-Inf';
        }

        $formatted = rtrim(rtrim(number_format($value, 6, '.', ''), '0'), '.');

        return $formatted === '' || $formatted === '-' ? '0' : $formatted;
    }

    /** Help text is one line; a newline in it would end the metric early. */
    private static function escapeHelp(string $help): string
    {
        return str_replace(['\\', "\n"], ['\\\\', ' '], $help);
    }
}
