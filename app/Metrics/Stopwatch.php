<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Metrics;

use App\Http\Middleware\RecordServingMetrics;

/**
 * 🛑 The two §9.2 latencies, accumulated in memory and flushed after the
 * response.
 *
 * {@see MetricStore} writes to Valkey, and a Valkey round trip on the serving
 * path would be charged to the very budget it is measuring — §9.2 allows 15 ms
 * for resolution, and spending a slice of that on the instrument is both a
 * distortion and a cost. So the hot path records into this object, which is an
 * array and an addition, and
 * {@see RecordServingMetrics} flushes it from
 * `terminate()`, after the response has been handed to the client.
 *
 * ## Why an accumulator rather than a timer
 *
 * One request runs the grammar in several pieces — the snapshot load, the route
 * walk, the mount match, the file lookup — and §9.2's budget is for the whole
 * of it. A start/stop timer would have to be threaded through every piece and
 * would measure the gaps between them as well. Each caller instead measures its
 * own span with `hrtime()` and adds it here, so the total is the sum of the
 * work and nothing else.
 *
 * ## Registered as a singleton, which is request-scoped by binding shape
 *
 * In php-fpm the container is built per request, so a singleton here lives
 * exactly as long as the request does and no reset is needed. 🛑 Under Octane
 * (§11.3's optional profile) a singleton outlives the request, which would
 * carry one request's measurements into the next: {@see self::flush()} empties
 * the accumulator as it reads it, so the lifetime of the binding stops
 * mattering. That is why it drains rather than merely returning.
 */
final class Stopwatch
{
    /** @var array<string, array{seconds: float, observations: int}> */
    private array $spans = [];

    /**
     * Add one measured span.
     *
     * @param  float  $seconds  the elapsed time of this piece of work; derive
     *                          it from `hrtime(true)` rather than `microtime()`,
     *                          which is wall-clock and moves when NTP steps
     *                          (§15.4)
     */
    public function record(Sli $sli, float $seconds): void
    {
        $key = $sli->value;

        $this->spans[$key] ??= ['seconds' => 0.0, 'observations' => 0];
        $this->spans[$key]['seconds'] += $seconds;
        $this->spans[$key]['observations']++;
    }

    /** Whether anything was measured, so the flush can do nothing cheaply. */
    public function isEmpty(): bool
    {
        return $this->spans === [];
    }

    /**
     * Read and empty.
     *
     * 🛑 One observation per SLI per request, holding the request's **total**
     * for that SLI — not one per span. A request that ran four pieces of
     * resolution took one resolution, and recording four would move the
     * histogram's mass towards the small end by counting the parts as wholes.
     * §9.2's budget is per request, so the observation is per request.
     *
     * @return array<string, float> SLI value => total seconds
     */
    public function flush(): array
    {
        $totals = [];

        foreach ($this->spans as $key => $span) {
            $totals[$key] = $span['seconds'];
        }

        $this->spans = [];

        return $totals;
    }

    /**
     * How many spans made up an SLI's total, for tests and for `doctor`.
     *
     * Not exposed as a metric. It would describe the shape of DocUp's own call
     * graph rather than anything an operator can act on, and §15.1's list is
     * deliberately nine entries long.
     */
    public function observations(Sli $sli): int
    {
        return $this->spans[$sli->value]['observations'] ?? 0;
    }
}
