<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Operations;

use App\Operations\MaintenanceMode;
use App\Operations\MaintenanceWindow;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Config;
use Tests\TestCase;

/**
 * §10.9's two scheduled jobs, and the difference between them.
 *
 * One must run on every installation whether anyone asked or not, because a
 * horizon that is not topped up becomes an outage. The other must run on NO
 * installation until an operator nominates a window, because it blocks writes.
 * Both claims are about the schedule rather than about the commands, so they
 * are asserted against the schedule.
 */
final class MaintenanceScheduleTest extends TestCase
{
    private function eventFor(string $command): Event
    {
        /** @var Schedule $schedule */
        $schedule = $this->app->make(Schedule::class);

        foreach ($schedule->events() as $event) {
            if (str_contains((string) $event->command, $command)) {
                return $event;
            }
        }

        $this->fail($command.' is not scheduled at all.');
    }

    /**
     * 🛑 §10.9 calls a missing partition "a classic self-host outage", so the
     * job that prevents it is scheduled unconditionally.
     *
     * The same shape as the mandatory purge in `RetentionArchitectureTest`, and
     * for the same reason: a job behind a flag is a job that is off on the
     * installations that most need it, and the symptom arrives months after the
     * decision not to enable it.
     */
    public function test_the_partition_job_is_scheduled_unconditionally(): void
    {
        $event = $this->eventFor('docup:partitions:maintain');

        $this->assertSame('40 2 * * *', $event->expression);
        $this->assertSame('UTC', $event->timezone);
        $this->assertTrue(
            $event->filtersPass($this->app),
            'the partition job must not be behind a condition: it is a no-op on a healthy installation',
        );
    }

    /**
     * 🛑 And the reclaim is the exact opposite: scheduled, and refused until a
     * window exists.
     *
     * This is the requirement earlier phases declined to build, on the grounds
     * that an application choosing its own window would choose it wrong. The
     * entry exists so `schedule:list` can be read, and does nothing at all
     * until the operator has said when.
     */
    public function test_the_locking_reclaim_does_not_run_without_a_window(): void
    {
        Config::set('docup.operations.maintenance_window', null);

        $event = $this->eventFor('docup:search-retention --optimize');

        $this->assertFalse(
            $event->filtersPass($this->app),
            'OPTIMIZE TABLE locks a hot table; with no window declared it must not run, ever',
        );
    }

    public function test_the_locking_reclaim_runs_when_the_dashboard_is_already_down(): void
    {
        Config::set('docup.operations.maintenance_window', null);

        $event = $this->eventFor('docup:search-retention --optimize');
        $mode = $this->app->make(MaintenanceMode::class);

        try {
            $mode->enable('a test');

            $this->assertTrue(
                $event->filtersPass($this->app),
                'maintenance mode is a window: writes are not being served anyway',
            );
        } finally {
            $mode->disable();
        }
    }

    /**
     * 🛑 The nightly sweep is NOT the reclaim, and must stay unconditional.
     *
     * §8.16.11's batched deletes take no lock worth mentioning and they are
     * what keeps the table from growing without bound. If the window guard ever
     * leaked onto this entry, an installation with no window would stop
     * sweeping as well as stop reclaiming — and nothing in the output would say
     * so, because the reclaim figure it reports is the thing that would go
     * missing.
     */
    public function test_the_nightly_sweep_is_not_behind_the_window(): void
    {
        Config::set('docup.operations.maintenance_window', null);

        /** @var Schedule $schedule */
        $schedule = $this->app->make(Schedule::class);

        $sweep = null;

        foreach ($schedule->events() as $event) {
            // The sweep and the reclaim differ only by the flag, so the match
            // is on the whole tail rather than on a substring either shares.
            if (str_ends_with((string) $event->command, 'docup:search-retention')) {
                $sweep = $event;
            }
        }

        $this->assertNotNull($sweep, 'the unconditional sweep must still be scheduled in its own right');
        $this->assertTrue($sweep->filtersPass($this->app));
        $this->assertSame('40 3 * * *', $sweep->expression);
    }

    public function test_the_reclaim_follows_the_declared_window(): void
    {
        /*
         * The day and time come from configuration at boot, so this asserts the
         * wiring rather than the clock: a window on Wednesday must not leave a
         * Sunday expression behind.
         */
        Config::set('docup.operations.maintenance_window', 'wed 23:15');

        $window = $this->app->make(MaintenanceWindow::class);

        $this->assertSame(3, $window->dayOfWeek());
        $this->assertSame('23:15', $window->startsAt());

        /*
         * And the schedule itself, rebuilt from routes/console.php with the
         * window declared: reading the window object passed with a
         * hard-coded Sunday in the schedule (RM-770, B60-6).
         */
        $schedule = new Schedule('UTC');
        $this->app->instance(Schedule::class, $schedule);
        // The facade holds the schedule it resolved at boot.
        \Illuminate\Support\Facades\Schedule::clearResolvedInstances();
        require base_path('routes/console.php');

        $reclaim = $this->eventFor('docup:search-retention --optimize');

        $this->assertSame('15 23 * * 3', $reclaim->expression);

        try {
            CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-23 23:20:00', 'UTC'));
            $this->assertTrue($reclaim->filtersPass($this->app), 'inside the declared window, the reclaim runs');

            CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-23 21:00:00', 'UTC'));
            $this->assertFalse($reclaim->filtersPass($this->app), 'outside it, it does not');
        } finally {
            CarbonImmutable::setTestNow();
        }
    }
}
