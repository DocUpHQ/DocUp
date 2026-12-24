<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Operations;

use App\Operations\ContractLedger;
use App\Operations\MaintenanceMode;
use App\Operations\ReleaseLine;
use App\Operations\SchemaChangeKind;
use App\Operations\UpgradePlan;
use App\Support\Uuid;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Tests\Support\HardenedPrincipal;
use Tests\TestCase;
use Tests\Unit\Operations\SchemaChangeTest;

/**
 * §15.3's `docup:upgrade` and §10.9's expand/contract rule.
 *
 * The rule is the interesting half. It says "no destructive migration in the
 * same release as the code that stops using the column", and the reason is
 * rollback: migrations here are forward-only, so an operator undoing an upgrade
 * re-pulls the previous image and that image's code meets the new schema. A
 * column dropped in the same release as the code change makes the rollback path
 * crash, leaving §15.2's restore - and every write since the backup - as the only
 * way back.
 */
final class UpgradePlanTest extends TestCase
{
    use HardenedPrincipal;
    use RefreshDatabase;

    private ?string $directory = null;

    /**
     * 🛑 Every probe table this file stages, dropped.
     *
     * `RefreshDatabase` wraps each test in a transaction, and MySQL's DDL
     * auto-commits — so a `Schema::create` inside a staged migration SURVIVES
     * the rollback and stays in the schema for every test that runs
     * afterwards. It has happened: `upgrade_window_probe` outlived
     * this file and failed §8.22.7's column-coverage test
     * (`Tests\Feature\DataProtection\ColumnCoverageTest`) two suites later,
     * with two unclassified columns and no hint of where they came from.
     *
     * 🛑 Written as prose rather than an `{@see}` tag deliberately:
     * Pint's `fully_qualified_strict_types` converts such a tag into a real
     * `use` import, which is how this very edit first failed.
     *
     * 🛑 CI did not catch it and could not: the classification check runs as
     * its own job against a fresh database, so the pollution and the assertion
     * never met. This is precisely what the full serial suite at a phase gate
     * is for, and the only kind of bug it can find.
     *
     * Named explicitly rather than pattern-matched on `upgrade_%`: a drop
     * driven by a `LIKE` over the live schema is one typo away from taking a
     * real table with it.
     */
    private const array PROBE_TABLES = [
        'upgrade_plan_probe',
        'upgrade_dry_run_probe',
        'upgrade_happy_probe',
        'upgrade_window_probe',
        'upgrade_owner_probe',
    ];

    protected function tearDown(): void
    {
        /*
         * A failed upgrade leaves the dashboard in maintenance on purpose, and
         * the flag is a file in storage/: cleared here, so a test run alone or
         * last does not leave the checkout answering 503 (RM-771, B60-5).
         */
        app(MaintenanceMode::class)->disable();

        if ($this->directory !== null && File::isDirectory($this->directory)) {
            File::deleteDirectory($this->directory);
        }

        $this->directory = null;

        $this->dropProbeTables();

        $this->dropHardenedPrincipal();

        parent::tearDown();
    }

    /**
     * Drop the probe tables a staged migration really created, and only those.
     *
     * 🛑 MySQL commits implicitly on any DDL, `DROP TABLE IF EXISTS` on a
     * missing table included. A test that ends with its transaction committed
     * makes `RefreshDatabase` rebuild the whole schema before the next test
     * (`RefreshDatabase::beginDatabaseTransaction()` checks `inTransaction()`
     * as the test ends). Dropping unconditionally therefore made every test in
     * this file pay for a full `migrate:fresh`. Measured once, that was 23
     * rebuilds: 2,188 s of the local suite's 4,072 s of test time.
     *
     * `hasTable()` is a SELECT on information_schema and commits nothing, so
     * only the three tests that really migrate now leave a rebuild behind.
     */
    private function dropProbeTables(): void
    {
        foreach (self::PROBE_TABLES as $table) {
            if (Schema::hasTable($table)) {
                Schema::drop($table);
            }
        }
    }

