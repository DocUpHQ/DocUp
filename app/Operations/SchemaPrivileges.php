<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Operations;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Which definition-changing privileges a database account holds on its schema
 * (§8.22.1, Phase 38, D2-03).
 *
 * `deploy/mysql/init/30-application-principal.sql` takes these away from the
 * application's account, so that it cannot remove the audit log's triggers or
 * drop its partitions. Three places then need to know whether that has
 * happened, and they read it from here:
 *
 * - `docup:doctor` fails while the application's account still holds any of
 *   them;
 * - `docup:upgrade` refuses, before engaging maintenance mode, to migrate as
 *   an account that cannot change the schema;
 * - `docup:restore` reports the same in its pre-flight.
 *
 * Read from `information_schema`, which shows an account its own grants
 * without any privilege of its own, rather than by attempting a statement.
 * Each caller runs against production, and a probe that tries `ALTER` to
 * find out whether `ALTER` is allowed changes the table whenever the answer
 * is yes.
 *
 * 🛑 `information_schema` does not expand roles. An account whose rights come
 * through an active role reports none of them here, so {@see self::viaRoles()}
 * lets each caller say it cannot tell, instead of reporting an account as
 * hardened because its grants were out of sight.
 */
final class SchemaPrivileges
{
    /**
     * Every privilege 30-application-principal.sql revokes. Each one changes a
     * table's definition, or the triggers, routines and events that act on
     * one.
     *
     * @var list<string>
     */
    public const array DEFINITION = [
        'CREATE',
        'DROP',
        'ALTER',
        'INDEX',
        'TRIGGER',
        'REFERENCES',
        'CREATE VIEW',
        'CREATE ROUTINE',
        'ALTER ROUTINE',
        'EVENT',
        'LOCK TABLES',
        'CREATE TEMPORARY TABLES',
    ];

    /**
     * What running the migrations needs: they create, alter and drop tables,
     * indexes and foreign keys.
     *
     * @var list<string>
     */
    public const array MIGRATION = ['CREATE', 'DROP', 'ALTER', 'INDEX', 'REFERENCES'];

    /**
     * The definition-changing privileges the account holds on its own schema,
     * globally, on the schema, or on any table in it, plus `GRANT OPTION`
     * where it can pass any privilege on.
     *
     * @return list<string> sorted; empty for a hardened account
     *
     * @throws QueryException when `information_schema` cannot be read
     */
    public static function held(?ConnectionInterface $connection = null): array
    {
        $held = [];

        foreach (self::grants($connection ?? DB::connection(), tables: true) as $grant) {
            if (in_array($grant['privilege'], self::DEFINITION, true)) {
                $held[$grant['privilege']] = true;
            }

            if ($grant['grantable']) {
                $held['GRANT OPTION'] = true;
            }
        }

        $held = array_keys($held);
        sort($held);

        return $held;
    }

    /**
     * The privileges from {@see self::MIGRATION} the account lacks on its
     * schema as a whole.
     *
     * Empty when it holds them all, and also when roles make the answer
     * unknowable: refusing an upgrade because a grant was invisible would
     * block an installation that is fine, while letting it through means
     * `migrate` reports any real shortfall itself.
     *
     * @return list<string> sorted
     *
     * @throws QueryException when `information_schema` cannot be read
     */
    public static function missingForMigrations(?ConnectionInterface $connection = null): array
    {
        $connection ??= DB::connection();

        if (self::viaRoles($connection)) {
            return [];
        }

        $held = array_column(self::grants($connection, tables: false), 'privilege');
        $missing = array_values(array_diff(self::MIGRATION, $held));
        sort($missing);

        return $missing;
    }

    /**
     * Does the account take privileges from an active role, which this class
     * cannot see?
     *
     * @throws QueryException when `information_schema` cannot be read
     */
    public static function viaRoles(?ConnectionInterface $connection = null): bool
    {
        /** @var object{roles: int|string} $row */
        $row = ($connection ?? DB::connection())->selectOne(
            'SELECT COUNT(*) AS `roles` FROM information_schema.ENABLED_ROLES',
        );

        return (int) $row->roles > 0;
    }

    /** The account the connection authenticated as, `user@host`. */
    public static function account(?ConnectionInterface $connection = null): string
    {
        /** @var object{account: string} $row */
        $row = ($connection ?? DB::connection())->selectOne('SELECT CURRENT_USER() AS `account`');

        return $row->account;
    }

    /**
     * The account's grants that reach its schema.
     *
     * A schema-level grant may name a pattern (`docup\_%`), so the schema is
     * matched against the grant with `LIKE`, as MySQL itself matches it.
     *
     * @return list<array{privilege: string, grantable: bool}>
     */
    private static function grants(ConnectionInterface $connection, bool $tables): array
    {
        $grantee = "CONCAT('''', SUBSTRING_INDEX(CURRENT_USER(), '@', 1), '''@''', SUBSTRING_INDEX(CURRENT_USER(), '@', -1), '''')";

        $sql = 'SELECT `PRIVILEGE_TYPE` AS `privilege`, `IS_GRANTABLE` AS `grantable`
                  FROM information_schema.USER_PRIVILEGES WHERE `GRANTEE` = '.$grantee.'
                UNION ALL
                SELECT `PRIVILEGE_TYPE`, `IS_GRANTABLE`
                  FROM information_schema.SCHEMA_PRIVILEGES
                 WHERE `GRANTEE` = '.$grantee.' AND DATABASE() LIKE `TABLE_SCHEMA`';

        if ($tables) {
            $sql .= '
                UNION ALL
                SELECT `PRIVILEGE_TYPE`, `IS_GRANTABLE`
                  FROM information_schema.TABLE_PRIVILEGES
                 WHERE `GRANTEE` = '.$grantee.' AND `TABLE_SCHEMA` = DATABASE()';
        }

        /** @var list<object{privilege: string, grantable: string}> $rows */
        $rows = $connection->select($sql);

        return array_map(
            static fn (object $row): array => ['privilege' => $row->privilege, 'grantable' => $row->grantable === 'YES'],
            $rows,
        );
    }
}
