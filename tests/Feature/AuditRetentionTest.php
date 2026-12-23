<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature;

use App\Audit\ActorType;
use App\Audit\Audit;
use App\Audit\AuditRetention;
use App\Operations\MaintenancePrincipal;
use App\Operations\PartitionedTable;
use App\Operations\Partitions;
use App\Support\Uuid;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\AbuseCorpus;
use Tests\TestCase;

/**
 * §20.3's 400-day audit retention, run as §8.22.1's maintenance principal
 * (D2-03).
 *
 * 🛑 No `DatabaseTransactions`. Retention drops partitions on the maintenance
 * connection, and that DDL waits for the metadata lock of any transaction
 * open on the suite's own connection, so a wrapping transaction would hang
 * the test until `lock_wait_timeout`. Instead each test lays out
 * `audit_events` with partitions old enough to expire, and `tearDown()`
 * empties both audit tables and restores the canonical layout, as
 * `PartitionsTest` does.
 *
 * Every test runs at a fixed "now" of 2026-12-10, so the 400-day cutoff is
 * 2025-11-05 and `p2025_09` and `p2025_10` are the expired partitions.
 */
final class AuditRetentionTest extends TestCase
{
    private const string NOW = '2026-12-10 09:00:00';

    private const string LAYOUT = "PARTITION `p2025_09` VALUES LESS THAN ('2025-10-01'),
        PARTITION `p2025_10` VALUES LESS THAN ('2025-11-01'),
        PARTITION `p2025_11` VALUES LESS THAN ('2025-12-01'),
        PARTITION `p2026_12` VALUES LESS THAN ('2027-01-01'),
        PARTITION `pmax` VALUES LESS THAN (MAXVALUE)";

    private ?string $digestPath = null;

    /** Whether a test laid `access_decisions` out for NOW, so tearDown restores it. */
    private bool $decisionsLaidOut = false;

    protected function setUp(): void
    {
        parent::setUp();

        $this->emptyTheLog();

        DB::statement('ALTER TABLE `audit_events` PARTITION BY RANGE COLUMNS(`occurred_at`) ('.self::LAYOUT.')');
    }

    protected function tearDown(): void
    {
        $this->travelBack();
        $this->emptyTheLog();

        $partitions = $this->app->make(Partitions::class);

        DB::statement(sprintf(
            'ALTER TABLE `audit_events` PARTITION BY RANGE COLUMNS(`occurred_at`) (%s)',
            $partitions->initialPartitions(PartitionedTable::AuditEvents),
        ));

        if ($this->decisionsLaidOut) {
            $this->layOutDecisions(null);
            $this->decisionsLaidOut = false;
        }

        if ($this->digestPath !== null && is_file($this->digestPath)) {
            unlink($this->digestPath);
        }

        parent::tearDown();
    }

    /**
     * 🛑 The purge writes a checkpoint into each chain it shortens, then drops
     * the partitions, and the shortened chains still verify.
     */
    public function test_a_purge_is_recorded_in_the_chain_and_still_verifies(): void
    {
        $organisation = Uuid::v7();

        $this->at('2025-09-15', fn () => $this->events(3) + $this->events(2, $organisation));
        $this->at('2025-10-15', fn () => $this->events(2));
        $this->at('2025-11-20', fn () => $this->events(1) + $this->events(1, $organisation));

        $lastPurged = $this->event(null, 5);

        $summary = $this->at(self::NOW, fn () => $this->retention()->run());

        $this->assertSame(['p2025_09', 'p2025_10'], $summary['partitions']);
        $this->assertSame('2025-11-05', $summary['cutoff']);
        $this->assertSame(400, $summary['days']);
        $this->assertSame(2, $summary['chains']);

        $this->assertSame([6, 7], $this->sequences(null), 'seq 1-5 gone; 6 survives; 7 is the checkpoint');
        $this->assertSame([3, 4], $this->sequences($organisation));

        $checkpoint = $this->checkpoint(null);

        $this->assertSame(5, $checkpoint['through_sequence']);
        $this->assertSame(bin2hex($lastPurged->hash), $checkpoint['through_hash']);
        $this->assertSame(['p2025_09', 'p2025_10'], $checkpoint['partitions']);
        $this->assertSame('2025-11-05', $checkpoint['anchors_before']);

        $this->assertSame(2, $this->checkpoint($organisation)['through_sequence']);

        $exit = Artisan::call('docup:audit:verify');
        $output = Artisan::output();

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('starts after sequence 5, removed by retention', $output);
    }

