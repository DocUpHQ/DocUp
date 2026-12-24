<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Operations;

use App\Operations\MaintenanceMode;
use App\Operations\MaintenanceWindow;
use App\Operations\PartitionedTable;
use App\Operations\Partitions;
use App\Support\Uuid;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * §10.9's partition-management job, against a real partitioned table.
 *
 * 🛑 No `DatabaseTransactions`, deliberately, and this is the one thing to
 * understand before changing this file. Every statement under test is DDL, and
 * MySQL implicitly commits around DDL — so a transaction wrapper would roll
 * back the rows and leave the schema changed, which is the worst of both and
 * would poison every later test in the run. Instead each test restores the
 * canonical layout in {@see self::tearDown()} and deletes its own rows.
 *
 * The layout is restored by re-applying {@see Partitions::initialPartitions()},
 * which means every run of this file also proves that method emits DDL MySQL
 * accepts — the guard the migrations now depend on.
 */
final class PartitionsTest extends TestCase
{
    /** @var list<PartitionedTable> */
    private array $touched = [];

    private Partitions $partitions;

    protected function setUp(): void
    {
        parent::setUp();

        $this->partitions = $this->app->make(Partitions::class);
    }

    protected function tearDown(): void
    {
        foreach ($this->touched as $table) {
            try {
                DB::table($table->table())->delete();
            } catch (\Throwable) {
                // audit_events refuses DELETE by design (§8.22.1); nothing here inserts into it.
            }

            DB::statement(sprintf(
                'ALTER TABLE `%s` PARTITION BY RANGE COLUMNS(`%s`) (%s)',
                $table->table(),
                $table->column(),
                $this->partitions->initialPartitions($table),
            ));
        }

        $this->touched = [];

        parent::tearDown();
    }

    /** Mark a table as needing its canonical layout restored afterwards. */
    private function touching(PartitionedTable $table): PartitionedTable
    {
        $this->touched[] = $table;

        return $table;
    }

    /** Re-partition a table to an arbitrary layout, to set a test's starting state. */
    private function layout(PartitionedTable $table, string $partitions): void
    {
        $this->touching($table);

        DB::statement(sprintf(
            'ALTER TABLE `%s` PARTITION BY RANGE COLUMNS(`%s`) (%s)',
            $table->table(),
            $table->column(),
            $partitions,
        ));
    }

    /** A minimally valid `access_decisions` row on a given day. */
    private function decision(string $day): void
    {
        DB::table('access_decisions')->insert([
            'id' => Uuid::v7(),
            'decided_on' => $day,
            'decided_at' => $day.' 12:00:00.000',
            'outcome' => 'deny',
            'surface' => 'proxy',
            'status' => 403,
            'reason_code' => 'partition_test',
            'required_level' => 'members',
            'established_level' => 'public',
        ]);
    }

    /**
     * 🛑 The drift guard the migrations now rely on.
     *
     * The horizon used to be a `private const` in each migration, so a fresh
     * install's layout and the layout maintenance expects were two independent
     * statements of the same number. This asserts they are one: immediately
     * after the schema is created, there is nothing for the job to do.
     *
     * If this fails, a fresh installation needs partition maintenance the
     * moment it finishes installing — which also means `doctor` warns on a
     * brand-new install, and an operator learns on day one to ignore it.
     *
     * Each table is laid out afresh first, as its migration does. The live
     * layout dates from whenever this database was migrated or a test last
     * restored it, and `access_decisions` is partitioned by day, so a layout
     * made yesterday is a day short today. This test used to fail on the
     * first run of a day and pass on the re-run (RM-166). That the
     * migrations lay their tables out this way is `ArchitectureTest`'s
     * `a partitioning migration reads the shared layout`.
     */
    public function test_a_fresh_layout_matches_what_maintenance_expects(): void
    {
        foreach (PartitionedTable::all() as $table) {
            $this->layout($table, $this->partitions->initialPartitions($table));

            $survey = $this->partitions->survey($table);

            $this->assertTrue($survey['partitioned'], $table->table().' should be partitioned');
            $this->assertTrue($survey['catch_all'], $table->table().' should have a '.PartitionedTable::CATCH_ALL);
            $this->assertSame([], $survey['missing'], $table->table().': a fresh layout needs no top-up');
            $this->assertSame([], $survey['gaps'], $table->table().': a fresh layout has no gaps');
            $this->assertFalse($survey['catch_all_occupied']);
            $this->assertCount(
                $table->horizon() + 1,
                $survey['partitions'],
                $table->table().': '.$table->horizon().' dated partitions plus the catch-all',
            );
        }
    }

