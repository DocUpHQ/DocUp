<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Metrics;

/**
 * Every fail-open catch that reports what it swallowed, by name.
 *
 * 🛑 An enum and not a free string, for the reason {@see MetricStore} gives
 * about its own labels: the values of a label are a cardinality budget, and a
 * budget fixed at compile time cannot be spent by a typo or by an exception
 * message somebody passed as a label. One case per catch, so the `site` label
 * answers "which path degraded" rather than "something did".
 *
 * Adding a site is adding a case. `SwallowedErrorsTest` fails a case that no
 * catch reports, so the vocabulary cannot drift ahead of the code.
 */
enum SwallowSite: string
{
    /** `App\Access\DecisionLog::record()`: §8.22.2's denial trail. */
    case AccessDecisionLog = 'access_decision_log';

    /** `App\Audit\SecurityEvents::record()`: §8.22.2's raw-address record. */
    case SecurityEventLog = 'security_event_log';

    /** `App\Previews\PreviewProgress::announce()`: the lookups before §8.20.5's announcement. */
    case PreviewProgress = 'preview_progress';

    /** `App\Readers\Containment::record()`: §8.12.22's stored verdict. */
    case ContainmentVerdict = 'containment_verdict';

    /**
     * `App\Auth\Providers\ProviderResolver::resolve()`: a driver that threw,
     * answered as §8.12.19's degraded binding (RM-238).
     */
    case ProviderDriverAttempt = 'provider_driver_attempt';

    /**
     * `App\Auth\Providers\Bindings`: a binding's sealed secrets that would
     * not open (a KEK rotated without its predecessor, say), so the binding
     * is degraded. One failure here can degrade every binding at once.
     */
    case BindingSecretsOpen = 'binding_secrets_open';

    /**
     * `App\Search\SectionExtractor::parse()`: a page the HTML5 parser
     * refused, left unindexed. A parser regression would empty search page by
     * page, and this is where that shows.
     */
    case SearchDocumentParse = 'search_document_parse';

    /**
     * `App\Readers\Containment::verdict()`: a stored §8.12.22 verdict that
     * could not be read, reported as `never_run`.
     */
    case ContainmentVerdictRead = 'containment_verdict_read';

    /** `App\Http\Controllers\Health\ReadyController`: one readiness dependency that failed its probe. */
    case ReadinessProbe = 'readiness_probe';

    /**
     * `App\Search\Engines\MysqlFulltextEngine::variable()`: an InnoDB
     * variable that could not be read, so §8.11's specified default was used
     * instead. A permissions problem reads like this.
     */
    case SearchServerVariable = 'search_server_variable';

    /** The same engine's count of InnoDB's default stopword list, defaulted. */
    case SearchDefaultStopwords = 'search_default_stopwords';

    /** The same engine's read of the operator's configured stopword table's name. */
    case SearchStopwordTable = 'search_stopword_table';

    /** The same engine's count of the operator's configured stopword table. */
    case SearchStopwordTableCount = 'search_stopword_table_count';

    /** `App\Http\Controllers\Serving\DocumentController`: §8.17's broken-link record on a 404. */
    case AnalyticsBrokenLink = 'analytics_broken_link';

    /** `App\Http\Controllers\Serving\SearchController`: §8.17's search-query record. */
    case AnalyticsSearchQuery = 'analytics_search_query';

    /** `App\Mcp\AgentUsage`: §8.24.14's hourly usage rollup. */
    case AgentUsage = 'agent_usage';

    /** `App\Mcp\AgentUsage`: §8.17.5's record of an agent's search. */
    case AnalyticsAgentSearch = 'analytics_agent_search';

    /** {@see PulledGauges::collect()}: one scrape-time gauge query. */
    case PulledGauge = 'pulled_gauge';

    /** {@see MetricStore}'s own writes. */
    case MetricStoreWrite = 'metric_store_write';

    /** {@see MetricStore}'s own reads. */
    case MetricStoreRead = 'metric_store_read';

    /** A search the default engine's database refused, answered as "search is unavailable" (RM-795, B27-15). */
    case SearchQueryRefused = 'search_query_refused';

    /**
     * Whether the failure is counted in {@see MetricStore}, for `/metrics`.
     *
     * 🛑 Not for the store's own two sites: the store that just failed is the
     * one the count would be written to, and a write that cannot succeed is a
     * second failure in the same instant rather than a count. They are
     * published another way — a read that fails is a
     * `docup_metrics_collection_errors` on the scrape it broke, and a write
     * that fails is the log line, which needs neither Valkey nor MySQL.
     *
     * Not for a pulled gauge either: that is already a collection error on the
     * scrape that met it, and counting it twice would make one broken query
     * look like two.
     */
    public function counted(): bool
    {
        return match ($this) {
            self::MetricStoreWrite, self::MetricStoreRead, self::PulledGauge => false,
            default => true,
        };
    }
}
