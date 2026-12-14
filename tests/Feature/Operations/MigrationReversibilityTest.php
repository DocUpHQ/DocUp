<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Operations;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\HardenedPrincipal;
use Tests\TestCase;

/**
 * 🛑 §9.4's "reversible, re-runnable migrations", exercised (RM-167, Q-20).
 *
 * §9.4 lists them in the baseline every phase meets, and nothing ran a
 * `down()`: no CI step, no test. All 68 migrations had one, and none had ever
 * been run, so the claim was unverified rather than known false.
 *
 * It does not contradict §15.3's "forward-only migrations", though the review
 * read it that way. The two are about different people. §15.3 is the
 * operator's path: an upgrade is never undone by `migrate:rollback`, because
 * expand/contract (`ContractLedger`) keeps the previous release running on
 * the new schema. §9.4 is the developer's: every migration can be taken back
 * on a development database and applied again, which is what lets a branch
 * that changed a migration be re-tested without a fresh volume.
 *
 * So this proves §9.4 on its own schema: migrate, roll every migration back,
 * check nothing is left behind (no table, no trigger, no routine), then
 * migrate again and get the same schema. It runs as root because the suite's
 * own account cannot create a database. The schema is named per run and
 * dropped afterwards.
 *
 * 🛑 It costs about two minutes: three full passes over every migration, on
 * an empty schema. That is the requirement, not overhead: a cheaper version
 * that rolled back only the newest migration would leave the other 67
 * `down()` methods exactly as unverified as before.
 */
final class MigrationReversibilityTest extends TestCase
{
    use HardenedPrincipal;

    private ?string $schema = null;

    protected function tearDown(): void
    {
        if ($this->schema !== null) {
            self::administer($this->rootConnection(), 'DROP DATABASE IF EXISTS `'.$this->schema.'`');
            DB::purge('reversibility');
        }

        $this->dropHardenedPrincipal();

        parent::tearDown();
    }

    #[Test]
    public function every_migration_rolls_back_cleanly_and_applies_again(): void
    {
        $this->schema = 'docup_reversible_'.bin2hex(random_bytes(4));
        $root = $this->rootConnection();
        self::administer($root, 'CREATE DATABASE `'.$this->schema.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci');

        /*
         * 🛑 From the base `mysql` configuration, not `$root->getConfig()`.
         * That array carries the root connection's own `name`, and the
         * migrator, handed a connection whose config names another, ran the
         * first draft of this test against the suite's schema as root. It
         * failed on the first `CREATE TABLE`, so nothing changed. The guard
         * below refuses to migrate anything but the scratch schema.
         */
        config()->set('database.connections.reversibility', [
            ...$this->mysqlConfig(),
            'username' => $root->getConfig('username'),
            'password' => $root->getConfig('password'),
            'database' => $this->schema,
        ]);
        DB::purge('reversibility');
        $scratch = DB::connection('reversibility');

        $current = $scratch->selectOne('SELECT DATABASE() AS name');
        $this->assertSame($this->schema, is_object($current) ? ($current->name ?? null) : null, 'refusing to migrate anything but the scratch schema');

        $this->assertSame(0, Artisan::call('migrate', ['--database' => 'reversibility', '--force' => true]), Artisan::output());
        $migrated = $this->tables($scratch);
        $applied = $scratch->table('migrations')->count();

        $this->assertGreaterThan(60, $applied);
        $this->assertSame(count(glob(database_path('migrations/*.php')) ?: []), $applied, 'every migration file ran');

        $this->assertSame(0, Artisan::call('migrate:reset', ['--database' => 'reversibility', '--force' => true]), Artisan::output());

        $this->assertSame(['migrations'], $this->tables($scratch), 'a down() left a table behind');
        $this->assertSame(0, $scratch->table('migrations')->count());
        $this->assertSame(0, $this->objectsIn($scratch, 'triggers', 'trigger_schema'), 'a down() left a trigger behind');
        $this->assertSame(0, $this->objectsIn($scratch, 'routines', 'routine_schema'), 'a down() left a routine behind');

        $this->assertSame(0, Artisan::call('migrate', ['--database' => 'reversibility', '--force' => true]), Artisan::output());

        $this->assertSame($migrated, $this->tables($scratch), 're-running produced a different schema');
        $this->assertSame($applied, $scratch->table('migrations')->count());
    }

    /** @return list<string> */
    private function tables(Connection $connection): array
    {
        $names = array_map(
            static fn (object $row): string => (string) ($row->name ?? ''),
            $connection->select('SELECT table_name AS name FROM information_schema.tables WHERE table_schema = ? ORDER BY table_name', [$this->schema]),
        );

        return array_values($names);
    }

    private function objectsIn(Connection $connection, string $view, string $column): int
    {
        $row = $connection->selectOne('SELECT COUNT(*) AS n FROM information_schema.'.$view.' WHERE '.$column.' = ?', [$this->schema]);

        return is_object($row) ? (int) ($row->n ?? 0) : 0;
    }
}