    /**
     * 🛑 The refusal that decides the whole design, asserted against the real
     * server rather than quoted from a comment.
     *
     * `Partitions` cannot use `ADD PARTITION` because MySQL will not append a
     * boundary below the last one, and `MAXVALUE` is the highest there is. If a
     * future MySQL relaxed this, the class could be simpler; until then this
     * test is the reason it is not.
     */
    public function test_mysql_refuses_to_append_a_partition_below_the_catch_all(): void
    {
        $table = $this->touching(PartitionedTable::AccessDecisions);

        $this->expectException(\Throwable::class);

        DB::statement(sprintf(
            "ALTER TABLE `%s` ADD PARTITION (PARTITION `p2099_01_01` VALUES LESS THAN ('2099-01-02'))",
            $table->table(),
        ));
    }

    public function test_the_statement_is_a_reorganise_and_never_an_add(): void
    {
        $statement = $this->partitions->statement(
            PartitionedTable::AccessDecisions,
            ['2027-03-02', '2027-03-03'],
        );

        $this->assertStringContainsString('REORGANIZE PARTITION `pmax` INTO', $statement);
        $this->assertStringNotContainsString('ADD PARTITION', $statement);

        // The new catch-all is last, or the next top-up would be impossible.
        $this->assertStringEndsWith('PARTITION `pmax` VALUES LESS THAN (MAXVALUE))', $statement);

        $this->assertStringContainsString("PARTITION `p2027_03_01` VALUES LESS THAN ('2027-03-02')", $statement);
        $this->assertStringContainsString("PARTITION `p2027_03_02` VALUES LESS THAN ('2027-03-03')", $statement);
    }

    public function test_it_names_a_monthly_partition_for_the_period_not_the_boundary(): void
    {
        /*
         * 🛑 The boundary is the start of the NEXT month, so a partition whose
         * bound is 2027-02-01 is January's. Naming it `p2027_02` would make
         * every partition name a month ahead of the rows it holds, and the
         * mistake only shows up in a retention drop a year later.
         */
        $statement = $this->partitions->statement(PartitionedTable::AuditEvents, ['2027-02-01']);

        $this->assertStringContainsString("PARTITION `p2027_01` VALUES LESS THAN ('2027-02-01')", $statement);
    }

    public function test_it_extends_a_short_horizon(): void
    {
        $table = $this->touching(PartitionedTable::AccessDecisions);
        $today = CarbonImmutable::now('UTC')->startOfDay();

        $this->layout($table, sprintf(
            "PARTITION `%s` VALUES LESS THAN ('%s'), PARTITION `pmax` VALUES LESS THAN (MAXVALUE)",
            $table->partitionName($today),
            $table->boundary($today),
        ));

        $before = $this->partitions->survey($table);
        $this->assertCount($table->horizon() - 1, $before['missing']);

        $result = $this->partitions->maintain($table);

        $this->assertNull($result['alert']);
        $this->assertCount($table->horizon() - 1, $result['added']);

        $after = $this->partitions->survey($table);
        $this->assertSame([], $after['missing'], 'one run should cover the whole horizon');
        $this->assertTrue($after['catch_all'], 'the catch-all must survive its own reorganisation');
    }

    public function test_a_covered_horizon_produces_no_statement(): void
    {
        $result = $this->partitions->maintain(PartitionedTable::AccessDecisions);

        $this->assertNull($result['alert']);
        $this->assertSame([], $result['added']);
        $this->assertNull($result['statement'], 'nothing to do means no DDL at all, not a no-op ALTER');
        $this->assertStringContainsString('horizon covered to', $result['note']);
    }

