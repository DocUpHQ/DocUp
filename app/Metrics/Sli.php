<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Metrics;

/**
 * 🛑 §15.1's named SLI list, named once.
 *
 * > "A Prometheus `/metrics` endpoint with a named SLI list: resolution p95,
 * > authorisation p95, publish lag, queue wait by organisation, build duration
 * > by failure class, certificate issuance success rate, search index lag, 404
 * > rate, penalty-box trips."
 *
 * Nine SLIs, and this enum is the only place they are listed. The exposition
 * iterates it, the operator documentation is generated from it, and
 * `ExpositionTest::test_every_sli_is_declared_on_an_empty_installation()`
 * asserts every case appears in a scrape — so an SLI cannot be
 * half-added. A list repeated in three files is a list that disagrees with
 * itself by the third change that touches it; §10.9's partition horizon
 * was written down three times and drifted by a month.
 *
 * ## 🛑 Why no percentile is computed here
 *
 * §15.1 asks for "resolution p95", and this endpoint exposes **histogram
 * buckets** rather than a number labelled p95. That is not a shortfall, it is
 * how Prometheus works: `histogram_quantile(0.95, rate(...[5m]))` computes the
 * quantile over whatever window the operator asks for, from series that are
 * aggregatable across instances. A p95 computed in PHP would be a p95 over an
 * arbitrary window, un-aggregatable, and wrong the moment a second replica
 * exists (§15.5). The buckets are chosen so that the bucket boundary at §9.2's
 * budget is exact — 15 ms for resolution, 10 ms for authorisation — which makes
 * "are we inside budget" a single bucket ratio rather than an interpolation.
 *
 * ## Counters and histograms are written where the event happens; gauges are
 * read at scrape time
 *
 * That one rule decides every case below. A counter has history to accumulate,
 * so something must add to it at the moment of the event — and nothing can
 * reconstruct the history later. A gauge is a reading of the present, so
 * querying it on demand is not merely acceptable but strictly better: it
 * survives a Valkey flush and costs nothing until somebody scrapes.
 *
 * The one case the rule does not settle on its own is
 * {@see self::CertificateIssuance}: `certificate_issuance_attempts` already
 * holds one durable row per attempt and no retention class purges it (§20.3),
 * so the counter can be read from SQL instead of maintained twice. The reason
 * it is safe there and not for builds is table size, which is stated on the
 * case itself.
 */
enum Sli: string
{
    /** §9.2's 15 ms budget: the whole §7.3 grammar, snapshot load included. */
    case Resolution = 'resolution';

    /** §9.2's 10 ms budget: one `EffectiveAccess` decision on the live path. */
    case Authorisation = 'authorisation';

    /** Built, valid, and not yet what readers get. */
    case PublishLag = 'publish_lag';

    /** §15.1 asks for it by organisation, so the label is not optional. */
    case QueueWait = 'queue_wait';

    /** By failure class, because "builds are slow" and "builds time out" differ. */
    case BuildDuration = 'build_duration';

    /** §8.10's issuance, which fails in ways the certificate table cannot show. */
    case CertificateIssuance = 'certificate_issuance';

    /** §8.12.21's disabled-not-stale condition, counted across projects. */
    case SearchIndexLag = 'search_index_lag';

    /** §8.11.8's flood signal. A rate needs a counter, not a ratio. */
    case NotFound = 'not_found';

    /** §8.11.8's limiter actually firing, which is the interesting half. */
    case PenaltyBoxTrips = 'penalty_box_trips';

    /** §8.24.18: MCP requests by method, tool and outcome. */
    case McpRequests = 'mcp_requests';

    /** §8.24.18: MCP request latency, against §9.2's MCP budgets. */
    case McpDuration = 'mcp_duration';

    /** §8.24.18: tokens the authorization server issued and refused. */
    case AgentTokens = 'agent_tokens';

    /** §8.24.18: requests a named limiter refused (§9.3.5). */
    case LimiterHits = 'limiter_hits';

    /** The exposed metric name, `docup_`-prefixed per Prometheus convention. */
    public function metric(): string
    {
        return 'docup_'.match ($this) {
            self::Resolution => 'resolution_duration_seconds',
            self::Authorisation => 'authorisation_duration_seconds',
            self::PublishLag => 'publish_lag_seconds',
            self::QueueWait => 'queue_wait_seconds',
            self::BuildDuration => 'build_duration_seconds',
            self::CertificateIssuance => 'certificate_issuance_attempts_total',
            self::SearchIndexLag => 'search_index_lagging_projects',
            self::NotFound => 'not_found_total',
            self::PenaltyBoxTrips => 'penalty_box_trips_total',
            self::McpRequests => 'mcp_requests_total',
            self::McpDuration => 'mcp_request_duration_seconds',
            self::AgentTokens => 'oauth_tokens_total',
            self::LimiterHits => 'limiter_hits_total',
        };
    }

