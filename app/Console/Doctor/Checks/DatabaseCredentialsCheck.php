<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Doctor\Checks;

use App\Console\Doctor\DoctorCheck;
use App\Console\Doctor\DoctorReport;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

/**
 * 🛑 The database's passwords are not the ones this repository shipped
 * (S2-11, CI-15).
 *
 * Until RM-174, `compose.yaml` fell back to `docup` and `docup-root`, and
 * `.env.example` carried the same values. The CI gate used them too. Every
 * reader of the repository held them. MySQL sits on an internal network, so
 * using them needs a foothold in a PHP container first. With that foothold,
 * the root password is enough to drop the audit log's triggers, which
 * defeats §8.22.1's append-only hardening.
 *
 * Compose now refuses to start without both values. This check catches an
 * installation made before that change, or one where somebody copied the old
 * values back.
 *
 * The application never receives the root password, so that part of the
 * check is a login attempt: the shipped root password is offered to the
 * database, and the check fails if it is accepted. The maintenance principal
 * is checked the same way. `deploy/mysql/init/10-audit-append-only.sql`
 * creates it with a fixed development password, which the operator changes
 * with ALTER USER. Until then, anyone holding that password can drop an
 * audit partition.
 *
 * Production fails; any other environment warns, because a laptop running
 * the old example file is not an exposure.
 */
final class DatabaseCredentialsCheck implements DoctorCheck
{
    /** The passwords this repository has shipped, as compose defaults and in `.env.example`. */
    public const array SHIPPED = ['docup', 'docup-root'];

    /**
     * The privileged logins this repository shipped a password for.
     *
     * @var array<string, string> user => password
     */
    public const array SHIPPED_LOGINS = [
        'root' => 'docup-root',
        'docup_maintenance' => 'docup-maintenance',
    ];

    /** @var \Closure(string, string): bool */
    private \Closure $accepts;

    /**
     * @param  (\Closure(string, string): bool)|null  $accepts  whether the database accepts a
     *                                                          login; null means the real one
     */
    public function __construct(?\Closure $accepts = null)
    {
        $this->accepts = $accepts ?? self::login(...);
    }

    /**
     * Records a failure in production, or a warning elsewhere, for each shipped
     * password still in use.
     */
    public function run(DoctorReport $report): void
    {
        $found = [];

        $password = config('database.connections.mysql.password');

        if (! is_string($password) || $password === '' || in_array($password, self::SHIPPED, true)) {
            $found[] = 'DB_PASSWORD is empty or a value this repository shipped';
        }

        foreach (self::SHIPPED_LOGINS as $user => $shipped) {
            if (($this->accepts)($user, $shipped)) {
                $found[] = "the database accepts {$user} with the password this repository shipped";
            }
        }

        if ($found === []) {
            $report->pass('Database credentials', 'no password is one this repository shipped', 'S2-11');

            return;
        }

        $detail = implode('; ', $found)
            .'. Every reader of the repository holds those values, and either privileged login can defeat the append-only audit log. '
            .'Set new ones with `openssl rand -hex 24`, then change them in MySQL with ALTER USER.';

        if (app()->environment('production')) {
            $report->fail('Database credentials', $detail, 'S2-11');

            return;
        }

        $report->warn('Database credentials', $detail, 'S2-11');
    }

    /**
     * Whether the configured database accepts this login.
     *
     * Built from the application's own connection, so the host, port and TLS
     * options are the ones the application uses (§9.3). Any failure, a
     * refused password or an unreachable server, is a refusal: the check
     * reports only what it proved.
     */
    private static function login(string $username, string $password): bool
    {
        $base = config('database.connections.mysql');

        if (! is_array($base)) {
            return false;
        }

        try {
            $connection = DB::build(array_merge($base, [
                'username' => $username,
                'password' => $password,
                'database' => null,
                'options' => array_replace(is_array($base['options'] ?? null) ? $base['options'] : [], [\PDO::ATTR_TIMEOUT => 3]),
            ]));
            if (! $connection instanceof Connection) {
                return false;
            }

            $connection->getPdo();
            $connection->disconnect();

            return true;
        } catch (\Throwable) {
            return false;
        }
    }
}
