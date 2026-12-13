<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Metrics;

use App\Builds\BuildGovernor;
use App\Models\Build;

/**
 * One observation of §15.1's "build duration by failure class".
 *
 * A collaborator rather than a private method on `BuildPipeline`, for the same
 * reason {@see BuildGovernor} is one and standing beside it in the
 * same `finally`: the pipeline is two and a half thousand lines, and a rule
 * about which builds count is a rule somebody needs to be able to read and test
 * without running one.
 *
 * ## Why at event time rather than from the `builds` table
 *
 * {@see Sli} states the rule. A cumulative histogram read from SQL would be
 * `COUNT(*) … WHERE duration <= le` over every build ever created, per failure
 * class, on Prometheus's cadence rather than DocUp's. One cache write when a
 * build finishes — minutes apart, not per request — costs less and cannot
 * become a background load nobody can account for.
 */
final readonly class BuildDurations
{
    /** @param  MetricStore  $store  the counters kept between scrapes (§15.1) */
    public function __construct(private MetricStore $store = new MetricStore) {}

    /**
     * Record this build, if it has a duration to record.
     *
     * 🛑 `failure_class` is `none` for a build that did not fail, including
     * `success_unpublished` — which §8.8.4 is explicit is not a failure. A build
     * that lost the compare-and-swap took exactly as long as one that won it,
     * and giving it its own class would split the baseline over a distinction
     * that has nothing to do with duration.
     */
    public function record(Build $build): void
    {
        $startedAt = $build->started_at;
        $finishedAt = $build->finished_at;

        if ($startedAt === null || $finishedAt === null) {
            /*
             * 🛑 A build with no `started_at` never ran: §8.5.17's admission
             * refused it, or §8.1.7's gate did. It has no duration, and
             * inventing a zero would pull the histogram's mass into the first
             * bucket every time something was rejected — making a product that
             * refuses every build look like a product that builds instantly.
             */
            return;
        }

        $seconds = (float) $finishedAt->getTimestamp() - (float) $startedAt->getTimestamp();

        if ($seconds < 0.0) {
            /*
             * 🛑 A negative duration means the clock stepped backwards
             * mid-build, which §15.4 makes a real possibility rather than a
             * hypothetical: NTP is a requirement there precisely because
             * nothing else in the product tolerates skew. Discarded rather than
             * clamped to zero, because a zero reads as an instant build and
             * would be indistinguishable from one.
             */
            return;
        }

        $this->store->observe(
            Sli::BuildDuration,
            $seconds,
            ['failure_class' => $build->failure_class ?? 'none'],
        );
    }
}
