<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Commands;

use App\Builds\LostBuilds;
use Illuminate\Console\Command;

/** Settle the builds whose worker was killed, so their versions can be built again (§10.3, RM-453). */
final class SettleLostBuildsCommand extends Command
{
    protected $signature = 'docup:builds:settle-lost';

    protected $description = 'Fail the builds whose worker is gone, so that their versions can be built again.';

    /** Run once; the scheduler does so every minute. */
    public function handle(LostBuilds $lost): int
    {
        $settled = $lost->settleAll();

        if ($settled > 0) {
            $this->warn($settled.' build(s) had lost their worker and are now marked failed (infra.runner_lost).');
        } else {
            $this->info('No build has lost its worker.');
        }

        return self::SUCCESS;
    }
}