    /**
     * The clean-up above keeps a test's transaction when it migrated nothing.
     * Put back the unconditional drop and this fails, rather than the suite
     * quietly costing half an hour again.
     */
    public function test_cleaning_up_after_a_test_that_migrated_nothing_keeps_its_transaction(): void
    {
        $this->assertTrue(DB::connection()->getPdo()->inTransaction(), 'RefreshDatabase opened one');

        $this->dropProbeTables();

        $this->assertTrue(
            DB::connection()->getPdo()->inTransaction(),
            'no probe table existed, so nothing was dropped and nothing was committed',
        );
    }

    /**
     * 🛑 Building a plan writes nothing, which is what makes it safe to run
     * against a production installation before deciding anything.
     *
     * Asserted with a `create table` rather than with the drop the rest of this
     * file uses: if `pretend()` ever did execute, this leaves a stray table
     * behind, while the same test written around a drop would destroy a column
     * to tell us so.
     */
    public function test_building_a_plan_changes_no_schema(): void
    {
        $this->stage(<<<'PHP'
        Schema::create('upgrade_plan_probe', function (Blueprint $table): void {
            $table->uuidKey();
        });
        PHP);

        config()->set('docup.release', '1.4.0');

        $plan = UpgradePlan::build($this->migrator());

        $this->assertSame([SchemaChangeKind::Create], array_map(
            static fn ($change) => $change->kind,
            $plan->changes,
        ));

        $this->assertFalse(
            DB::getSchemaBuilder()->hasTable('upgrade_plan_probe'),
            '🛑 a pre-flight check that changed the schema would be its own counter-example',
        );
    }

    /**
     * 🛑 The rule firing: a column dropped with nothing declared is refused.
     *
     * This is the test that would fail if the expand/contract rule were
     * removed, and the one §10.9 is bought with.
     */
    public function test_an_undeclared_contraction_refuses_the_upgrade(): void
    {
        $this->stage(<<<'PHP'
        Schema::table('projects', function (Blueprint $table): void {
            $table->dropColumn('slug');
        });
        PHP);

        config()->set('docup.release', '1.4.0');

        $plan = UpgradePlan::build($this->migrator());

        $this->assertSame(['projects.slug'], $plan->contractions()[0]->removes);

        $refusals = implode("\n", $plan->refusals());

        $this->assertStringContainsString('projects.slug', $refusals);
        $this->assertStringContainsString('ContractLedger', $refusals, 'the refusal says where to declare it');
        $this->assertStringContainsString('§10.9', $refusals, 'and cites the rule');
    }

    /**
     * 🛑 A renamed column, as Laravel compiles it for this project's MySQL,
     * is a contraction the ledger must cover. On 8.0.3 and later it is
     * `rename column … to …`, which was an unrecognised statement and
     * applied with a warning (RM-804, B32-3).
     */
    public function test_a_renamed_column_on_mysql_8_is_a_contraction(): void
    {
        $this->stage(<<<'PHP'
        Schema::table('projects', function (Blueprint $table): void {
            $table->renameColumn('slug', 'handle');
        });
        PHP);

        config()->set('docup.release', '1.4.0');

        $plan = UpgradePlan::build($this->migrator());

        $this->assertSame([['projects.slug']], array_map(static fn ($change): array => $change->removes, $plan->contractions()));
        $this->assertStringContainsString('projects.slug', implode("\n", $plan->refusals()));
    }

    /**
     * 🛑 An unrecognised statement refuses the upgrade. It was printed as a
     * warning and then applied (RM-804, B32-3).
     */
    public function test_an_unrecognised_statement_refuses_the_upgrade(): void
    {
        $this->stage(<<<'PHP'
        DB::statement('alter table `projects` discard tablespace');
        PHP);

        config()->set('docup.release', '1.4.0');

        $this->assertStringContainsString('unrecognised statement', implode("\n", UpgradePlan::build($this->migrator())->refusals()));
    }

