<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Operations;

use App\Operations\MaintenanceMode;
use App\Operations\MaintenanceWindow;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Config;
use Tests\TestCase;

/**
 * §10.9's maintenance window: the operator's answer to "when may you lock?".
 *
 * 🛑 The default matters more than the parsing. §10.9 marks the scheduled
 * `OPTIMIZE TABLE` required, and the reason it went unbuilt for thirty-five
 * phases is that scheduling it meant choosing a window on the operator's
 * behalf. Unset must therefore mean *nothing runs* — not "runs at a sensible
 * default" — or the objection the earlier phases raised comes true on every
 * installation that never read the release notes.
 */
final class MaintenanceWindowTest extends TestCase
{
    private function window(): MaintenanceWindow
    {
        return $this->app->make(MaintenanceWindow::class);
    }

    public function test_an_undeclared_window_is_never_open(): void
    {
        Config::set('docup.operations.maintenance_window', null);

        $window = $this->window();

        $this->assertNull($window->declared());
        $this->assertFalse($window->open(CarbonImmutable::parse('2026-12-13 04:30', 'UTC')));
        $this->assertStringContainsString('no maintenance window is declared', $window->describe());
    }

    public function test_it_parses_a_declared_window(): void
    {
        Config::set('docup.operations.maintenance_window', 'sun 04:00');

        $declared = $this->window()->declared();

        $this->assertSame(['day' => 0, 'hour' => 4, 'minute' => 0], $declared);
        $this->assertSame('04:00', $this->window()->startsAt());
        $this->assertSame(0, $this->window()->dayOfWeek());
    }

    public function test_it_parses_every_day_name(): void
    {
        foreach (['sun' => 0, 'mon' => 1, 'tue' => 2, 'wed' => 3, 'thu' => 4, 'fri' => 5, 'sat' => 6] as $name => $day) {
            Config::set('docup.operations.maintenance_window', strtoupper($name).' 23:45');

            $this->assertSame(
                ['day' => $day, 'hour' => 23, 'minute' => 45],
                $this->window()->declared(),
                $name.' should parse, in any case',
            );
        }
    }

    /**
     * 🛑 Unparseable is treated as unset, and the config comment says why: a
     * window that silently started at midnight on a day nobody chose is worse
     * than none, because the operator believes they have chosen.
     */
    public function test_an_unparseable_window_is_treated_as_unset(): void
    {
        foreach (['', '   ', 'sunday 04:00', 'xyz 04:00', 'sun 4', 'sun 25:00', 'sun 04:61', 'sun'] as $bad) {
            Config::set('docup.operations.maintenance_window', $bad);

            $this->assertNull(
                $this->window()->declared(),
                var_export($bad, true).' is not a window and must not be read as one',
            );
            $this->assertFalse($this->window()->open(CarbonImmutable::parse('2026-12-13 00:01', 'UTC')));
        }
    }

    public function test_the_window_is_open_inside_it_and_shut_outside(): void
    {
        Config::set('docup.operations.maintenance_window', 'sun 04:00');
        Config::set('docup.operations.maintenance_window_minutes', 120);

        // 2026-12-13 is a Sunday.
        $window = $this->window();

        $this->assertTrue($window->open(CarbonImmutable::parse('2026-12-13 04:00', 'UTC')), 'the first minute is inside');
        $this->assertTrue($window->open(CarbonImmutable::parse('2026-12-13 05:59', 'UTC')));
        $this->assertFalse($window->open(CarbonImmutable::parse('2026-12-13 03:59', 'UTC')));
        $this->assertFalse(
            $window->open(CarbonImmutable::parse('2026-12-13 06:00', 'UTC')),
            'the end is exclusive, so a 120-minute window from 04:00 is shut at 06:00',
        );
        $this->assertFalse($window->open(CarbonImmutable::parse('2026-12-14 04:30', 'UTC')), 'Monday is not Sunday');
    }

    /**
     * 🛑 A window that starts late on Saturday is open after midnight. It was
     * measured in the week that had just begun, and read as shut (RM-804,
     * B31-6, B60-7).
     */
    public function test_a_window_across_saturday_midnight_is_open_after_it(): void
    {
        Config::set('docup.operations.maintenance_window', 'sat 23:00');
        Config::set('docup.operations.maintenance_window_minutes', 120);

        // 2026-12-19 is a Saturday; 2026-12-20 the Sunday after.
        $window = $this->window();

        $this->assertTrue($window->open(CarbonImmutable::parse('2026-12-19 23:30', 'UTC')));
        $this->assertTrue($window->open(CarbonImmutable::parse('2026-12-20 00:30', 'UTC')), 'shut after midnight');
        $this->assertFalse($window->open(CarbonImmutable::parse('2026-12-20 01:00', 'UTC')));
    }

    public function test_the_duration_is_configurable_and_floored(): void
    {
        Config::set('docup.operations.maintenance_window', 'wed 22:00');
        Config::set('docup.operations.maintenance_window_minutes', 30);

        $this->assertTrue($this->window()->open(CarbonImmutable::parse('2026-12-09 22:29', 'UTC')));
        $this->assertFalse($this->window()->open(CarbonImmutable::parse('2026-12-09 22:30', 'UTC')));

        Config::set('docup.operations.maintenance_window_minutes', 0);
        $this->assertSame(1, $this->window()->minutes(), 'zero would be a window nothing can be inside');

        Config::set('docup.operations.maintenance_window_minutes', 'soon');
        $this->assertSame(
            MaintenanceWindow::DEFAULT_MINUTES,
            $this->window()->minutes(),
            'a non-numeric duration falls back rather than becoming zero',
        );
    }

    /**
     * 🛑 Maintenance mode is a window, whatever day it is.
     *
     * An operator who has taken the dashboard down has already accepted that
     * writes are not being served. Declining to use that authorisation and then
     * reporting in `doctor` that the reclaim never runs would be the product
     * refusing the only permission it was given.
     */
    public function test_maintenance_mode_opens_the_window_regardless_of_the_clock(): void
    {
        Config::set('docup.operations.maintenance_window', null);

        $mode = $this->app->make(MaintenanceMode::class);

        try {
            $mode->enable('a test');

            $this->assertTrue(
                $this->window()->open(CarbonImmutable::parse('2026-12-10 11:00', 'UTC')),
                'a Thursday lunchtime, with no declared window, but the dashboard is already down',
            );
        } finally {
            $mode->disable();
        }

        $this->assertFalse($this->window()->open(CarbonImmutable::parse('2026-12-10 11:00', 'UTC')));
    }

    public function test_a_declared_window_is_described_for_the_operator(): void
    {
        Config::set('docup.operations.maintenance_window', 'sat 02:30');
        Config::set('docup.operations.maintenance_window_minutes', 90);

        $description = $this->window()->describe();

        $this->assertStringContainsString('Sat', $description);
        $this->assertStringContainsString('02:30', $description);
        $this->assertStringContainsString('90', $description);
    }
}
