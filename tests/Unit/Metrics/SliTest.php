<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Unit\Metrics;

use App\Metrics\MetricType;
use App\Metrics\Sli;
use PHPUnit\Framework\TestCase;

/**
 * §15.1's SLI list, asserted against the requirement's own wording.
 *
 * The requirement names nine: "resolution p95, authorisation p95, publish lag,
 * queue wait by organisation, build duration by failure class, certificate
 * issuance success rate, search index lag, 404 rate, penalty-box trips".
 * §8.24.18 adds four for the MCP server: requests, their latency, tokens and
 * limiter hits. This file is where those sentences become a test, so an SLI
 * arriving or going missing is a failure rather than a diff nobody reads.
 */
final class SliTest extends TestCase
{
    /** 🛑 Thirteen: §15.1's nine, then §8.24.18's four. */
    public function test_the_list_is_the_requirement_s_list(): void
    {
        $this->assertCount(13, Sli::all(), '§15.1 names nine SLIs and §8.24.18 four');

        $this->assertSame([
            'resolution',
            'authorisation',
            'publish_lag',
            'queue_wait',
            'build_duration',
            'certificate_issuance',
            'search_index_lag',
            'not_found',
            'penalty_box_trips',
            'mcp_requests',
            'mcp_duration',
            'agent_tokens',
            'limiter_hits',
        ], array_map(static fn (Sli $sli): string => $sli->value, Sli::all()));
    }

    /**
     * 🛑 Every metric name is a distinct, valid Prometheus name.
     *
     * `[a-zA-Z_:][a-zA-Z0-9_:]*` is the grammar; a name outside it makes the
     * whole page unparseable, so one bad SLI takes every other down with
     * it. The `docup_` prefix is convention rather than grammar, and it is
     * asserted because an unprefixed metric collides with whatever else the
     * operator scrapes into the same Prometheus.
     */
    public function test_every_metric_name_is_valid_and_unique(): void
    {
        $names = [];

        foreach (Sli::all() as $sli) {
            $name = $sli->metric();

            $this->assertMatchesRegularExpression('/^[a-zA-Z_:][a-zA-Z0-9_:]*$/', $name);
            $this->assertStringStartsWith('docup_', $name);

            $names[] = $name;
        }

        $this->assertSame($names, array_unique($names), 'two SLIs share a metric name');
    }

    /**
     * Prometheus naming: a counter ends `_total`, a duration ends `_seconds`.
     *
     * Not pedantry. Tooling and dashboards key off the suffix, and a counter
     * without `_total` is the single most common reason a `rate()` query
     * written from a dashboard template returns nothing.
     */
    public function test_names_follow_the_unit_suffix_convention(): void
    {
        foreach (Sli::all() as $sli) {
            if ($sli->type() === MetricType::Counter) {
                $this->assertStringEndsWith('_total', $sli->metric(), $sli->value.' is a counter');
            }

            if ($sli->type() === MetricType::Histogram) {
                $this->assertStringEndsWith('_seconds', $sli->metric(), $sli->value.' measures time');
            }
        }
    }

    /**
     * 🛑 Bucket boundaries ascend strictly, and §9.2's budget is one of them.
     *
     * The ascent is the exposition's correctness condition: `Exposition`
     * cumulates in list order, so a list out of order produces bucket counts
     * that fall as `le` rises, which parses cleanly and makes
     * `histogram_quantile` return a number that is not the quantile.
     *
     * The budget being a boundary is what makes the metric answer §9.2's
     * question directly. 15 ms for resolution and 10 ms for authorisation are
     * the figures in the table; interpolating between 0.01 and 0.025 for a
     * budget of 0.015 would give an answer whose error depends on the shape of
     * the distribution inside the bucket.
     */
    public function test_buckets_ascend_and_include_the_budget(): void
    {
        foreach (Sli::all() as $sli) {
            $buckets = $sli->buckets();

            if ($sli->type() !== MetricType::Histogram) {
                $this->assertSame([], $buckets, $sli->value.' is not a histogram');

                continue;
            }

            $this->assertNotSame([], $buckets, $sli->value.' is a histogram with no buckets');

            $previous = 0.0;

            foreach ($buckets as $boundary) {
                $this->assertGreaterThan($previous, $boundary, $sli->value.' buckets must ascend strictly');
                $previous = $boundary;
            }
        }

        $this->assertContains(0.015, Sli::Resolution->buckets(), '§9.2: resolution p95 under 15ms');
        $this->assertContains(0.01, Sli::Authorisation->buckets(), '§9.2: authorisation p95 under 10ms');
    }

    /**
     * 🛑 A gauge is never recorded at event time.
     *
     * {@see Sli::recordedAtEventTime()} decides which half of the endpoint
     * answers an SLI, and the one combination that cannot work is a gauge the
     * store is expected to hold: nothing would ever write it, so the series
     * would be permanently absent and the endpoint would look like it was
     * working.
     *
     * The converse IS permitted and is asserted the other way round:
     * `certificate_issuance` is a counter read at scrape time, because the row
     * per attempt already exists and no §20.3 class purges it.
     */
    public function test_no_gauge_is_expected_from_the_event_time_store(): void
    {
        foreach (Sli::all() as $sli) {
            if ($sli->type() === MetricType::Gauge) {
                $this->assertFalse(
                    $sli->recordedAtEventTime(),
                    $sli->value.' is a gauge, so nothing writes it between scrapes',
                );
            }
        }

        $this->assertFalse(
            Sli::CertificateIssuance->recordedAtEventTime(),
            'read from certificate_issuance_attempts, which is durable and small',
        );
        $this->assertTrue(
            Sli::BuildDuration->recordedAtEventTime(),
            'builds is not small, so a cumulative histogram over it would scan on every scrape',
        );
    }

    /** Every SLI explains itself to whoever is reading a graph at 3am. */
    public function test_every_sli_has_help_text(): void
    {
        foreach (Sli::all() as $sli) {
            $help = $sli->help();

            $this->assertNotSame('', $help, $sli->value.' has no help text');
            $this->assertStringNotContainsString("\n", $help, 'a newline ends the HELP line early');
        }
    }
}