    /** The command refuses on the same grounds, and refuses before it migrates. */
    public function test_the_command_refuses_and_migrates_nothing(): void
    {
        $this->stage(<<<'PHP'
        Schema::table('projects', function (Blueprint $table): void {
            $table->dropColumn('slug');
        });
        PHP);

        config()->set('docup.release', '1.4.0');

        $exit = Artisan::call('docup:upgrade', ['--confirm' => true]);

        $this->assertSame(1, $exit, 'an undeclared contraction is a failure exit');
        $this->assertTrue(
            DB::getSchemaBuilder()->hasColumn('projects', 'slug'),
            '🛑 refused means nothing ran, not that it ran and complained',
        );
    }

    /**
     * 🛑 A dry run by default.
     *
     * An operator who types `docup:upgrade` to find out what it would do must
     * not have it done to them.
     */
    public function test_it_is_a_dry_run_without_confirm(): void
    {
        $this->stage(<<<'PHP'
        Schema::create('upgrade_dry_run_probe', function (Blueprint $table): void {
            $table->uuidKey();
        });
        PHP);

        config()->set('docup.release', '1.4.0');

        $this->assertSame(0, Artisan::call('docup:upgrade'));
        $this->assertFalse(DB::getSchemaBuilder()->hasTable('upgrade_dry_run_probe'));
    }

    /**
     * 🛑 D2-03: the hardened application account is refused before
     * maintenance mode, not by the first `ALTER`.
     *
     * Once `30-application-principal.sql` is applied the application's own
     * account cannot change a table's definition, so it cannot migrate either.
     * MySQL does not roll DDL back, so a run left to fail at its first
     * statement would hold the window open over a schema nothing has verified.
     */
    public function test_the_hardened_application_account_is_refused_before_anything_starts(): void
    {
        $this->stage(<<<'PHP'
        Schema::create('upgrade_owner_probe', function (Blueprint $table): void {
            $table->uuidKey();
        });
        PHP);

        config()->set('docup.release', '1.4.0');

        $this->hardenedPrincipal();
        DB::setDefaultConnection($this->hardenedConnection);

        try {
            $refusals = implode("\n", UpgradePlan::build($this->migrator())->refusals());
            $exit = Artisan::call('docup:upgrade', ['--confirm' => true]);
        } finally {
            DB::setDefaultConnection('mysql');
        }

        $this->assertStringContainsString('lacks ALTER, CREATE, DROP, INDEX, REFERENCES', $refusals);
        $this->assertStringContainsString('30-application-principal.sql', $refusals);
        $this->assertStringContainsString('as the database\'s owner', $refusals);
        $this->assertSame(1, $exit);
        $this->assertFalse($this->app->make(MaintenanceMode::class)->active(), 'refused before the window opened');
        $this->assertFalse(DB::getSchemaBuilder()->hasTable('upgrade_owner_probe'));
    }

    /**
     * With nothing pending the same account is not refused. A dry run and an
     * empty upgrade need no DDL, and refusing them would make the hardened
     * installation unable to ask what an upgrade would do.
     */
    public function test_the_hardened_account_is_not_refused_when_nothing_is_pending(): void
    {
        config()->set('docup.release', '1.4.0');

        $this->hardenedPrincipal();
        DB::setDefaultConnection($this->hardenedConnection);

        try {
            $plan = UpgradePlan::build($this->migrator());
        } finally {
            DB::setDefaultConnection('mysql');
        }

        $this->assertSame([], $plan->missingPrivileges);
        $this->assertSame([], $plan->refusals());
    }

    /**
     * 🛑 `--strict` is what CI runs: a warning there is a failure.
     *
     * An operator gets to read a hot-table warning and decide. The project does
     * not: a release that needs a human to shrug at it before it installs is a
     * release that has not been finished.
     */
    public function test_strict_turns_a_hot_table_warning_into_a_refusal(): void
    {
        $this->stage(<<<'PHP'
        Schema::table('audit_events', function (Blueprint $table): void {
            $table->string('upgrade_probe', 10)->nullable()->change();
        });
        PHP);

        config()->set('docup.release', '1.4.0');

        $plan = UpgradePlan::build($this->migrator());

        $this->assertNotSame([], $plan->blocking(), 'a modify on a hot table is reported');
        $this->assertSame([], $plan->refusals(), 'but it is not itself a refusal');

        $this->assertSame(0, Artisan::call('docup:upgrade'));
        $this->assertSame(1, Artisan::call('docup:upgrade', ['--strict' => true]));
    }

