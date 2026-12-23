<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Doctor\Checks;

use App\Console\Doctor\DoctorCheck;
use App\Console\Doctor\DoctorReport;
use App\Operations\ScheduleHealth;

/**
 * 🛑 §15.1: a scheduler that has stopped, or whose jobs all fail, looks exactly
 * like one with nothing to do (RM-814).
 *
 * Some job runs every minute, so ten minutes without a success is a fault
 * whatever the installation uses.
 */
final readonly class ScheduleCheck implements DoctorCheck
{
    private const string NAME = 'Scheduled jobs';

    private const string REF = 'SPEC 15.1';

    /** Longer than a restart or an upgrade takes. */
    private const int STALE_MINUTES = 10;

    /** One failure can be a database that was restarting. */
    private const int FAILURES_IN_A_ROW = 3;

    /** @param  ScheduleHealth  $health  what the scheduler's runs have left */
    public function __construct(private ScheduleHealth $health) {}

    public function run(DoctorReport $report): void
    {
        $last = $this->health->lastSuccess();
        $failing = $this->health->failing(self::FAILURES_IN_A_ROW);
        $names = implode(', ', array_map(
            static fn (string $command, int $count): string => $command.' ('.$count.' times)',
            array_keys(array_slice($failing, 0, 3)),
            array_slice($failing, 0, 3),
        )).(count($failing) > 3 ? ' and '.(count($failing) - 3).' more' : '');

        if ($last === null && $failing === []) {
            $report->warn(
                self::NAME,
                'none has run yet. Within a minute or two of the start this is normal; after that, the scheduler is not running: `docker compose ps scheduler`',
                self::REF,
            );
        } elseif ($last === null || $last->lt(now()->subMinutes(self::STALE_MINUTES))) {
            $report->fail(
                self::NAME,
                ($last === null ? 'none has succeeded' : 'none has succeeded since '.$last->format('Y-m-d H:i').' UTC')
                .($names === '' ? '' : '; failing: '.$names)
                .'. Read `docker compose logs scheduler`, then restart it',
                self::REF,
            );
        } elseif ($failing !== []) {
            $report->warn(self::NAME, 'failing every time: '.$names.'. Read `docker compose logs scheduler`', self::REF);
        } else {
            $report->pass(self::NAME, 'running; the last one succeeded at '.$last->format('H:i').' UTC', self::REF);
        }
    }
}
