<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature;

use App\Console\Doctor\Checks\AuditAppendOnlyCheck;
use App\Console\Doctor\DoctorReport;
use App\Operations\SchemaPrivileges;
use App\Support\Uuid;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\AbuseCorpus;
use Tests\Support\HardenedPrincipal;
use Tests\TestCase;

/**
 * 🛑 Phase 38's exit criterion (D2-03): "As the application's database user,
 * `UPDATE`, `DELETE`, `ALTER` and `DROP` on the audit tables fail with a
 * permission error."
 *
 * Proven against an account hardened by the file an operator applies,
 * `deploy/mysql/init/30-application-principal.sql`, on top of the triggers
 * from `10-audit-append-only.sql`. {@see HardenedPrincipal} says why it is not
 * the suite's own account.
 *
 * The permission error is MySQL's own, 1142 (SQLSTATE 42000), for all six
 * statements. `ALTER`, `DROP`, `TRUNCATE` and `DROP TRIGGER` meet the
 * privilege system directly. `UPDATE` and `DELETE` meet triggers that raise
 * the same error, because no grant can subtract them from the schema-wide
 * grant the application needs for its other tables. The first half is what
 * makes the second hold: an account that can drop those triggers is not held
 * by them.
 *
 * No `DatabaseTransactions`: everything here runs on the hardened account's
 * own connection, and what it inserts it rolls back itself.
 */
final class AuditPrincipalTest extends TestCase
{
    use HardenedPrincipal;

    /** MySQL's ER_TABLEACCESS_DENIED_ERROR: "command denied to user". */
    private const int PERMISSION_DENIED = 1142;

    protected function tearDown(): void
    {
        $this->dropHardenedPrincipal();

        parent::tearDown();
    }

    /**
     * 🛑 The exit criterion, statement by statement.
     *
     * The account is checked for every definition-changing privilege BEFORE a
     * single destructive statement is tried. A hardening that silently did
     * nothing would otherwise let `DROP TABLE audit_events` succeed, and the
     * test would fail by destroying the table every later test needs.
     */
    public function test_the_application_principal_cannot_change_the_audit_log(): void
    {
        AbuseCorpus::expect('data_protection-013');

        // The triggers come from 10-audit-append-only.sql, which CI applies
        // after migrating and `migrate:fresh` removes with the tables. Said
        // first, so a run on an unhardened schema fails for the right reason.
        $this->assertSame(4, $this->triggerCount(), 'apply deploy/mysql/init/10-audit-append-only.sql to the test schema first; see AuditAppendOnlyTest');

        $app = $this->hardenedPrincipal();

        $this->assertSame([], SchemaPrivileges::held($app), 'hardened before anything destructive is tried');

        $refused = [
            'ALTER TABLE `audit_events` COMMENT = \'probe\'',
            'ALTER TABLE `audit_events` DROP PARTITION `pmax`',
            'DROP TABLE `audit_events`',
            'TRUNCATE TABLE `audit_events`',
            'DROP TRIGGER `audit_events_no_update`',
            'ALTER TABLE `audit_anchors` COMMENT = \'probe\'',
            'DROP TABLE `audit_anchors`',
            'TRUNCATE TABLE `audit_anchors`',
            'RENAME TABLE `audit_anchors` TO `audit_anchors_gone`',
            'DROP TRIGGER `audit_anchors_no_delete`',
        ];

        foreach ($refused as $statement) {
            $this->assertDenied($app, $statement);
        }

        $app->beginTransaction();

        try {
            $event = $this->insertEvent($app);
            $anchor = $this->insertAnchor($app);

            $this->assertDenied($app, 'UPDATE `audit_events` SET `action` = \'rewritten\' WHERE `id` = ?', [$event]);
            $this->assertDenied($app, 'DELETE FROM `audit_events` WHERE `id` = ?', [$event]);
            $this->assertDenied($app, 'UPDATE `audit_anchors` SET `event_count` = 0 WHERE `id` = ?', [$anchor]);
            $this->assertDenied($app, 'DELETE FROM `audit_anchors` WHERE `id` = ?', [$anchor]);
        } finally {
            $app->rollBack();
        }

        $this->assertSame(4, $this->triggerCount(), 'the guards are all still in place');
    }

