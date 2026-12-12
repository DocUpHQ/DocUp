<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Doctor\Checks;

use App\Console\Doctor\DoctorCheck;
use App\Console\Doctor\DoctorReport;
use App\Features\Exceptions\FeatureRegistryInvalid;
use App\Features\Features;

/**
 * 🛑 §8.22.10's invariant, reported rather than only thrown.
 *
 * "No security control sits behind a flag that defaults open." `Features`
 * throws on an unsound declaration at resolution, and
 * `FeatureRegistryTest` fails CI on one, so reaching production needs both
 * to be bypassed. This is the third place, and it is the one an operator
 * reads: a `doctor` run at a deploy says the registry is sound before
 * anything asks it for a flag.
 *
 * A FAILURE, not a warning. Every other finding here describes an
 * installation that works and could work better; this one describes a
 * declaration that makes a privacy control absent by default.
 */
final class FeatureFlagsCheck implements DoctorCheck
{
    public function run(DoctorReport $report): void
    {
        $features = app(Features::class);

        try {
            $features->assertRegistryIsSound();
        } catch (FeatureRegistryInvalid $invalid) {
            $report->fail('Feature flag registry', $invalid->getMessage(), 'SPEC 8.22.10');

            return;
        }

        $rows = $features->rows();

        $overrides = array_sum(array_column($rows, 'overrides'));

        $report->pass(
            'Feature flag registry',
            count($rows).' flags declared, none defaulting open, '.$overrides.' scope override(s)',
            'SPEC 8.22.10',
        );
    }
}
