<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Doctor\Checks;

use App\Auth\Providers\DriverRegistry;
use App\Console\Doctor\DoctorCheck;
use App\Console\Doctor\DoctorReport;

/**
 * §8.12.2's installable drivers (RM-133): which were admitted, and which
 * the registry refused and why. A refused driver is otherwise silent — it
 * simply does not exist — and the operator who installed it would find
 * out from a reader who cannot sign in.
 */
final class ThirdPartyDriversCheck implements DoctorCheck
{
    public function run(DoctorReport $report): void
    {
        $problems = DriverRegistry::thirdPartyProblems();
        $admitted = DriverRegistry::thirdPartyTypes();

        if ($problems !== []) {
            $report->warn('Third-party drivers', 'refused: '.implode('; ', $problems), 'SPEC 8.12.2');

            return;
        }

        if ($admitted === []) {
            // Reported either way, so the number of checks `doctor` prints —
            // which the README states and FirstRunTest asserts — does not
            // depend on what a test or an installation happens to register.
            $report->pass('Third-party drivers', 'none registered: only the shipped drivers are in use.', 'SPEC 8.12.2');

            return;
        }

        $report->pass(
            'Third-party drivers',
            'admitted: '.implode(', ', $admitted).'. Each is off until DOCUP_PERMITTED_AUTH_TYPES names it.',
            'SPEC 8.12.2',
        );
    }
}
