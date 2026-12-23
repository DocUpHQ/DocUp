<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Operations;

use App\Console\Doctor\Checks\DevelopmentServicesCheck;
use App\Console\Doctor\DoctorReport;
use App\Operations\DevelopmentServices;
use App\Providers\AppServiceProvider;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Artisan;
use Tests\Support\AbuseCorpus;
use Tests\TestCase;

/**
 * 🛑 §8.1.3: "The application MUST additionally refuse to boot with
 * `APP_ENV=production` if either is reachable" (RM-36, A-02).
 *
 * Before this, only `docup:doctor` probed, and nothing refused.
 */
final class DevelopmentServicesTest extends TestCase
{
    /** Each compose name is probed on its own port, and the reachable ones are named. */
    public function test_the_probe_names_what_answers(): void
    {
        $asked = [];
        $services = new DevelopmentServices(static function (string $host, int $port) use (&$asked): bool {
            $asked[] = "{$host}:{$port}";

            return $host === 'phpmyadmin';
        });

        $this->assertSame(['phpmyadmin'], $services->reachable());
        $this->assertSame(['mailpit:8025', 'phpmyadmin:80'], $asked);
        $this->assertSame([], (new DevelopmentServices(static fn (): bool => false))->reachable());
    }

    protected function tearDown(): void
    {
        @unlink(DevelopmentServices::marker());

        parent::tearDown();
    }

    /**
     * The boot step refuses an HTTP boot in production with either reachable,
     * names it, and stands aside in a console so the doctor can still run.
     */
    public function test_a_production_http_boot_refuses_while_either_is_reachable(): void
    {
        AbuseCorpus::expect('firstrun-006');

        $this->app->instance(DevelopmentServices::class, new DevelopmentServices(
            static fn (string $host): bool => $host === 'mailpit',
        ));
        $this->app->detectEnvironment(fn (): string => 'production');
        $this->assertSame(0, Artisan::call('docup:development-services'));
        $this->assertStringContainsString('reachable: mailpit', Artisan::output());

        $console = new \ReflectionProperty(Application::class, 'isRunningInConsole');
        $wasConsole = $console->getValue($this->app);
        $step = new \ReflectionMethod(AppServiceProvider::class, 'refuseReachableDevelopmentServices');
        $provider = new AppServiceProvider($this->app);

        try {
            $step->invoke($provider);

            $console->setValue($this->app, false);

            try {
                $step->invoke($provider);
                $this->fail('🛑 §8.1.3: a production boot accepted a reachable MailPit');
            } catch (\RuntimeException $refused) {
                $this->assertStringContainsString('mailpit', $refused->getMessage());
                $this->assertStringContainsString('§8.1.3', $refused->getMessage());
            }
        } finally {
            $console->setValue($this->app, $wasConsole);
        }
    }

    /** Nothing reachable, or not production: the boot proceeds. */
    public function test_the_boot_proceeds_when_nothing_answers_or_outside_production(): void
    {
        $console = new \ReflectionProperty(Application::class, 'isRunningInConsole');
        $wasConsole = $console->getValue($this->app);
        $step = new \ReflectionMethod(AppServiceProvider::class, 'refuseReachableDevelopmentServices');
        $provider = new AppServiceProvider($this->app);

        try {
            $console->setValue($this->app, false);

            // Found a minute ago, and gone now.
            file_put_contents(DevelopmentServices::marker(), 'mailpit');
            $this->assertSame([], (new DevelopmentServices(static fn (): bool => false))->look(production: true));
            $this->app->detectEnvironment(fn (): string => 'production');
            $step->invoke($provider);

            file_put_contents(DevelopmentServices::marker(), 'mailpit');
            $this->assertSame([], (new DevelopmentServices(static fn (): bool => true))->look(production: false));
            $this->assertFileDoesNotExist(DevelopmentServices::marker(), 'expected outside production, so nothing is kept');

            file_put_contents(DevelopmentServices::marker(), 'mailpit');
            $this->app->detectEnvironment(fn (): string => 'local');
            $step->invoke($provider);
        } finally {
            $console->setValue($this->app, $wasConsole);
        }

        $this->addToAssertionCount(1);
    }

