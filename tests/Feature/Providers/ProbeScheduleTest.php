<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Providers;

use App\Console\Doctor\Checks\SignInMethodsCheck;
use App\Console\Doctor\DoctorReport;
use App\Support\Uuid;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * §8.12.19 (RM-500): the sign-in probe runs on a clock, and doctor says when
 * it has marked a method degraded. Before, only a button ran it, so a
 * provider that went down never became `degraded` and nobody was told.
 */
final class ProbeScheduleTest extends TestCase
{
    use DatabaseTransactions;

    public function test_the_probe_runs_every_five_minutes_on_one_server(): void
    {
        $events = array_values(array_filter(
            app(Schedule::class)->events(),
            static fn (Event $event): bool => str_contains((string) $event->command, 'docup:auth:probe'),
        ));

        $this->assertCount(1, $events);
        $this->assertSame('*/5 * * * *', $events[0]->expression);
        $this->assertTrue($events[0]->onOneServer);
        $this->assertTrue($events[0]->withoutOverlapping);
    }

    public function test_doctor_warns_while_a_sign_in_method_is_degraded(): void
    {
        $report = new DoctorReport;
        app(SignInMethodsCheck::class)->run($report);
        $this->assertSame('pass', $report->results()[0]['status'], 'the control: nothing degraded');

        DB::table('auth_provider_bindings')->insert([
            'id' => Uuid::toBytes(Uuid::v7()),
            'scope_type' => 'installation',
            'type' => 'portal_session',
            'name' => 'Acme sign-in',
            'state' => 'degraded',
            'config' => '{}',
            'epoch' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $report = new DoctorReport;
        app(SignInMethodsCheck::class)->run($report);
        $row = $report->results()[0];
        $this->assertSame('warn', $row['status']);
        $this->assertStringContainsString('Acme sign-in', $row['detail']);
    }
}
