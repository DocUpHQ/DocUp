<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Doctor\Checks;

use App\Console\Doctor\DoctorCheck;
use App\Console\Doctor\DoctorReport;
use App\Operations\MaintenanceWindow;

/**
 * §10.9's locking reclaim work, and whether anything may run it.
 *
 * 🛑 A finding rather than a failure. An installation with no declared
 * window is not broken; it is one whose `search_documents` free space grows
 * to §8.16.11's measured 28% and stays there, and whose partition repair
 * waits for a human if it is ever needed. That is a defensible posture for
 * an operator who would rather schedule nothing they have not watched, and
 * an indefensible one to be in without knowing. So it is said out loud.
 */
final class MaintenanceWindowCheck implements DoctorCheck
{
    public function run(DoctorReport $report): void
    {
        $window = app()->make(MaintenanceWindow::class);

        if ($window->declared() === null) {
            $report->warn(
                'Maintenance window',
                $window->describe().'; set DOCUP_MAINTENANCE_WINDOW (e.g. "sun 04:00") to schedule it',
                'SPEC 10.9',
            );

            return;
        }

        $report->pass('Maintenance window', $window->describe(), 'SPEC 10.9');
    }
}