    /**
     * 🛑 RM-305: a page reads the answer and never asks for it. Asking means a
     * name lookup, and where nothing answers one, every page took 16 seconds.
     */
    public function test_a_page_never_looks_for_them_itself(): void
    {
        $asked = 0;
        $services = new DevelopmentServices(static function () use (&$asked): bool {
            $asked++;

            return true;
        });
        $this->app->instance(DevelopmentServices::class, $services);
        $this->app->detectEnvironment(fn (): string => 'production');

        $console = new \ReflectionProperty(Application::class, 'isRunningInConsole');
        $wasConsole = $console->getValue($this->app);

        try {
            $console->setValue($this->app, false);
            (new \ReflectionMethod(AppServiceProvider::class, 'refuseReachableDevelopmentServices'))
                ->invoke(new AppServiceProvider($this->app));
        } finally {
            $console->setValue($this->app, $wasConsole);
        }

        $this->assertSame(0, $asked);

        $this->assertSame(['mailpit', 'phpmyadmin'], $services->look(production: true));
        $this->assertSame(['mailpit', 'phpmyadmin'], $services->found());
        $this->assertSame(2, $asked, 'reading the answer asks nothing');

        file_put_contents(DevelopmentServices::marker(), "phpmyadmin\nsomething-else");
        $this->assertSame(['phpmyadmin'], $services->found());
    }

    /** And the scheduler does, every minute, without holding up what runs beside it. */
    public function test_the_scheduler_looks_every_minute_in_the_background(): void
    {
        $events = array_values(array_filter(
            $this->app->make(Schedule::class)->events(),
            static fn (Event $event): bool => str_contains((string) $event->command, 'docup:development-services'),
        ));

        $this->assertCount(1, $events);
        $this->assertSame('* * * * *', $events[0]->expression);
        $this->assertTrue($events[0]->runInBackground);
    }

    /** The doctor reads the same probe, and fails on what it finds. */
    public function test_the_doctor_reads_the_same_probe(): void
    {
        $this->app->detectEnvironment(fn (): string => 'production');

        $report = new DoctorReport;
        (new DevelopmentServicesCheck(new DevelopmentServices(static fn (): bool => true)))->run($report);
        $this->assertSame('fail', $report->results()[0]['status']);
        $this->assertStringContainsString('mailpit, phpmyadmin', $report->results()[0]['detail']);

        $report = new DoctorReport;
        (new DevelopmentServicesCheck(new DevelopmentServices(static fn (): bool => false)))->run($report);
        $this->assertSame('pass', $report->results()[0]['status']);
    }

    /**
     * 🛑 RM-745 (§8.1.3): the refusal is part of the provider's real boot.
     * The tests above call the step by reflection, so deleting its call from
     * boot() left them all green; this one runs boot() itself.
     */
    public function test_the_providers_boot_refuses_a_production_request_while_one_was_found(): void
    {
        $marker = DevelopmentServices::marker();
        @mkdir(dirname($marker), 0o775, true);
        file_put_contents($marker, "mailpit\n");

        $environment = $this->app->environment();
        $console = new \ReflectionProperty(Application::class, 'isRunningInConsole');
        $wasConsole = $console->getValue($this->app);
        config()->set('app.debug', false);

        try {
            $this->app->detectEnvironment(fn (): string => 'production');
            $console->setValue($this->app, false);

            try {
                (new AppServiceProvider($this->app))->boot();
                $this->fail('🛑 production booted with MailPit reachable');
            } catch (\RuntimeException $refused) {
                $this->assertStringContainsString('mailpit', $refused->getMessage());
            }
        } finally {
            $this->app->detectEnvironment(fn (): string => $environment);
            $console->setValue($this->app, $wasConsole);
        }
    }
}
