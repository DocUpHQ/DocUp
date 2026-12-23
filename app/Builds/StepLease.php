<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Builds;

use App\Models\BuildStep;

/**
 * The hold a worker keeps on the step it is waiting for (§10.3, RM-453).
 *
 * A step is claimed for a minute. A build takes longer, so the claim is renewed
 * while the worker waits. When it stops being renewed the worker is gone, and
 * {@see LostBuilds} may say so.
 */
final class StepLease
{
    private float $renewed;

    /**
     * @param  StepRecorder  $recorder  whoever claimed the step
     * @param  BuildStep  $step  the step claimed
     */
    public function __construct(
        private readonly StepRecorder $recorder,
        private readonly BuildStep $step,
    ) {
        $this->renewed = microtime(true);
    }

    /**
     * Renew the hold if it is time to.
     *
     * @return bool false when the step is no longer ours, and the work must stop
     */
    public function keep(): bool
    {
        if (microtime(true) - $this->renewed < BuildConfig::positiveInt('lease_renew_seconds', 20)) {
            return true;
        }

        $this->renewed = microtime(true);

        return $this->recorder->renew($this->step);
    }
}
