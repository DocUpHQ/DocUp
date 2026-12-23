<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Operations;

use App\Console\ScheduleLocks;
use Illuminate\Console\Scheduling\Schedule;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

/**
 * 🛑 RM-632 (§8.22.6): a scheduled task's overlap lock expires before the
 * task is next due, so a lock left by a killed scheduler costs at most one
 * run. Every lock lived 24 hours, and a killed run skipped the task for a day.
 */
final class ScheduleLocksTest extends TestCase
{
    public function test_every_overlap_lock_expires_before_the_task_is_next_due(): void
    {
        $checked = 0;

        foreach (app(Schedule::class)->events() as $event) {
            if (! $event->withoutOverlapping) {
                continue;
            }

            $checked++;
            $ceiling = match (true) {
                $event->expression === '* * * * *' => ScheduleLocks::LOCK_MINUTE_TICK,
                str_starts_with($event->expression, '*/5 ') => ScheduleLocks::LOCK_FIVE_MINUTE_TICK,
                (bool) preg_match('/^\d+ \* \* \* \*$/', $event->expression) => ScheduleLocks::LOCK_HOURLY,
                default => ScheduleLocks::LOCK_DAILY,
            };

            $this->assertLessThanOrEqual(
                $ceiling,
                $event->expiresAt,
                "[{$event->command}] ({$event->expression}) holds its lock for {$event->expiresAt} minutes",
            );
        }

        $this->assertGreaterThan(20, $checked, 'the walk found almost no locked tasks, so it measured nothing');
    }

    /** And the scheduler is given time to finish a task before Docker kills it. */
    public function test_the_scheduler_is_stopped_with_a_grace_period(): void
    {
        $compose = (array) Yaml::parseFile(base_path('compose.yaml'), Yaml::PARSE_CUSTOM_TAGS);

        $this->assertSame('2m', $compose['services']['scheduler']['stop_grace_period'] ?? null);
    }
}
