<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

/**
 * A throwaway database account hardened exactly as an installation's
 * application account is, to prove what that account cannot do (§8.22.1,
 * D2-03).
 *
 * 🛑 Why a second account. The suite connects as `docup`, which keeps ALL on
 * the test schema because the suite migrates, re-lays out partitions and
 * creates scratch tables. So the refusals are proven on another account,
 * built the way the MySQL image builds the first (ALL on the schema) and then
 * hardened by the very file an operator applies,
 * `deploy/mysql/init/30-application-principal.sql`. A test that revoked the
 * privileges by hand would prove a revocation no installation performs.
 *
 * Root does the granting, with the compose and CI default password
 * (`docup-root`, the test value `.env.example` ships) unless the environment
 * names another. The account is named per run, so two suites sharing one
 * server do not drop each other's.
 *
 * A class using this calls {@see self::dropHardenedPrincipal()} in its
 * `tearDown()`.
 */
trait HardenedPrincipal
{
    /** The connection name the hardened account is registered under. */
    protected string $hardenedConnection = 'hardened_principal';

    private ?string $hardenedUser = null;

    /**
     * Create the account, harden it with 30-application-principal.sql, and
     * register a connection for it.
     *
     * @return Connection the hardened account's connection
     */
    protected function hardenedPrincipal(): Connection
    {
        $root = $this->rootConnection();
        $schema = DB::connection()->getDatabaseName();

        $this->hardenedUser = 'docup_probe_'.bin2hex(random_bytes(5));
        $password = 'probe-'.bin2hex(random_bytes(8));
        $account = "'".$this->hardenedUser."'@'%'";

        /*
         * 🛑 `unprepared()`, one statement at a time. The file runs PREPARE and
         * EXECUTE, which MySQL refuses over the binary protocol `statement()`
         * uses (error 1295), and a single multi-statement string would report
         * only the first statement's error, so a later failure would pass.
         */
        self::administer($root, 'CREATE USER '.$account.' IDENTIFIED BY '.$root->getPdo()->quote($password));

        /*
         * What the MySQL image's MYSQL_USER receives on first initialisation:
         * ALL on the schema's name with `_` and `%` escaped (RM-728). The
         * test schema is `docup_test`, so a hardening that revoked only the
         * literal name left this grant standing, and the literal grant here
         * hid it.
         */
        $pattern = str_replace(['_', '%'], ['\\_', '\\%'], $schema);
        self::administer($root, 'GRANT ALL ON `'.str_replace('`', '``', $pattern).'`.* TO '.$account);

        self::administer($root, 'SET @docup_app_user = '.$root->getPdo()->quote($this->hardenedUser));

        foreach (self::statementsOf(base_path('deploy/mysql/init/30-application-principal.sql')) as $statement) {
            self::administer($root, $statement);
        }

        config()->set('database.connections.'.$this->hardenedConnection, [
            ...$this->mysqlConfig(),
            'username' => $this->hardenedUser,
            'password' => $password,
        ]);

        DB::purge($this->hardenedConnection);

        return DB::connection($this->hardenedConnection);
    }

    /** Drop the account and forget both connections. Safe to call twice. */
    protected function dropHardenedPrincipal(): void
    {
        DB::purge($this->hardenedConnection);

        if ($this->hardenedUser !== null) {
            self::administer($this->rootConnection(), "DROP USER IF EXISTS '".$this->hardenedUser."'@'%'");
            $this->hardenedUser = null;
        }

        DB::purge('hardened_principal_root');
    }

    /** The administrator's connection to the test schema. */
    protected function rootConnection(): Connection
    {
        $password = getenv('DB_ROOT_PASSWORD');

        config()->set('database.connections.hardened_principal_root', [
            ...$this->mysqlConfig(),
            'username' => 'root',
            'password' => is_string($password) && $password !== '' ? $password : 'docup-root',
        ]);

        return DB::connection('hardened_principal_root');
    }

    /**
     * Run one administrative statement as text.
     *
     * 🛑 `unprepared()` asks for a `literal-string`, and these are not: they
     * carry an account name and a schema name. Larastan's rule exists so that
     * no caller builds SQL out of outside input, and nothing here is outside
     * input. The names come from `random_bytes()` and the connection's own
     * configuration, and the only file read is
     * `30-application-principal.sql` from this repository. There is also no
     * narrower primitive: MySQL takes no placeholder for an account in
     * `CREATE USER` or `GRANT`, and refuses `PREPARE` over the binary
     * protocol that `statement()` uses (error 1295). One helper carries the
     * one exemption, with the argument written down, as
     * `App\Operations\DatabaseRestore` does for the same reason.
     */
    protected static function administer(Connection $connection, string $statement): void
    {
        /** @phpstan-ignore argument.type */
        $connection->unprepared($statement);
    }

    /**
     * A file's statements, one at a time.
     *
     * The file is written without `DELIMITER` so that this split, on a
     * semicolon ending a line, is exact.
     *
     * @return list<string>
     */
    protected static function statementsOf(string $path): array
    {
        $lines = array_filter(
            explode("\n", str_replace("\r\n", "\n", (string) file_get_contents($path))),
            static fn (string $line): bool => ! str_starts_with(ltrim($line), '--'),
        );

        $statements = preg_split('/;\s*$/m', implode("\n", $lines));

        return array_values(array_filter(
            array_map(trim(...), $statements === false ? [] : $statements),
            static fn (string $statement): bool => $statement !== '',
        ));
    }

    /** @return array<string, mixed> */
    private function mysqlConfig(): array
    {
        /** @var array<string, mixed> $config */
        $config = config('database.connections.mysql');

        return $config;
    }
}