    public function test_a_dry_run_changes_nothing(): void
    {
        $table = $this->touching(PartitionedTable::AccessDecisions);
        $today = CarbonImmutable::now('UTC')->startOfDay();

        $this->layout($table, sprintf(
            "PARTITION `%s` VALUES LESS THAN ('%s'), PARTITION `pmax` VALUES LESS THAN (MAXVALUE)",
            $table->partitionName($today),
            $table->boundary($today),
        ));

        $result = $this->partitions->maintain($table, dryRun: true);

        $this->assertNotNull($result['statement']);
        $this->assertStringStartsWith('would add', $result['note']);
        $this->assertCount(
            $table->horizon() - 1,
            $this->partitions->survey($table)['missing'],
            'a dry run that changed the layout would be a dry run in name only',
        );
    }

    /**
     * 🛑 The asymmetry the alerting exists for.
     *
     * While the catch-all is empty, extending the horizon copies nothing. Once
     * rows have landed in it, the same statement copies every one of them with
     * writes blocked — `LOCK=NONE` is not available for `REORGANIZE PARTITION`
     * — and that is not a thing a nightly job may start on §10.9's hottest
     * table without being asked.
     */
    public function test_an_occupied_catch_all_defers_and_changes_nothing(): void
    {
        $table = $this->touching(PartitionedTable::AccessDecisions);
        $today = CarbonImmutable::now('UTC')->startOfDay();

        $this->layout($table, sprintf(
            "PARTITION `%s` VALUES LESS THAN ('%s'), PARTITION `pmax` VALUES LESS THAN (MAXVALUE)",
            $table->partitionName($today),
            $table->boundary($today),
        ));

        $this->decision($today->addDays(5)->toDateString());

        $survey = $this->partitions->survey($table);
        $this->assertTrue($survey['catch_all_occupied']);

        $result = $this->partitions->maintain($table, permitRebuild: false);

        $this->assertNotNull($result['alert']);
        $this->assertStringContainsString('maintenance window', $result['alert']);
        $this->assertNull($result['statement'], 'a deferral must not even build the statement it declined to run');
        $this->assertSame([], $result['added']);

        $this->assertCount(
            $table->horizon() - 1,
            $this->partitions->survey($table)['missing'],
            'the layout is untouched, so tomorrow can try again',
        );
    }

    /**
     * 🛑 And the repair itself, which is the only thing that moves rows out of
     * the catch-all. Permitted inside a window, and it must leave the rows in a
     * dated partition — not merely leave them somewhere.
     */
    public function test_inside_a_window_the_occupied_catch_all_is_repaired(): void
    {
        $table = $this->touching(PartitionedTable::AccessDecisions);
        $today = CarbonImmutable::now('UTC')->startOfDay();

        $this->layout($table, sprintf(
            "PARTITION `%s` VALUES LESS THAN ('%s'), PARTITION `pmax` VALUES LESS THAN (MAXVALUE)",
            $table->partitionName($today),
            $table->boundary($today),
        ));

        $stranded = $today->addDays(5);
        $this->decision($stranded->toDateString());

        $result = $this->partitions->maintain($table, permitRebuild: true);

        $this->assertNull($result['alert']);
        $this->assertSame([], $this->partitions->survey($table)['missing']);

        $this->assertFalse(
            $this->partitions->survey($table)['catch_all_occupied'],
            'the whole point of the repair is that the catch-all is empty afterwards',
        );

        /*
         * Counted through the partition itself rather than through a WHERE
         * clause: the claim is about which partition the row is IN, and a date
         * predicate would pass even if the reorganise had left it in the
         * catch-all. `DB::selectOne` rather than a query-builder `raw()`,
         * because the partition name is computed and level 8 wants a
         * literal-string there - rightly, since this is a table identifier.
         */
        /** @var object{landed: int|string}|null $row */
        $row = DB::selectOne(sprintf(
            'SELECT COUNT(*) AS landed FROM `%s` PARTITION (`%s`)',
            $table->table(),
            $table->partitionName($stranded),
        ));

        $this->assertNotNull($row);
        $this->assertSame(1, (int) $row->landed, 'the stranded row must end up in the partition named for its day');
    }

