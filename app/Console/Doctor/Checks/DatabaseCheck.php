<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Doctor\Checks;

use App\Console\Doctor\DoctorCheck;
use App\Console\Doctor\DoctorReport;
use Illuminate\Support\Facades\DB;

/**
 * The doctor's "Database version" check (SPEC 11.1).
 */
final class DatabaseCheck implements DoctorCheck
{
    public function run(DoctorReport $report): void
    {
        try {
            $version = (string) DB::scalar('SELECT VERSION()');

            // SPEC 11.1: MySQL 8.4 LTS minimum; 8.0 reached EOL in April 2026.
            if (preg_match('/^(\d+)\.(\d+)/', $version, $m) === 1) {
                $major = (int) $m[1];
                $minor = (int) $m[2];
                $tooOld = $major < 8 || ($major === 8 && $minor < 4);

                if ($tooOld) {
                    $report->fail(
                        'Database version',
                        "MySQL {$version} is below the 8.4 LTS floor; 8.0 reached end of life in April 2026.",
                        'SPEC 11.1',
                    );
                } else {
                    $report->pass('Database version', "MySQL {$version}", 'SPEC 11.1');
                }
            }

        } catch (\Throwable $e) {
            $report->fail('Database', $e->getMessage(), 'SPEC 11.1');
        }
    }
}
