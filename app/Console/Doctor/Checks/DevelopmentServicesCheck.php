<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Doctor\Checks;

use App\Console\Doctor\DoctorCheck;
use App\Console\Doctor\DoctorReport;

/**
 * The doctor's "Development services" check (SPEC 8.1.3).
 */
final class DevelopmentServicesCheck implements DoctorCheck
{
    public function run(DoctorReport $report): void
    {
        if (! app()->environment('production')) {
            $report->pass('Development services', 'not a production environment; MailPit and phpMyAdmin are expected', 'SPEC 8.1.3');

            return;
        }

        $reachable = [];

        foreach (['mailpit' => 8025, 'phpmyadmin' => 80] as $host => $port) {
            $socket = @fsockopen($host, $port, $errno, $errstr, 0.3);

            if ($socket !== false) {
                fclose($socket);
                $reachable[] = $host;
            }
        }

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