    public function test_a_missing_catch_all_is_an_alert_and_not_a_repair(): void
    {
        $table = $this->touching(PartitionedTable::AccessDecisions);
        $today = CarbonImmutable::now('UTC')->startOfDay();

        $this->layout($table, sprintf(
            "PARTITION `%s` VALUES LESS THAN ('%s')",
            $table->partitionName($today),
            $table->boundary($today),
        ));

        $survey = $this->partitions->survey($table);
        $this->assertFalse($survey['catch_all']);

        $result = $this->partitions->maintain($table, permitRebuild: true);

        $this->assertNotNull($result['alert']);
        $this->assertStringContainsString('FAIL, not degrade', $result['alert']);
        $this->assertNull($result['statement']);

        /*
         * 🛑 Even with a window open. Adding a catch-all means reorganising the
         * highest partition, which holds live rows, and the operator is told
         * rather than having that started for them.
         */
        $this->assertFalse($this->partitions->survey($table)['catch_all']);
    }

    public function test_a_gap_below_coverage_is_reported_rather_than_attempted(): void
    {
        $table = $this->touching(PartitionedTable::AccessDecisions);
        $today = CarbonImmutable::now('UTC')->startOfDay();
        $later = $today->addDays(3);

        // Today and day three, but nothing between: only hand-written DDL does this.
        $this->layout($table, sprintf(
            "PARTITION `%s` VALUES LESS THAN ('%s'), PARTITION `%s` VALUES LESS THAN ('%s'), PARTITION `pmax` VALUES LESS THAN (MAXVALUE)",
            $table->partitionName($today),
            $table->boundary($today),
            $table->partitionName($later),
            $table->boundary($later),
        ));

        $survey = $this->partitions->survey($table);
        $this->assertNotSame([], $survey['gaps']);

        $result = $this->partitions->maintain($table);

        $this->assertNotNull($result['alert']);
        $this->assertStringContainsString('hand-written DDL', $result['alert']);
        $this->assertNull($result['statement'], 'the statement that would fix a gap is ERROR 1493, so it is never issued');
    }

    public function test_the_command_reports_a_covered_installation_and_exits_zero(): void
    {
        $this->assertSame(0, Artisan::call('docup:partitions:maintain'));

        $output = Artisan::output();

        foreach (PartitionedTable::all() as $table) {
            $this->assertStringContainsString($table->table(), $output);
        }
    }

    /**
     * 🛑 Alerting is the other half of the requirement, so a deferral is a
     * FAILURE exit and a logged error — not a line of prose an operator has to
     * be reading at the time.
     */
    public function test_the_command_exits_non_zero_and_logs_when_it_defers(): void
    {
        $table = $this->touching(PartitionedTable::AccessDecisions);
        $today = CarbonImmutable::now('UTC')->startOfDay();

        $this->layout($table, sprintf(
            "PARTITION `%s` VALUES LESS THAN ('%s'), PARTITION `pmax` VALUES LESS THAN (MAXVALUE)",
            $table->partitionName($today),
            $table->boundary($today),
        ));

        $this->decision($today->addDays(5)->toDateString());

        Config::set('docup.operations.maintenance_window', null);

        $logged = [];
        Log::listen(static function (object $message) use (&$logged): void {
            /** @var object{level: string, message: string} $message */
            $logged[] = $message->level.': '.$message->message;
        });

        $this->assertSame(1, Artisan::call('docup:partitions:maintain'));

        $this->assertNotSame([], array_filter(
            $logged,
            static fn (string $line): bool => str_starts_with($line, 'error:')
                && str_contains($line, 'Partition maintenance needs an operator'),
        ), 'an alert that is not logged reaches nobody who is not watching the scheduler');
    }

