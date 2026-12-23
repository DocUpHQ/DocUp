<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Operations;

use App\Operations\MaintenancePrincipal;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

/**
 * 🛑 §8.22.1 (D2-03): the maintenance principal's password reaches
 * the scheduler and no other service.
 *
 * That account may drop an audit partition and delete an anchor, which is
 * everything the application's own account was hardened against. A password
 * added to the app or worker "to debug something" would undo the hardening
 * without changing a single grant, so the compose files are read, as
 * `RunnerIsolationTest` reads them for the runner.
 *
 * What compose passes is the whole of it, because no container mounts the
 * project directory or its `.env` (RM-29). `PublishedImageTest` holds that.
 */
final class MaintenanceCredentialTest extends TestCase
{
    private const string VARIABLE = 'DB_MAINTENANCE_PASSWORD';

    public function test_only_the_scheduler_receives_the_maintenance_password(): void
    {
        $holders = [];

        foreach ($this->composeFiles() as $file) {
            foreach ($this->services($file) as $service => $definition) {
                if ($this->passes($definition)) {
                    $holders[] = basename($file).': '.$service;
                }
            }
        }

        // Each stack's scheduler: compose.yaml's, and compose.nginx.yaml's since RM-724.
        $this->assertSame(['compose.nginx.yaml: scheduler', 'compose.yaml: scheduler'], $holders);
    }

    /** The application's own connection never names the maintenance account. */
    public function test_the_maintenance_connection_is_separate_from_the_default(): void
    {
        $default = config('database.connections.'.config('database.default'));
        $maintenance = config('database.connections.'.MaintenancePrincipal::CONNECTION);

        $this->assertIsArray($default);
        $this->assertIsArray($maintenance);
        $this->assertSame('docup_maintenance', $maintenance['username']);
        $this->assertNotSame($maintenance['username'], $default['username']);
    }

    /**
     * 🛑 One account name, in three places that must agree.
     *
     * The connection logs in as it, both hardening scripts create and grant
     * it, and the anchor trigger lets exactly that name delete an anchor by
     * comparing `SESSION_USER()` with a literal. The review found an
     * environment override for the name that nothing read (D2-03). Had
     * anything read it, a renamed account would have partitioned the log and
     * then been refused every anchor purge by the trigger. So the name is
     * fixed, and this fails if any of the three drifts.
     */
    public function test_the_maintenance_account_is_the_one_the_sql_creates_and_admits(): void
    {
        $account = config('database.connections.'.MaintenancePrincipal::CONNECTION.'.username');

        foreach (['10-audit-append-only.sql', '20-audit-append-only-test.sql'] as $file) {
            $sql = (string) file_get_contents(base_path('deploy/mysql/init/'.$file));

            preg_match_all("/'([^']+)'@'%'/", $sql, $named);
            $this->assertNotEmpty($named[1], $file.' creates or grants to the maintenance account');
            $this->assertSame([$account], array_values(array_unique($named[1])), $file.' names an account the connection does not use');

            $this->assertSame(1, preg_match("/SUBSTRING_INDEX\\(SESSION_USER\\(\\), '@', 1\\) <> '([^']+)'/", $sql, $admitted), $file.' admits one account to delete anchors');
            $this->assertSame($account, $admitted[1] ?? null, $file.' lets a different account delete anchors');
        }

        $this->assertNull(config('docup.audit.maintenance_user'), 'the unread override is gone');
    }

    /** @return list<string> */
    private function composeFiles(): array
    {
        $files = glob(base_path('compose*.yaml'));

        $this->assertNotEmpty($files);

        return $files === false ? [] : $files;
    }

    /** @return array<string, mixed> */
    private function services(string $file): array
    {
        $parsed = Yaml::parseFile($file, Yaml::PARSE_CUSTOM_TAGS);

        $services = is_array($parsed) && is_array($parsed['services'] ?? null) ? $parsed['services'] : [];

        /** @var array<string, mixed> $services */
        return $services;
    }

    /**
     * Whether a service definition passes the variable, in either of compose's
     * two forms: a map, or a list of `NAME=value` and bare `NAME` entries.
     */
    private function passes(mixed $definition): bool
    {
        if (! is_array($definition)) {
            return false;
        }

        /*
         * Anywhere in the definition, under any name: a worker given
         * `DEBUG_DB_PASSWORD: ${DB_MAINTENANCE_PASSWORD}`, or the variable in
         * its command or healthcheck, holds the secret as surely (RM-770,
         * B60-9). The checks below only read its own name in `environment`.
         */
        if (str_contains((string) json_encode($definition), self::VARIABLE)) {
            return true;
        }

        $environment = $definition['environment'] ?? [];

        if (! is_array($environment)) {
            return false;
        }

        if (array_key_exists(self::VARIABLE, $environment)) {
            return true;
        }

        foreach ($environment as $entry) {
            if (is_string($entry) && preg_match('/^'.self::VARIABLE.'(=|$)/', $entry) === 1) {
                return true;
            }
        }

        // An env_file hands over whatever the file holds, so it is reported too.
        return isset($definition['env_file']);
    }
}