    /**
     * 🛑 A prefix dropped with no checkpoint is still deleted history.
     *
     * The same drop the job performs, done without the record it writes first.
     * The verifier must report it exactly as it reported a deleted row before
     * retention existed, at the first event that survived.
     */
    public function test_a_prefix_dropped_without_a_checkpoint_fails_verification(): void
    {
        AbuseCorpus::expect('data_protection-014');

        $this->at('2025-09-15', fn () => $this->events(3));
        $this->at('2025-11-20', fn () => $this->events(2));

        $this->app->make(Partitions::class)->drop(PartitionedTable::AuditEvents, ['p2025_09']);

        $failures = $this->verifyFailures();

        // Both, as for any deleted row: the numbering jumps, and the survivor's
        // prev_hash names an event that is no longer there.
        $this->assertSame(['sequence gap', 'broken link'], array_column($failures, 'kind'), json_encode($failures, JSON_THROW_ON_ERROR));

        foreach ($failures as $failure) {
            $this->assertSame(4, $failure['sequence']);
            $this->assertSame($this->event(null, 4)->id_text, $failure['event'], 'named at the first survivor');
        }
    }

    /**
     * 🛑 A checkpoint forged without `k_audit` excuses nothing.
     *
     * Anyone holding the application's credentials can INSERT into the log,
     * so they can write a row that says "the prefix was purged". The verifier
     * reads checkpoints before it walks the chain, and the walk then fails
     * the forged row on its own hash. The gap is excused and the run still
     * fails, at the forgery.
     */
    public function test_a_checkpoint_forged_without_the_key_fails_verification(): void
    {
        AbuseCorpus::expect('data_protection-015');

        $this->at('2025-09-15', fn () => $this->events(3));
        $this->at('2025-11-20', fn () => $this->events(2));

        $lastPurged = $this->event(null, 3);

        $this->app->make(Partitions::class)->drop(PartitionedTable::AuditEvents, ['p2025_09']);

        $genuineKey = config('docup.audit.key');
        config()->set('docup.audit.key', 'an-attacker-who-does-not-hold-k_audit');

        $forged = $this->at(self::NOW, fn () => Audit::record(
            AuditRetention::CHECKPOINT,
            ActorType::System,
            reasonCode: 'retention',
            payload: ['through_sequence' => 3, 'through_hash' => bin2hex($lastPurged->hash), 'anchors_before' => '2025-11-05'],
        ));

        config()->set('docup.audit.key', $genuineKey);

        $failures = $this->verifyFailures();

        $this->assertSame(['hash mismatch'], array_column($failures, 'kind'), json_encode($failures, JSON_THROW_ON_ERROR));
        $this->assertSame(strtolower((string) DB::selectOne('SELECT BIN_TO_UUID(?) AS `id`', [$forged])?->id), $failures[0]['event']);
    }

    /**
     * Anchors past the window go with the events they anchor, deleted as the
     * maintenance principal, and the independent digest, which keeps every
     * anchor ever made, still agrees.
     */
    public function test_anchors_are_retired_and_the_digest_still_verifies(): void
    {
        $this->digestPath = storage_path('framework/anchor-digest-'.bin2hex(random_bytes(6)).'.jsonl');
        config()->set('docup.audit.anchor_digest', $this->digestPath);

        $this->at('2025-09-15', fn () => $this->events(2));
        $this->at('2025-11-20', fn () => $this->events(1));

        foreach (['2025-09-15', '2025-10-31', '2025-11-20'] as $day) {
            $this->assertSame(0, Artisan::call('docup:audit:anchor', ['--date' => $day]), Artisan::output());
        }

        $summary = $this->at(self::NOW, fn () => $this->retention()->run());

        $this->assertSame(2, $summary['anchors']);
        $this->assertSame(['2025-11-20'], DB::table('audit_anchors')->orderBy('anchored_on')->pluck('anchored_on')->all());

        $exit = Artisan::call('docup:audit:verify');
        $output = Artisan::output();

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('agree with the independent digest', $output);
    }

