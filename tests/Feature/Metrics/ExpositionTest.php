<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Metrics;

use App\Metrics\Exposition;
use App\Metrics\MetricStore;
use App\Metrics\Sli;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * §15.1's exposition, asserted as Prometheus would read it.
 *
 * 🛑 The one failure this file exists for is the quiet one. A malformed page
 * is rejected by the scraper with a parse error, which is loud and immediate. A
 * **valid** page whose histogram buckets are not cumulative is accepted, drawn,
 * and silently produces quantiles that are not quantiles — so the numbers an
 * operator reports §9.2's budget against would be wrong in a way nothing
 * detects.
 */
final class ExpositionTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        /*
         * The array store, so one test's observations cannot reach another's.
         * It is also what `MetricStore` has to work against: `increment` on a
         * missing key returns false there and creates the key on Redis, and the
         * store handles both.
         */
        Cache::store('array')->clear();
        config(['cache.default' => 'array']);
    }

    private function render(): string
    {
        return $this->app->make(Exposition::class)->render();
    }

    private function store(): MetricStore
    {
        return $this->app->make(MetricStore::class);
    }

    /**
     * 🛑 Every SLI §15.1 names appears on every scrape, with data or without.
     *
     * A scrape is where an operator discovers what this installation publishes,
     * so the list is the requirement's list even when nine of the nine are
     * empty. The alternative — emitting only what has data — makes a missing
     * metric indistinguishable from a quiet one, and "is this installation
     * even reporting build failures?" becomes unanswerable.
     */
    public function test_every_sli_is_declared_on_an_empty_installation(): void
    {
        $body = $this->render();

        foreach (Sli::all() as $sli) {
            $this->assertStringContainsString(
                '# HELP '.$sli->metric().' ',
                $body,
                $sli->value.' has no HELP line',
            );
            $this->assertStringContainsString(
                '# TYPE '.$sli->metric().' '.$sli->type()->value,
                $body,
                $sli->value.' has no TYPE line',
            );
        }
    }

    /**
     * 🛑 The buckets are CUMULATIVE, which is the whole of the format.
     *
     * Five observations — 0.8 ms, 4 ms, 12 ms, 20 ms and 2.5 s — against
     * resolution's eleven boundaries. `le="0.005"` must count two (0.8 ms and
     * 4 ms), not one, and `le="+Inf"` must count all five including the one
     * past every finite boundary.
     *
     * {@see MetricStore} stores one bucket per observation, so this asserts the
     * summing it defers. Written as an explicit expected table rather than a
     * loop, because a loop that computed the cumulative sums would be the same
     * arithmetic as the code under test.
     */
    public function test_histogram_buckets_are_cumulative(): void
    {
        foreach ([0.0008, 0.004, 0.012, 0.02, 2.5] as $observation) {
            $this->store()->observe(Sli::Resolution, $observation);
        }

        $body = $this->render();
        $metric = Sli::Resolution->metric();

        foreach ([
            '0.001' => 1,
            '0.0025' => 1,
            '0.005' => 2,
            '0.01' => 2,
            '0.015' => 3,
            '0.025' => 4,
            '0.05' => 4,
            '0.1' => 4,
            '0.25' => 4,
            '0.5' => 4,
            '1' => 4,
            '+Inf' => 5,
        ] as $le => $expected) {
            $this->assertStringContainsString(
                $metric.'_bucket{le="'.$le.'"} '.$expected."\n",
                $body,
                'bucket le='.$le.' should be '.$expected,
            );
        }

        $this->assertStringContainsString($metric.'_count 5'."\n", $body);
        $this->assertStringContainsString($metric.'_sum 2.5368'."\n", $body);
    }

    /**
     * 🛑 `+Inf` equals `_count`, always.
     *
     * The format requires it and a scraper trusts it. A histogram whose last
     * finite bucket held every observation would claim nothing was ever slower
     * than its top boundary, so `histogram_quantile(0.99, ...)` clamps to that
     * boundary instead of reporting the tail — which is precisely the request
     * an operator went looking for.
     */
    public function test_the_overflow_bucket_equals_the_count(): void
    {
        /* Two past every boundary in the list, so the overflow is not zero. */
        $this->store()->observe(Sli::Resolution, 9.0);
        $this->store()->observe(Sli::Resolution, 11.0);
        $this->store()->observe(Sli::Resolution, 0.001);

        $body = $this->render();
        $metric = Sli::Resolution->metric();

        $this->assertStringContainsString($metric.'_bucket{le="+Inf"} 3'."\n", $body);
        $this->assertStringContainsString($metric.'_count 3'."\n", $body);
    }

    /**
     * 🛑 A value exactly on §9.2's budget is INSIDE it.
     *
     * `le` means "less than or equal", so a 15 ms resolution belongs in
     * `le="0.015"`. Getting this wrong by one bucket is invisible in a graph
     * and changes the answer to the only question §9.2 asks.
     */
    public function test_the_budget_boundary_is_inclusive(): void
    {
        $this->store()->observe(Sli::Resolution, 0.015);

        $body = $this->render();
        $metric = Sli::Resolution->metric();

        $this->assertStringContainsString($metric.'_bucket{le="0.015"} 1'."\n", $body);
        $this->assertStringContainsString($metric.'_bucket{le="0.01"} 0'."\n", $body);
    }

    /**
     * Build duration carries its failure class, and the successes carry `none`.
     *
     * §15.1 asks for duration *by failure class*; the builds that did not fail
     * are the baseline the classes are read against, so they need a label value
     * rather than a separate metric.
     */
    public function test_build_duration_is_labelled_by_failure_class(): void
    {
        $this->store()->observe(Sli::BuildDuration, 42.5, ['failure_class' => 'none']);
        $this->store()->observe(Sli::BuildDuration, 900.0, ['failure_class' => 'timeout']);

        $body = $this->render();
        $metric = Sli::BuildDuration->metric();

        $this->assertStringContainsString($metric.'_sum{failure_class="none"} 42.5'."\n", $body);
        $this->assertStringContainsString($metric.'_sum{failure_class="timeout"} 900'."\n", $body);
        $this->assertStringContainsString($metric.'_bucket{failure_class="timeout",le="1800"} 1'."\n", $body);

        /*
         * 🛑 And a class nobody has hit publishes no series. Twelve classes
         * times thirteen lines on an installation that never built anything is
         * cardinality bought for nothing, and Prometheus charges for series.
         */
        $this->assertStringNotContainsString($metric.'_count{failure_class="infra"}', $body);
    }

    /**
     * A counter that has never been incremented publishes no sample.
     *
     * Matched as a SAMPLE line rather than as the metric name: the name also
     * appears in its own `# HELP` and `# TYPE` lines, which is the whole point
     * of {@see self::test_every_sli_is_declared_on_an_empty_installation()}.
     * So the assertion is anchored to the start of a line and followed by a
     * digit, which only a sample is.
     */
    public function test_an_untouched_counter_has_no_sample(): void
    {
        $sample = '/^'.preg_quote(Sli::NotFound->metric(), '/').' [0-9]/m';

        $body = $this->render();

        $this->assertStringContainsString('# TYPE '.Sli::NotFound->metric().' counter', $body);
        $this->assertDoesNotMatchRegularExpression($sample, $body);

        $this->store()->increment(Sli::NotFound, [], 7);

        $body = $this->render();

        $this->assertMatchesRegularExpression($sample, $body);
        $this->assertStringContainsString(Sli::NotFound->metric().' 7'."\n", $body);
    }

    /**
     * 🛑 Bucket boundaries are written as decimals, never in exponent form.
     *
     * The format permits `1.5e-2`, and some tooling matches the `le` label as a
     * string: a series published as `le="1.5e-2"` does not join to one
     * published as `le="0.015"`, so a dashboard silently graphs half the data.
     * PHP's float-to-string switches to exponent form below 1e-5, which
     * authorisation's 0.0005 boundary is close enough to make this worth
     * asserting rather than assuming.
     */
    public function test_bucket_labels_are_decimal(): void
    {
        $this->store()->observe(Sli::Authorisation, 0.0001);

        $body = $this->render();

        $this->assertStringContainsString('le="0.0005"', $body);
        $this->assertStringNotContainsString('e-', $body);
        $this->assertStringNotContainsString('E-', $body);
    }

    /** The format is line-based and the last line ends. */
    public function test_the_body_ends_with_a_newline(): void
    {
        $this->assertStringEndsWith("\n", $this->render());
    }

    /**
     * The endpoint describes its own collection, and says so when a gauge
     * could not be read.
     *
     * 🛑 Without the error count, a collector that threw is indistinguishable
     * from a quiet installation: both show an absent series. That ambiguity is
     * the one thing a monitoring endpoint must not have.
     */
    public function test_the_scrape_describes_itself(): void
    {
        $body = $this->render();

        $this->assertStringContainsString('docup_metrics_collection_errors 0'."\n", $body);
        $this->assertMatchesRegularExpression(
            '/docup_metrics_collection_duration_seconds [0-9.]+\n/',
            $body,
        );
    }
}
