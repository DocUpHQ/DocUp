<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Doctor\Checks;

use App\Console\Doctor\DoctorCheck;
use App\Console\Doctor\DoctorReport;
use App\Operations\DevelopmentServices;

/**
 * The doctor's "Development services" check (SPEC 8.1.3).
 */
final class DevelopmentServicesCheck implements DoctorCheck
{
    /** @param DevelopmentServices $services the probe the boot refusal also uses (RM-36) */
    public function __construct(private DevelopmentServices $services) {}

    public function run(DoctorReport $report): void
    {
        if (! app()->environment('production')) {
            $report->pass('Development services', 'not a production environment; MailPit and phpMyAdmin are expected', 'SPEC 8.1.3');

            return;
        }

        $reachable = $this->services->reachable();

        if ($reachable !== []) {
            $report->fail(
                'Development services',
                'reachable in production: '.implode(', ', $reachable)
                .'. These must not exist in a production deployment.',
                'SPEC 8.1.3',
            );

            return;
        }

        $report->pass('Development services', 'not reachable', 'SPEC 8.1.3');
    }
}
