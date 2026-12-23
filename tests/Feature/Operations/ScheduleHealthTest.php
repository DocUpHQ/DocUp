<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Operations;

use App\Console\Doctor\Checks\ScheduleCheck;
use App\Console\Doctor\DoctorReport;
use App\Operations\ScheduleHealth;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

/** 🛑 §15.1 (RM-814): scheduled jobs that stop, or fail, are noticed. */
final class ScheduleHealthTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
    }

    /**
     * 🛑 PHP as process 1 collects no process it did not start, and a job in the
     * background becomes one. So its container needs an init.
     */
    public function test_the_schedulers_container_collects_finished_processes(): void
    {
        $services = [];

        foreach (glob(base_path('compose*.yaml')) ?: [] as $file) {
            foreach (((array) Yaml::parseFile($file, Yaml::PARSE_CUSTOM_TAGS))['services'] ?? [] as $service) {
                if (in_array('schedule:work', (array) ($service['command'] ?? []), true)) {
                    $services[] = $service['init'] ?? false;
                }
            }
        }

        // One per stack: compose.yaml's, and compose.nginx.yaml's since RM-724.
        $this->assertNotSame([], $services, 'no stack runs a scheduler');
        $this->assertNotContains(false, $services, 'a scheduler has no init, so its finished processes are never collected');
    }

    public function test_the_doctor_tells_a_scheduler_that_never_ran_from_one_that_works(): void
    {
        $this->assertDoctorSays('warn', 'none has run yet');

        $this->finish('docup:schedules:run');

        $this->assertDoctorSays('pass', 'running');
    }

    /** What happened on the installation where this was found: every job failed, and the last success grew old. */
    public function test_the_doctor_fails_once_nothing_has_succeeded_for_ten_minutes(): void
    {
        $this->finish('docup:schedules:run');

        foreach (range(1, 11) as $minute) {
            $this->travel(1)->minutes();
            $this->failRun('docup:schedules:run');
            $this->failRun('docup:webhooks:deliver');
        }

        $this->assertDoctorSays('fail', 'docup:schedules:run (11 times), docup:webhooks:deliver (11 times)');

        $this->finish('docup:schedules:run');
        $this->assertDoctorSays('warn', 'failing every time: docup:webhooks:deliver (11 times)');

        $this->finish('docup:webhooks:deliver');
        $this->assertDoctorSays('pass', 'running');
    }

    public function test_a_scheduler_that_was_stopped_is_a_failure(): void
    {
        $this->finish('docup:schedules:run');
        $this->travel(11)->minutes();

        $this->assertDoctorSays('fail', 'none has succeeded since');
    }

    public function test_one_failure_is_not_worth_a_warning(): void
    {
        $this->finish('docup:schedules:run');
        $this->failRun('docup:webhooks:deliver');
        $this->failRun('docup:webhooks:deliver');

        $this->assertDoctorSays('pass', 'running');
    }

    /** 🛑 Laravel says "finished" when such a job has only started, so it proves nothing. */
    public function test_a_job_in_the_background_is_not_a_success(): void
    {
        $this->finish('docup:development-services');

        $this->assertNull(app(ScheduleHealth::class)->lastSuccess());
    }

    private function assertDoctorSays(string $status, string $detail): void
    {
        $report = new DoctorReport;
        app(ScheduleCheck::class)->run($report);
        $row = $report->results()[0];

        $this->assertSame($status, $row['status'], $row['detail']);
        $this->assertStringContainsString($detail, $row['detail']);
    }

    /** Through Laravel's own event, so that the listeners' wiring is part of what is proved. */
    private function finish(string $command): void
    {
        $task = $this->task($command);
        $task->exitCode = 0;

        event(new ScheduledTaskFinished($task, 0.1));
    }

    private function failRun(string $command): void
    {
        $task = $this->task($command);
        $task->exitCode = 2;

        // Laravel sends both for a command that ends with an error.
        event(new ScheduledTaskFinished($task, 0.1));
        event(new ScheduledTaskFailed($task, new \RuntimeException('exit code 2')));
    }

    private function task(string $command): Event
    {
        foreach (app(Schedule::class)->events() as $event) {
            if (str_contains((string) $event->command, $command)) {
                return $event;
            }
        }

        $this->fail($command.' is not scheduled');
    }
}
