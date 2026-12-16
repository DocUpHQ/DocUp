<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Operations;

use App\Console\Doctor\Checks\DatabaseCredentialsCheck;
use App\Console\Doctor\DoctorReport;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * 🛑 S2-11 and CI-15: no database password ships with the product.
 *
 * Every reader of the repository held `docup` and `docup-root`. Root can drop
 * the audit log's triggers (§8.22.1).
 */
final class DatabaseCredentialsTest extends TestCase
{
    /** The variables whose value is a database password. */
    private const array SECRETS = ['DB_PASSWORD', 'DB_ROOT_PASSWORD'];

    /**
     * Every compose file refuses to start without them, rather than falling
     * back to a value in the file.
     */
    public function test_compose_refuses_to_start_without_the_database_passwords(): void
    {
        $files = glob(base_path('compose*.yaml')) ?: [];
        $this->assertNotEmpty($files);
        $references = 0;

        foreach ($files as $file) {
            $yaml = (string) file_get_contents($file);

            foreach (self::SECRETS as $name) {
                preg_match_all('/\$\{'.$name.'(?<op>[^A-Z_}][^}]*)?\}/', $yaml, $uses);

                foreach ($uses['op'] as $operator) {
                    $references++;
                    $this->assertStringStartsWith(
                        ':?',
                        $operator,
                        basename($file)." gives {$name} a fallback or no refusal: `\${{$name}{$operator}}`",
                    );
                }
            }
        }

        /*
         * Counted where each must be, and not as a total: compose.yaml gives
         * its PHP services one shared environment, so one line there stands
         * for what used to be four.
         */
        $core = (string) file_get_contents(base_path('compose.yaml'));

        foreach (self::SECRETS as $name) {
            $this->assertStringContainsString('${'.$name.':?', $core, "compose.yaml never asks for {$name}");
        }

        $this->assertGreaterThan(count(self::SECRETS), $references, 'the overlays were not read');
    }

    /** The healthcheck carries no password, which `docker inspect` and `ps` would show. */
    public function test_no_healthcheck_carries_a_password(): void
    {
        foreach (glob(base_path('compose*.yaml')) ?: [] as $file) {
            foreach (preg_split('/\R/', (string) file_get_contents($file)) ?: [] as $line) {
                if (str_contains($line, 'mysqladmin') && ! str_starts_with(ltrim($line), '#')) {
                    $this->assertDoesNotMatchRegularExpression('/"-p|--password/', $line, basename($file));
                }
            }
        }
    }

    /** The example file ships both empty, so a copied file still refuses. */
    public function test_the_example_environment_ships_the_passwords_empty(): void
    {
        $example = (string) file_get_contents(base_path('.env.example'));

        foreach (self::SECRETS as $name) {
            if (preg_match('/^'.$name.'=(.*)$/m', $example, $value) !== 1) {
                $this->fail("{$name} is missing");
            }

            $this->assertSame('', trim($value[1]), "{$name} ships a value");
        }
    }

    /** The doctor fails in production on the shipped application password. */
    public function test_the_doctor_fails_on_the_shipped_application_password_in_production(): void
    {
        config(['database.connections.mysql.password' => 'docup']);
        $this->app->detectEnvironment(fn (): string => 'production');

        $this->assertSame('fail', $this->verdict(static fn (): bool => false));
    }

    /**
     * Each privileged login is offered its shipped password, and an accepted
     * one fails. The shipped passwords are what is offered, so a real one is
     * never sent anywhere.
     */
    public function test_the_doctor_fails_when_a_privileged_login_accepts_its_shipped_password(): void
    {
        config(['database.connections.mysql.password' => bin2hex(random_bytes(12))]);
        $this->app->detectEnvironment(fn (): string => 'production');

        foreach (DatabaseCredentialsCheck::SHIPPED_LOGINS as $user => $password) {
            $offered = [];
            $accepts = static function (string $u, string $p) use ($user, &$offered): bool {
                $offered[$u] = $p;

                return $u === $user;
            };

            $this->assertSame('fail', $this->verdict($accepts), "{$user} accepted its shipped password");
            $this->assertSame(DatabaseCredentialsCheck::SHIPPED_LOGINS, $offered);
        }
    }

    /** A laptop is warned rather than failed, and an installation with its own passwords passes. */
    public function test_elsewhere_it_warns_and_own_passwords_pass(): void
    {
        $verdicts = [];
        $this->app->detectEnvironment(fn (): string => 'local');

        config(['database.connections.mysql.password' => 'docup']);
        $verdicts[] = $this->verdict(static fn (): bool => false);

        config(['database.connections.mysql.password' => '']);
        $verdicts[] = $this->verdict(static fn (): bool => false);

        config(['database.connections.mysql.password' => bin2hex(random_bytes(12))]);
        $this->app->detectEnvironment(fn (): string => 'production');
        $verdicts[] = $this->verdict(static fn (): bool => false);

        $this->assertSame(['warn', 'warn', 'pass'], $verdicts);
    }

    /**
     * The real login probe proves a login, and does not invent one. The test
     * database accepts its own user and refuses a random password.
     */
    public function test_the_real_probe_tells_an_accepted_login_from_a_refused_one(): void
    {
        $user = config('database.connections.mysql.username');
        $password = config('database.connections.mysql.password');
        $this->assertIsString($user);
        $this->assertIsString($password);

        $probe = (new \ReflectionMethod(DatabaseCredentialsCheck::class, 'login'))->getClosure();

        $this->assertTrue($probe($user, $password));
        $this->assertFalse($probe($user, bin2hex(random_bytes(12))));
    }

    /** The doctor runs the check. */
    public function test_the_doctor_runs_it(): void
    {
        Artisan::call('docup:doctor', ['--json' => true]);

        $this->assertStringContainsString('"Database credentials"', Artisan::output());
    }

    /**
     * @param  \Closure(string, string): bool  $accepts
     */
    private function verdict(\Closure $accepts): string
    {
        $report = new DoctorReport;
        (new DatabaseCredentialsCheck($accepts))->run($report);

        $rows = array_values(array_filter(
            $report->results(),
            static fn (array $row): bool => $row['check'] === 'Database credentials',
        ));
        $this->assertCount(1, $rows);

        return (string) $rows[0]['status'];
    }
}