    /**
     * 🛑 Without a checkpoint, an anchor missing from the database is still the
     * deletion the digest exists to catch.
     */
    public function test_an_anchor_deleted_without_a_checkpoint_is_still_reported(): void
    {
        $this->digestPath = storage_path('framework/anchor-digest-'.bin2hex(random_bytes(6)).'.jsonl');
        config()->set('docup.audit.anchor_digest', $this->digestPath);

        $this->at('2025-11-20', fn () => $this->events(2));
        Artisan::call('docup:audit:anchor', ['--date' => '2025-11-20']);

        MaintenancePrincipal::connection()->table('audit_anchors')->delete();

        $this->assertContains('🛑 anchor missing from the database', array_column($this->verifyFailures(), 'kind'));
    }

    /**
     * 🛑 The checkpoint is written first, so a drop that fails leaves a log
     * that still verifies.
     *
     * Here the maintenance principal cannot even connect. The checkpoint is
     * in the chain, the prefix is all still present, and the verifier never
     * consults a checkpoint while the events it describes are still there.
     */
    public function test_a_refused_drop_leaves_a_log_that_verifies(): void
    {
        $this->at('2025-09-15', fn () => $this->events(3));
        $this->at('2025-11-20', fn () => $this->events(1));

        $password = config('database.connections.'.MaintenancePrincipal::CONNECTION.'.password');

        config()->set('database.connections.'.MaintenancePrincipal::CONNECTION.'.password', 'not-the-password');
        DB::purge(MaintenancePrincipal::CONNECTION);

        try {
            $this->at(self::NOW, fn () => $this->retention()->run());
            $this->fail('the drop was expected to be refused');
        } catch (QueryException) {
            // The maintenance principal was refused, which is the point.
        } finally {
            config()->set('database.connections.'.MaintenancePrincipal::CONNECTION.'.password', $password);
            DB::purge(MaintenancePrincipal::CONNECTION);
        }

        $this->assertSame([1, 2, 3, 4, 5], $this->sequences(null), 'nothing dropped; the checkpoint is seq 5');
        $this->assertSame(0, Artisan::call('docup:audit:verify'), Artisan::output());
    }

    /** A dry run reports the same plan and changes nothing. */
    public function test_a_dry_run_changes_nothing(): void
    {
        $this->at('2025-09-15', fn () => $this->events(2));

        $summary = $this->at(self::NOW, fn () => $this->retention()->run(dryRun: true));

        $this->assertSame(['p2025_09', 'p2025_10'], $summary['partitions']);
        $this->assertTrue($summary['dry_run']);
        $this->assertSame([1, 2], $this->sequences(null));
        $this->assertContains('p2025_09', $this->partitionNames());
    }

    /**
     * 🛑 `docup:partitions:maintain` runs retention after the horizon, so the
     * scheduled job is the one that retires the audit log.
     */
    public function test_the_scheduled_job_runs_it(): void
    {
        $this->at('2025-09-15', fn () => $this->events(2));
        $this->at('2025-11-20', fn () => $this->events(1));

        $this->travelTo(CarbonImmutable::parse(self::NOW, 'UTC'));

        /*
         * The job surveys every partitioned table at the clock it runs under,
         * and here that clock is NOW. Migrations lay `access_decisions` out a
         * day at a time from the real date, so once the real date passed NOW
         * the travelled day sat below that table's coverage, and the job
         * rightly reported a gap: the gate failed on every run from
         * 2026-12-11. Laid out from NOW, the table is what a real night at
         * NOW finds, whatever the date the suite runs on.
         */
        $this->decisionsLaidOut = true;
        $this->layOutDecisions(CarbonImmutable::parse(self::NOW, 'UTC'));

        $exit = Artisan::call('docup:partitions:maintain', ['--json' => true]);

        /** @var array{audit_retention: array{partitions: list<string>}|null, alerts: int} $report */
        $report = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame(0, $exit);
        $this->assertSame(['p2025_09', 'p2025_10'], $report['audit_retention']['partitions'] ?? null);
        $this->assertNotContains('p2025_09', $this->partitionNames());
    }

