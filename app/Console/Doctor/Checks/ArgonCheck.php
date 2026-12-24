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

        $time = (int) config('hashing.argon.time');
        $threads = (int) config('hashing.argon.threads');

        /*
         * 🛑 The time cost and the threads too. §8.12.16's floor is
         * m=19456, t=2, p=1, and ARGON_TIME=1 passed this check with the
         * memory at its floor (RM-802, B60-0).
         */
        if ($time < 2 || $threads < 1) {
            $report->fail(
                'Password hashing',
                "Argon2id t={$time}, p={$threads}, below the OWASP floor of t=2, p=1. Set ARGON_TIME and ARGON_THREADS.",
                'SPEC 8.12.16',
            );

            return;
        }

        $report->pass('Password hashing', "Argon2id m={$memory} KiB, t={$time}, p={$threads}", 'SPEC 8.12.16');
    }
}