    /**
     * And it is still an application account: it writes the audit log, reads
     * it, and changes its other tables. A hardening that also stopped those
     * would pass the test above by breaking the product.
     */
    public function test_the_application_principal_can_still_do_its_job(): void
    {
        $app = $this->hardenedPrincipal();

        $app->beginTransaction();

        try {
            $event = $this->insertEvent($app);

            $this->assertNotNull($app->selectOne('SELECT `id` FROM `audit_events` WHERE `id` = ?', [$event]));
            $this->assertNotNull($app->selectOne('SELECT COUNT(*) AS `n` FROM `audit_anchors`'));

            $app->update('UPDATE `projects` SET `updated_at` = `updated_at` WHERE 1 = 0');
            $app->delete('DELETE FROM `projects` WHERE 1 = 0');
        } finally {
            $app->rollBack();
        }

        $this->assertSame([], SchemaPrivileges::missingForMigrations(DB::connection()), 'the suite\'s own account is untouched');
    }

    /**
     * 🛑 Applying the file to a schema that has not been migrated changes
     * nothing.
     *
     * The MySQL image applies `deploy/mysql/init/` to an EMPTY schema on first
     * initialisation, and `docup:install` then migrates as the application's
     * account. A revocation that ran there would leave the install unable to
     * create one table.
     */
    public function test_the_file_waits_for_a_migrated_schema(): void
    {
        $root = $this->rootConnection();
        $schema = 'docup_unmigrated_'.bin2hex(random_bytes(4));
        $user = 'docup_fresh_'.bin2hex(random_bytes(4));

        self::administer($root, 'CREATE DATABASE `'.$schema.'`');

        try {
            self::administer($root, "CREATE USER '".$user."'@'%' IDENTIFIED BY 'fresh-not-a-secret'");
            self::administer($root, 'GRANT ALL ON `'.$schema."`.* TO '".$user."'@'%'");
            self::administer($root, 'USE `'.$schema.'`');
            self::administer($root, "SET @docup_app_user = '".$user."'");

            foreach (self::statementsOf(base_path('deploy/mysql/init/30-application-principal.sql')) as $statement) {
                self::administer($root, $statement);
            }

            /** @var list<object> $grants */
            $grants = $root->select("SHOW GRANTS FOR '".$user."'@'%'");
            $text = implode("\n", array_map(static fn (object $row): string => (string) current((array) $row), $grants));

            $this->assertStringContainsString('GRANT ALL PRIVILEGES ON `'.$schema.'`.*', $text);
        } finally {
            self::administer($root, "DROP USER IF EXISTS '".$user."'@'%'");
            self::administer($root, 'DROP DATABASE IF EXISTS `'.$schema.'`');
            DB::purge('hardened_principal_root');
        }
    }

    /** Applying it twice is harmless: an upgrade runbook re-applies it. */
    public function test_the_file_can_be_applied_twice(): void
    {
        $this->hardenedPrincipal();

        $root = $this->rootConnection();

        foreach (self::statementsOf(base_path('deploy/mysql/init/30-application-principal.sql')) as $statement) {
            self::administer($root, $statement);
        }

        $this->assertSame([], SchemaPrivileges::held(DB::connection($this->hardenedConnection)));
    }

    /**
     * 🛑 `docup:doctor` fails while the application's account can change a
     * table's definition, and passes once it cannot.
     *
     * The suite's own account holds ALL, so it is the unhardened case; the
     * probe is the hardened one.
     */
    public function test_doctor_fails_until_the_file_is_applied(): void
    {
        $unhardened = $this->doctorFinding();

        $this->assertSame('fail', $unhardened['status']);
        $this->assertStringContainsString('30-application-principal.sql', $unhardened['detail']);
        $this->assertStringContainsString('ALTER', $unhardened['detail']);
        $this->assertStringContainsString('TRIGGER', $unhardened['detail']);

        $this->hardenedPrincipal();
        DB::setDefaultConnection($this->hardenedConnection);

        try {
            $hardened = $this->doctorFinding();
        } finally {
            DB::setDefaultConnection('mysql');
        }

        $this->assertSame('pass', $hardened['status'], $hardened['detail']);
    }

