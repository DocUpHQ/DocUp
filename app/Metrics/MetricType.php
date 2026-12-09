<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Metrics;

/**
 * The three Prometheus metric types this endpoint emits.
 *
 * Summaries are deliberately absent. A summary carries pre-computed quantiles
 * that cannot be aggregated across instances or re-windowed, which is the one
 * property §15.5's multi-replica future needs — and §15.1 asks for p95, not for
 * a p95. {@see Sli} says more about that choice.
 */
enum MetricType: string
{
    case Counter = 'counter';
    case Gauge = 'gauge';
    case Histogram = 'histogram';
}