    /** The warning carries the row estimate an operator needs to judge it. */
    public function test_a_hot_table_warning_names_the_table_and_its_size(): void
    {
        $this->stage(<<<'PHP'
        Schema::table('build_steps', function (Blueprint $table): void {
            $table->string('upgrade_probe', 10)->nullable()->change();
        });
        PHP);

        config()->set('docup.release', '1.4.0');

        $warnings = implode("\n", UpgradePlan::build($this->migrator())->warnings());

        $this->assertStringContainsString('build_steps', $warnings);
        $this->assertStringContainsString('rows', $warnings);
        $this->assertStringContainsString('ALGORITHM=INSTANT', $warnings, '🛑 §10.9 says to prefer it');
    }

    /** An unsupported jump is refused before any statement is considered. */
    public function test_an_unsupported_jump_is_refused(): void
    {
        $this->record('1.2.0');

        config()->set('docup.release', '1.9.0');

        $refusals = implode("\n", UpgradePlan::build($this->migrator())->refusals());

        $this->assertStringContainsString('7 minor versions', $refusals);
        $this->assertStringContainsString('1.4', $refusals, 'the next hop is named');
    }

    /** A supported jump on the same history is not refused. */
    public function test_a_supported_jump_is_not_refused(): void
    {
        $this->record('1.2.0');

        config()->set('docup.release', '1.4.0');

        $this->assertSame([], UpgradePlan::build($this->migrator())->refusals());
    }