    /**
     * 🛑 RM-282: on a hardened installation doctor sees the guards.
     *
     * The account must not hold TRIGGER, and MySQL hides a trigger from an
     * account that does not. Doctor read the catalogue itself, so it failed
     * for ever on exactly the installations that had done as they were told.
     */
    public function test_doctor_sees_the_guards_as_the_hardened_account(): void
    {
        $this->hardenedPrincipal();
        $hardened = DB::connection($this->hardenedConnection);

        $this->assertSame(
            [],
            $hardened->select("SELECT 1 FROM information_schema.TRIGGERS WHERE EVENT_OBJECT_TABLE = 'audit_events'"),
            'the premise: the hardened account cannot see a trigger',
        );

        DB::setDefaultConnection($this->hardenedConnection);

        try {
            $finding = $this->doctorFinding('Audit log is append-only');
        } finally {
            DB::setDefaultConnection('mysql');
        }

        $this->assertSame('pass', $finding['status'], $finding['detail']);
    }

    /** And a guard that is not there is still a failure, named. */
    public function test_doctor_names_a_guard_that_is_missing(): void
    {
        DB::partialMock()->shouldReceive('selectOne')->once()->andReturn((object) ['guards' => 'audit_events:UPDATE,audit_anchors:UPDATE,audit_anchors:DELETE']);

        $report = new DoctorReport;
        (new AuditAppendOnlyCheck)->run($report);

        $this->assertSame('fail', $report->results()[0]['status']);
        $this->assertStringContainsString('missing guards (audit_events:DELETE)', $report->results()[0]['detail']);
    }

    /**
     * @param  literal-string  $statement
     * @param  list<mixed>  $bindings
     */
    private function assertDenied(ConnectionInterface $connection, string $statement, array $bindings = []): void
    {
        try {
            $bindings === [] ? $connection->unprepared($statement) : $connection->statement($statement, $bindings);
        } catch (QueryException $refused) {
            $this->assertSame(
                self::PERMISSION_DENIED,
                (int) ($refused->errorInfo[1] ?? 0),
                $statement.' was refused, but not with a permission error: '.$refused->getMessage(),
            );

            return;
        }

        $this->fail('🛑 the application principal was allowed: '.$statement);
    }

    private function insertEvent(ConnectionInterface $connection): string
    {
        $id = Uuid::v7();

        $connection->insert(
            'INSERT INTO `audit_events`
                (`id`, `occurred_at`, `organisation_id`, `sequence`, `actor_id`, `actor_type`, `action`,
                 `subject_type`, `subject_id`, `reason_code`, `rule_id`, `payload`, `prev_hash`, `hash`)
             VALUES (?, ?, NULL, ?, NULL, ?, ?, NULL, NULL, NULL, NULL, ?, NULL, ?)',
            [$id, now()->format('Y-m-d H:i:s.v'), 999_999_999, 'system', 'probe.inserted', '{}', random_bytes(32)],
        );

        return $id;
    }

    private function insertAnchor(ConnectionInterface $connection): string
    {
        $id = Uuid::v7();

        $connection->insert(
            'INSERT INTO `audit_anchors`
                (`id`, `chain_key`, `anchored_on`, `head_hash`, `head_sequence`, `event_count`, `signature`)
             VALUES (?, ?, ?, ?, ?, ?, ?)',
            [$id, random_bytes(16), '2000-01-01', random_bytes(32), 1, 1, random_bytes(32)],
        );

        return $id;
    }

    private function triggerCount(): int
    {
        /** @var object{n: int|string} $row */
        $row = DB::selectOne(
            'SELECT COUNT(*) AS `n` FROM information_schema.TRIGGERS
              WHERE TRIGGER_SCHEMA = DATABASE() AND EVENT_OBJECT_TABLE IN (\'audit_events\', \'audit_anchors\')',
        );

        return (int) $row->n;
    }

    /** @return array{status: string, check: string, detail: string, ref: string} */
    private function doctorFinding(string $check = 'Application cannot alter the audit log'): array
    {
        Artisan::call('docup:doctor', ['--json' => true]);

        /** @var list<array{status: string, check: string, detail: string, ref: string}> $results */
        $results = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);

        foreach ($results as $result) {
            if ($result['check'] === $check) {
                return $result;
            }
        }

        $this->fail('docup:doctor reported no finding called '.$check);
    }
}