    /**
     * Run a callback at a moment, then return to the fixed present.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function at(string $moment, callable $callback): mixed
    {
        $this->travelTo(CarbonImmutable::parse($moment.(strlen($moment) === 10 ? ' 10:00:00' : ''), 'UTC'));

        try {
            return $callback();
        } finally {
            $this->travelTo(CarbonImmutable::parse(self::NOW, 'UTC'));
        }
    }

    /** Record some events in one chain. @return int the count, so calls can be summed */
    private function events(int $count, ?string $organisation = null): int
    {
        for ($i = 0; $i < $count; $i++) {
            Audit::record('retention.probe', ActorType::System, organisationId: $organisation);
        }

        return $count;
    }

    /** Lay `access_decisions` out from a moment, or from the real date when null, as a migration would. */
    private function layOutDecisions(?CarbonImmutable $from): void
    {
        $table = PartitionedTable::AccessDecisions;

        DB::statement(sprintf(
            'ALTER TABLE `%s` PARTITION BY RANGE COLUMNS(`%s`) (%s)',
            $table->table(),
            $table->column(),
            $this->app->make(Partitions::class)->initialPartitions($table, $from),
        ));
    }

    private function retention(): AuditRetention
    {
        return $this->app->make(AuditRetention::class);
    }

    /** @return object{id_text: string, hash: string} */
    private function event(?string $organisation, int $sequence): object
    {
        /** @var object{id_text: string, hash: string} $row */
        $row = DB::selectOne(
            'SELECT `id_text`, `hash` FROM `audit_events` WHERE `chain_key` = ? AND `sequence` = ?',
            [$organisation ?? str_repeat("\x00", 16), $sequence],
        );

        return $row;
    }

    /** @return list<int> */
    private function sequences(?string $organisation): array
    {
        $sequences = [];

        foreach (DB::table('audit_events')->where('chain_key', $organisation ?? str_repeat("\x00", 16))->orderBy('sequence')->pluck('sequence') as $sequence) {
            $sequences[] = is_numeric($sequence) ? (int) $sequence : -1;
        }

        return $sequences;
    }

    /** @return array<string, mixed> */
    private function checkpoint(?string $organisation): array
    {
        /** @var object{payload: string} $row */
        $row = DB::table('audit_events')
            ->where('chain_key', $organisation ?? str_repeat("\x00", 16))
            ->where('action', AuditRetention::CHECKPOINT)
            ->orderByDesc('sequence')
            ->first(['payload']);

        /** @var array<string, mixed> $payload */
        $payload = json_decode($row->payload, true, 512, JSON_THROW_ON_ERROR);

        return $payload;
    }

    /** @return list<array{chain: string, event: string|null, sequence: int|null, kind: string, detail: string}> */
    private function verifyFailures(): array
    {
        $exit = Artisan::call('docup:audit:verify', ['--json' => true]);

        /** @var array{failures: list<array{chain: string, event: string|null, sequence: int|null, kind: string, detail: string}>} $report */
        $report = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame(1, $exit, 'verify must fail');

        return $report['failures'];
    }

    /** @return list<string> */
    private function partitionNames(): array
    {
        /** @var list<object{name: string}> $rows */
        $rows = DB::select(
            'SELECT `PARTITION_NAME` AS `name` FROM information_schema.PARTITIONS
              WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = ? ORDER BY `PARTITION_ORDINAL_POSITION`',
            ['audit_events'],
        );

        return array_map(static fn (object $row): string => $row->name, $rows);
    }

    /**
     * Both audit tables, emptied as the suite's own account. `TRUNCATE` is a
     * drop-and-recreate, so it neither meets the row triggers nor leaves a
     * gap behind for the next test to trip over.
     */
    private function emptyTheLog(): void
    {
        DB::statement('TRUNCATE TABLE `audit_events`');
        DB::statement('TRUNCATE TABLE `audit_anchors`');
        DB::statement('TRUNCATE TABLE `audit_chain_heads`');
    }
}