    /**
     * 🛑 An upgrade that started and never finished blocks the next one.
     *
     * A `running` row means a process died between the first statement and the
     * last, so the schema is in a state nothing has verified. Upgrading again
     * over it would run the remaining migrations against a schema whose actual
     * shape nobody knows.
     */
    public function test_an_unfinished_upgrade_blocks_the_next(): void
    {
        DB::table('schema_releases')->insert([
            'id' => Uuid::v7(),
            'release' => '1.3.0',
            'outcome' => 'running',
            'migrations_run' => 0,
            'started_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        config()->set('docup.release', '1.4.0');

        $refusals = implode("\n", UpgradePlan::build($this->migrator())->refusals());

        $this->assertStringContainsString('never recorded an outcome', $refusals);
        $this->assertStringContainsString('restore from backup', $refusals);
    }

    /**
     * 🛑 An unstamped build is refused, because the jump rule has nothing to
     * compare against and inventing a version would make it compare a real
     * release to a number this code made up.
     */
    public function test_an_unstamped_build_is_refused(): void
    {
        config()->set('docup.release', null);

        $refusals = implode("\n", UpgradePlan::build($this->migrator())->refusals());

        $this->assertStringContainsString('no release stamp', $refusals);

        // And it says where a stamp comes from, which the old refusal got wrong (RM-261).
        $this->assertStringContainsString('RELEASE file', $refusals);
        $this->assertStringNotContainsString('DOCUP_RELEASE', $refusals);

        config()->set('docup.release', 'nightly');

        $this->assertStringContainsString(
            'not a MAJOR.MINOR.PATCH',
            implode("\n", UpgradePlan::build($this->migrator())->refusals()),
        );
    }

    /**
     * The first run has no recorded release, and that is a note, not a refusal.
     *
     * Every existing installation is in this state the first time it runs this
     * command. A refusal would make the feature unable to be adopted.
     */
    public function test_a_first_run_is_noted_rather_than_refused(): void
    {
        config()->set('docup.release', '1.4.0');

        $plan = UpgradePlan::build($this->migrator());

        $this->assertNull($plan->from);
        $this->assertSame([], $plan->refusals());
        $this->assertStringContainsString('no previous release is recorded', implode("\n", $plan->notes()));

        /*
         * 🛑 A note and not a warning, so `--strict` still passes. As a warning
         * this made `--strict` fail on every fresh database, which is how a
         * strict mode stops being run rather than being fixed.
         */
        $this->assertSame([], $plan->warnings());
        $this->assertSame(0, Artisan::call('docup:upgrade', ['--strict' => true]));
    }

    /**
     * 🛑 The declared unanalysable migration is a note, not a warning.
     *
     * It is declared, reviewed, and unfixable by the mechanism, so making it
     * a warning would mean `--strict` could never pass on this project.
     */
    public function test_a_declared_unanalysable_migration_does_not_trip_strict(): void
    {
        config()->set('docup.release', '1.4.0');

        $unanalysable = UpgradePlan::unanalysableIn($this->migrator(), [database_path('migrations')]);

        $this->assertNotSame([], $unanalysable, 'there is one, and this test is about it');
        $this->assertSame([], UpgradePlan::build($this->migrator())->warnings());
    }

    /**
     * 🛑 The deprecation window, over entries that do not exist.
     *
     * One minor between deprecation and removal is refused; two is permitted.
     * §8.1.11's two-minor policy applied to the schema, at its boundary.
     */
    public function test_the_deprecation_window_is_two_minors(): void
    {
        $tooSoon = ContractLedger::assess('projects.slug', [
            'deprecated_in' => '1.3.0',
            'removed_in' => '1.4.0',
            'why' => 'test',
        ], ReleaseLine::parse('1.4.0'));

        $this->assertNotNull($tooSoon);
        $this->assertStringContainsString('window of 1 minor', $tooSoon);

        $this->assertNull(ContractLedger::assess('projects.slug', [
            'deprecated_in' => '1.2.0',
            'removed_in' => '1.4.0',
            'why' => 'test',
        ], ReleaseLine::parse('1.4.0')));
    }

    /** An entry that names a different release than the one running is refused. */
    public function test_an_entry_for_another_release_does_not_permit_this_one(): void
    {
        $refusal = ContractLedger::assess('projects.slug', [
            'deprecated_in' => '1.2.0',
            'removed_in' => '1.4.0',
            'why' => 'test',
        ], ReleaseLine::parse('1.5.0'));

        $this->assertNotNull($refusal);
        $this->assertStringContainsString('declared as removed in 1.4.0', $refusal);
    }

    /** The committed ledger is well-formed, checked at the commit that writes it. */
    public function test_the_ledger_audits_clean(): void
    {
        $this->assertSame([], ContractLedger::audit());
    }

    /**
     * 🛑 Every statement this project's migrations would run is classified.
     *
     * The authoring-time half of the rule, and it needs no database of its own
     * because `pretend()` never executes: a migration that ran months ago still
     * reports the SQL it would run. An `Unknown` here means the classifier has
     * met something nobody taught it, which is caught now rather than by the
     * operator whose upgrade it refuses.
     */
    public function test_the_whole_migration_history_classifies(): void
    {
        $statements = UpgradePlan::statementsIn($this->migrator(), [database_path('migrations')]);

        $this->assertGreaterThan(200, count($statements), 'the real migration set was walked');

        $unknown = array_values(array_filter(
            $statements,
            static fn ($change): bool => $change->kind === SchemaChangeKind::Unknown,
        ));

        $this->assertSame([], array_map(
            static fn ($change): string => $change->migration.': '.$change->sql,
            $unknown,
        ), '🛑 an unclassified statement fails closed, so it would refuse every upgrade');
    }

    /**
     * 🛑 And the migrations that cannot be pretended at all are the declared ones.
     *
     * `select` returns nothing while pretending, so a migration that reads the
     * database to decide what to do refuses. One migration in this project does
     * that - it reads `SHOW COLLATION` to turn MariaDB away - and it is declared
     * with its reason. This asserts the declared list is exactly the failing
     * set, in both directions: a new unanalysable migration fails here, and so
     * does a stale declaration for one that has since become analysable.
     */
    public function test_only_the_declared_migrations_cannot_be_analysed(): void
    {
        $unanalysable = UpgradePlan::unanalysableIn($this->migrator(), [database_path('migrations')]);

        $found = array_keys($unanalysable);
        $declared = array_keys(UpgradePlan::UNANALYSABLE);

        sort($found);
        sort($declared);

        $this->assertSame(
            $declared,
            $found,
            '🛑 declare it in UpgradePlan::UNANALYSABLE with its reason, or make it pretendable',
        );
    }

    /**
     * Every statement of the one unanalysable migration is a rewrite or a read.
     *
     * The declaration claims it "removes nothing". This checks the claim
     * against the statements it does emit before it refuses, so the
     * declaration is not merely an assertion somebody typed.
     */
    public function test_the_declared_exception_removes_nothing(): void
    {
        $statements = UpgradePlan::statementsIn($this->migrator(), [database_path('migrations')]);

        foreach ($statements as $change) {
            if (! array_key_exists($change->migration, UpgradePlan::UNANALYSABLE)) {
                continue;
            }

            $this->assertNotSame(
                SchemaChangeKind::Contract,
                $change->kind,
                $change->migration.' removes something: '.$change->sql,
            );
        }
    }

    /**
     * 🛑 ...and none of them removes anything the ledger has not declared.
     *
     * At 1.0 nothing has been removed, so this asserts an empty set against an
     * empty ledger. It is written now rather than at the first removal because
     * the first removal is exactly when a rule invented on the spot gets bent
     * to fit the change that prompted it.
     */
    public function test_the_migration_history_removes_nothing_undeclared(): void
    {
        $statements = UpgradePlan::statementsIn($this->migrator(), [database_path('migrations')]);

        $removals = [];

        foreach ($statements as $change) {
            if ($change->kind === SchemaChangeKind::Contract) {
                $removals = [...$removals, ...$change->removes];
            }
        }

        $undeclared = array_values(array_filter(
            array_unique($removals),
            static fn (string $target): bool => ContractLedger::entry($target) === null,
        ));

        $this->assertSame([], $undeclared, '🛑 declare it in ContractLedger::ENTRIES, two minors after the code stopped using it');
    }

    /**
     * The whole thing working: a clean upgrade runs, records itself and returns
     * the dashboard to service.
     *
     * Every other test here is a refusal. This is the one that would notice if
     * the command refused everything, which a pre-flight with a bug in it does
     * while looking extremely diligent.
     */
    public function test_a_clean_upgrade_runs_records_itself_and_lifts_maintenance(): void
    {
        $this->record('1.3.0');
        $this->stage(<<<'PHP'
        Schema::create('upgrade_happy_probe', function (Blueprint $table): void {
            $table->uuidKey();
        });
        PHP);

        config()->set('docup.release', '1.4.0');

        $this->assertSame(0, Artisan::call('docup:upgrade', ['--confirm' => true]));
        $this->assertTrue(DB::getSchemaBuilder()->hasTable('upgrade_happy_probe'), 'the migration ran');

        $recorded = DB::table('schema_releases')->where('release', '1.4.0')->first();

        $this->assertNotNull($recorded);
        $this->assertSame('succeeded', $recorded->outcome);
        $this->assertSame('1.3.0', $recorded->previous_release, 'where it came from is recorded');
        $this->assertNotNull($recorded->finished_at);

        $this->assertFalse(
            app(MaintenanceMode::class)->active(),
            'a successful upgrade returns the dashboard to service',
        );

        /* And the next upgrade can now see what this one landed on. */
        config()->set('docup.release', '1.5.0');

        $this->assertSame('1.4.0', (string) UpgradePlan::build($this->migrator())->from);
    }

    /**
     * 🛑 A failed upgrade leaves maintenance mode ON, deliberately.
     *
     * The schema is in a state nothing has verified, so returning the dashboard
     * to service would let it write to a shape nobody knows. Documentation
     * keeps serving throughout, which is the whole point of §15.3's maintenance
     * mode - so leaving the window open costs readers nothing.
     *
     * The staged migration passes the pre-flight and then fails for real:
     * `pretend()` does not execute, so creating a table that already exists is
     * invisible until `migrate` tries it. That is a fair model of the thing
     * this behaviour exists for - a migration that only fails against real
     * data.
     */
    public function test_a_failed_upgrade_keeps_the_dashboard_down_and_records_the_failure(): void
    {
        $this->stage(<<<'PHP'
        Schema::create('projects', function (Blueprint $table): void {
            $table->uuidKey();
        });
        PHP);

        config()->set('docup.release', '1.4.0');

        $this->assertSame(1, Artisan::call('docup:upgrade', ['--confirm' => true]));

        $recorded = DB::table('schema_releases')->where('release', '1.4.0')->first();

        $this->assertNotNull($recorded, 'the attempt is in the log');
        $this->assertSame('failed', $recorded->outcome);
        $this->assertNotNull($recorded->detail, 'with the reason');

        $this->assertTrue(
            app(MaintenanceMode::class)->active(),
            '🛑 the dashboard stays down until somebody has looked at the schema',
        );
    }

    /**
     * 🛑 ...but an upgrade does not lift a window the operator opened themselves.
     *
     * Somebody who turned maintenance mode on before upgrading did it for a
     * reason this command cannot see. Ending a successful run by lifting it
     * would put a dashboard back into service that a human had deliberately
     * taken out of it.
     */
    public function test_a_window_the_operator_opened_is_left_open(): void
    {
        $maintenance = app(MaintenanceMode::class);
        $maintenance->enable('Operator is working', 900);

        $this->stage(<<<'PHP'
        Schema::create('upgrade_window_probe', function (Blueprint $table): void {
            $table->uuidKey();
        });
        PHP);

        config()->set('docup.release', '1.4.0');

        $this->assertSame(0, Artisan::call('docup:upgrade', ['--confirm' => true]));
        $this->assertTrue($maintenance->active(), 'the operator lifts their own window');

        $state = $maintenance->state();

        $this->assertIsArray($state);
        $this->assertSame('Operator is working', $state['reason'], 'and their reason is untouched');

        $maintenance->disable();
    }

    /** Record a succeeded upgrade, so the plan has a release to jump from. */
    private function record(string $release): void
    {
        DB::table('schema_releases')->insert([
            'id' => Uuid::v7(),
            'release' => $release,
            'outcome' => 'succeeded',
            'migrations_run' => 1,
            'started_at' => now()->subMinute(),
            'finished_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * Put one pending migration in a directory of its own and register it.
     *
     * A real file in a real migrator path, because the statements being
     * classified have to come from the framework's own pretend run. A
     * hand-written SQL string would test the classifier, which
     * {@see SchemaChangeTest} already does, and would
     * prove nothing about whether the plan can see a migration at all.
     */
    private function stage(string $up): void
    {
        $this->directory = sys_get_temp_dir().'/docup-upgrade-'.bin2hex(random_bytes(6));

        File::makeDirectory($this->directory, 0755, true);

        File::put($this->directory.'/2099_01_01_000000_upgrade_probe.php', <<<PHP
        <?php

        use Illuminate\Database\Migrations\Migration;
        use Illuminate\Database\Schema\Blueprint;
        use Illuminate\Support\Facades\Schema;

        return new class extends Migration
        {
            public function up(): void
            {
        {$up}
            }
        };
        PHP);

        /*
         * Registered here rather than in the accessor below, so a staged
         * migration is visible to anything that resolves the migrator -
         * `docup:upgrade` included. Registering it only on the way through a
         * test helper meant the command saw an empty migration set and
         * reported a clean pre-flight, which is how this test first passed
         * while proving nothing.
         */
        $this->migrator()->path($this->directory);
    }

    /**
     * The framework's own migrator, by its string key.
     *
     * Only `migrator` is a singleton; `Migrator::class` is not bound, so
     * resolving the class name would hand back a fresh instance with none of
     * the registered paths.
     */
    private function migrator(): Migrator
    {
        /** @var Migrator $migrator */
        $migrator = $this->app->make('migrator');

        return $migrator;
    }
}