    public function test_the_json_output_carries_the_posture_and_the_alert_count(): void
    {
        $this->assertSame(0, Artisan::call('docup:partitions:maintain', ['--json' => true, '--dry-run' => true]));

        /** @var array{dry_run: bool, maintenance_window_open: bool, alerts: int, tables: list<array{table: string}>} $json */
        $json = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertTrue($json['dry_run']);
        $this->assertSame(0, $json['alerts']);
        $this->assertCount(count(PartitionedTable::all()), $json['tables']);
    }

    /**
     * 🛑 Maintenance mode is what makes the scheduled run permitted to rebuild,
     * so the command must read it rather than its own flag only.
     */
    public function test_maintenance_mode_permits_the_rebuild_without_a_flag(): void
    {
        $table = $this->touching(PartitionedTable::AccessDecisions);
        $today = CarbonImmutable::now('UTC')->startOfDay();

        $this->layout($table, sprintf(
            "PARTITION `%s` VALUES LESS THAN ('%s'), PARTITION `pmax` VALUES LESS THAN (MAXVALUE)",
            $table->partitionName($today),
            $table->boundary($today),
        ));

        $this->decision($today->addDays(5)->toDateString());

        $mode = $this->app->make(MaintenanceMode::class);

        try {
            $mode->enable('partition repair');

            $this->assertSame(0, Artisan::call('docup:partitions:maintain'));
        } finally {
            $mode->disable();
        }

        $this->assertFalse($this->partitions->survey($table)['catch_all_occupied']);
    }

    /**
     * 🛑 So does the declared window, with the dashboard up. Only maintenance
     * mode was asked, so a repair waiting for DOCUP_MAINTENANCE_WINDOW was
     * deferred every night (RM-804, B31-6).
     */
    public function test_the_declared_window_permits_the_rebuild(): void
    {
        $table = $this->touching(PartitionedTable::AccessDecisions);
        $today = CarbonImmutable::now('UTC')->startOfDay();

        $this->layout($table, sprintf(
            "PARTITION `%s` VALUES LESS THAN ('%s'), PARTITION `pmax` VALUES LESS THAN (MAXVALUE)",
            $table->partitionName($today),
            $table->boundary($today),
        ));

        $this->decision($today->addDays(5)->toDateString());

        $opened = CarbonImmutable::now('UTC')->subMinutes(5);
        config()->set('docup.operations.maintenance_window', strtolower($opened->format('D')).' '.$opened->format('H:i'));
        config()->set('docup.operations.maintenance_window_minutes', 60);
        $this->assertTrue($this->app->make(MaintenanceWindow::class)->open(), 'the premise: the window is open now');

        $this->assertSame(0, Artisan::call('docup:partitions:maintain'));
        $this->assertFalse($this->partitions->survey($table)['catch_all_occupied']);
    }

    public function test_the_catch_all_emptiness_test_is_exact(): void
    {
        /*
         * 🛑 `information_schema.PARTITIONS.TABLE_ROWS` is an InnoDB estimate
         * and reports zero for a partition that holds rows. The decision it
         * would be making is whether to start a write-blocking rebuild, so this
         * asserts the survey sees a row the estimate does not.
         */
        $table = $this->touching(PartitionedTable::AccessDecisions);
        $today = CarbonImmutable::now('UTC')->startOfDay();

        $this->layout($table, sprintf(
            "PARTITION `%s` VALUES LESS THAN ('%s'), PARTITION `pmax` VALUES LESS THAN (MAXVALUE)",
            $table->partitionName($today),
            $table->boundary($today),
        ));

        $this->decision($today->addDays(9)->toDateString());

        /** @var object{TABLE_ROWS: int|string|null}|null $estimate */
        $estimate = DB::selectOne(
            'SELECT TABLE_ROWS FROM information_schema.PARTITIONS
              WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND PARTITION_NAME = ?',
            [DB::connection()->getDatabaseName(), $table->table(), PartitionedTable::CATCH_ALL],
        );

        $this->assertNotNull($estimate);
        $this->assertTrue(
            $this->partitions->survey($table)['catch_all_occupied'],
            'the exact test must see the row whatever the estimate says it is ('.(string) $estimate->TABLE_ROWS.')',
        );
    }
}
