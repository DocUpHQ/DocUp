<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Doctor\Checks;

use App\Console\Doctor\DoctorCheck;
use App\Console\Doctor\DoctorReport;

/** 🛑 A weak framework default, not a DocUp one - which is why it is checked. */
final class ArgonCheck implements DoctorCheck
{
    public function run(DoctorReport $report): void
    {
        $memory = (int) config('hashing.argon.memory');

        if ($memory < 19456) {
            $report->fail(
                'Password hashing',
                "Argon2id memory is {$memory} KiB, below the OWASP floor of 19456 KiB. Laravel's "
                .'own default is 1024, so this is a configuration that must be set, not inherited.',
                'SPEC 8.12.16',
            );

            return;
        }

        $report->pass('Password hashing', "Argon2id m={$memory} KiB, t=".(int) config('hashing.argon.time'), 'SPEC 8.12.16');
    }
}
