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

    /** {@see PulledGauges::collect()}: one scrape-time gauge query. */
    case PulledGauge = 'pulled_gauge';

    /** {@see MetricStore}'s own writes. */
    case MetricStoreWrite = 'metric_store_write';

    /** {@see MetricStore}'s own reads. */
    case MetricStoreRead = 'metric_store_read';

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