    /** How the SLI is exposed: a histogram, a counter or a gauge. */
    public function type(): MetricType
    {
        return match ($this) {
            self::Resolution, self::Authorisation, self::BuildDuration, self::McpDuration => MetricType::Histogram,
            self::CertificateIssuance, self::NotFound, self::PenaltyBoxTrips, self::McpRequests, self::AgentTokens, self::LimiterHits => MetricType::Counter,
            self::PublishLag, self::QueueWait, self::SearchIndexLag => MetricType::Gauge,
        };
    }

    /**
     * Whether this SLI is accumulated as events happen, or read on demand.
     *
     * The inverse of {@see self::type()} being a gauge, today — but stated as
     * its own question because the two are not the same question, and
     * {@see self::CertificateIssuance} is a counter that is nonetheless read at
     * scrape time.
     */
    public function recordedAtEventTime(): bool
    {
        return match ($this) {
            self::Resolution,
            self::Authorisation,
            self::BuildDuration,
            self::NotFound,
            self::PenaltyBoxTrips,
            self::McpRequests,
            self::McpDuration,
            self::AgentTokens,
            self::LimiterHits => true,
            self::PublishLag,
            self::QueueWait,
            self::CertificateIssuance,
            self::SearchIndexLag => false,
        };
    }

    /**
     * The `# HELP` line. One sentence, for whoever is reading a graph at 3am
     * and does not have the specification open.
     */
    public function help(): string
    {
        return match ($this) {
            self::Resolution => 'Time to resolve a URL to a file through the §7.3 grammar, snapshot load included (§9.2 budget: p95 under 15ms)',
            self::Authorisation => 'Time for one EffectiveAccess decision on the live reader path, simulations excluded (§9.2 budget: p95 under 10ms)',
            self::PublishLag => 'Age of the oldest build that succeeded without becoming what readers get (§8.8.4)',
            self::QueueWait => 'Age of the oldest queued build, by organisation; absent when that organisation has nothing queued',
            self::BuildDuration => 'Wall-clock build duration by §8.5 failure class; the class is "none" for a build that succeeded',
            self::CertificateIssuance => 'Certificate issuance attempts by source and outcome; the success rate is the ratio (§8.10)',
            self::SearchIndexLag => 'Projects whose search index predates their policy generation, so search is disabled rather than stale (§8.12.21)',
            self::NotFound => '404 responses served from a documentation host (§8.11.8)',
            self::PenaltyBoxTrips => 'Sources crossing into a penalty, not requests refused while already in one (§8.11.8)',
            self::McpRequests => 'MCP requests by method, tool and outcome; refusals before a method is read count as method "none" (§8.24.18)',
            self::McpDuration => 'Time to answer one MCP request by the tool it called, refusals included (§9.2 budgets: fetch p95 under 50ms, search within the search budget plus 20ms)',
            self::AgentTokens => 'Access tokens for AI agents, by grant type and whether one was issued or refused (§8.24.18)',
            self::LimiterHits => 'Requests refused with 429, by the limiter that refused them (§9.3.5, §8.24.18)',
        };
    }

    /**
     * Histogram bucket boundaries, in the metric's own unit.
     *
     * 🛑 §9.2's budget is a boundary in every list, exactly. `le="0.015"` for
     * resolution is then the answer to "what proportion is inside budget", with
     * no interpolation and no argument about which bucket the budget falls in.
     *
     * @return list<float> ascending; `+Inf` is added by the exposition
     */
    public function buckets(): array
    {
        return match ($this) {
            /* 15 ms is §9.2's budget. The tail runs to a second because a
             * resolution that takes longer than that is a story, not a number,
             * and a bucket it lands in is how anybody learns it happened. */
            self::Resolution => [0.001, 0.0025, 0.005, 0.01, 0.015, 0.025, 0.05, 0.1, 0.25, 0.5, 1.0],
            /* 10 ms is §9.2's, and the lower boundaries are finer because a
             * warm-cache decision should be hundreds of microseconds: a
             * histogram whose first bucket catches everything measures nothing. */
            self::Authorisation => [0.0005, 0.001, 0.0025, 0.005, 0.01, 0.025, 0.05, 0.1, 0.25],
            /* Minutes, not milliseconds. §8.5's budget is a timeout, so the
             * top boundary is near it and the shape below it is what tells an
             * operator whether builds are drifting towards one. */
            self::BuildDuration => [1.0, 5.0, 15.0, 30.0, 60.0, 120.0, 300.0, 600.0, 1800.0, 3600.0],
            /* §9.2's MCP fetch budget (50 ms) and search budget (200 + 20 ms)
             * are both boundaries, so each is read off a bucket directly. */
            self::McpDuration => [0.005, 0.01, 0.025, 0.05, 0.1, 0.22, 0.5, 1.0, 2.5],
            default => [],
        };
    }

    /** @return list<self> */
    public static function all(): array
    {
        return self::cases();
    }
}
