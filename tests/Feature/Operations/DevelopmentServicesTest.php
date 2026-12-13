<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Operations;

use App\Console\Doctor\Checks\DevelopmentServicesCheck;
use App\Console\Doctor\DoctorReport;
use App\Operations\DevelopmentServices;
use App\Providers\AppServiceProvider;
use Illuminate\Foundation\Application;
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

            $this->app->detectEnvironment(fn (): string => 'production');
            $this->app->instance(DevelopmentServices::class, new DevelopmentServices(static fn (): bool => false));
            $step->invoke($provider);

            $this->app->detectEnvironment(fn (): string => 'local');
            $this->app->instance(DevelopmentServices::class, new DevelopmentServices(static fn (): bool => true));
            $step->invoke($provider);
        } finally {
            $console->setValue($this->app, $wasConsole);
        }

        $this->addToAssertionCount(1);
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
}
