<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Commands;

use App\Console\Concerns\KeepsJsonOutputClean;
use App\Operations\MaintenanceMode;
use App\Operations\OperatorAudit;
use App\Operations\UpgradePlan;
use App\Support\Uuid;
use Illuminate\Console\Command;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Support\Facades\DB;

/**
 * §15.3's "`docup:upgrade` with pre-flight checks".
 *
 * 🛑 **A dry run by default.** The checks are the product here: an operator who
 * types this expecting to be told what will happen must not instead have it
 * happen. `--confirm` is the whole difference between reading and doing.
 *
 * 🛑 **It refuses rather than warns in three cases**, each of which ends with an
 * installation nobody can roll back: an unparseable release stamp, a jump wider
 * than §15.3's stated maximum, and a contraction that §10.9's expand/contract rule
 * does not permit. {@see UpgradePlan} decides all three before anything runs.
 *
 * What it deliberately does NOT do is offer a flag to proceed anyway. A
 * contraction that breaks the rollback path is not a thing an operator can
 * consent to on their own behalf - the damage lands when the upgrade fails,
 * which is after the consent. An operator who truly must can run `migrate`
 * directly, which is honest about being outside the procedure.
 */
final class UpgradeCommand extends Command
{
    use KeepsJsonOutputClean;

    protected $signature = 'docup:upgrade
        {--confirm : Actually run the upgrade rather than reporting what it would do}
        {--strict : Treat warnings as refusals (what CI runs)}
        {--lock-wait=30 : Seconds a migration may wait for a metadata lock}
        {--json : Machine-readable output}';

    protected $description = 'Check and run a release upgrade';

    /** Check and run a release upgrade (§15.3). */
    public function handle(MaintenanceMode $maintenance): int
    {
        /*
         * 🛑 The framework's OWN migrator, resolved by its string key, and not a
         * `Migrator` type-hint. Only `migrator` is registered as a singleton;
         * `Migrator::class` is not bound at all, so a type-hint makes the
         * container auto-wire a second instance with none of the migration
         * paths a service provider registered. The pre-flight would then
         * analyse a different set of migrations from the one `migrate` goes on
         * to run - a check that is wrong exactly when a package adds a
         * migration, which is the case nobody tests by hand.
         *
         * @var Migrator $migrator
         */
        $migrator = $this->laravel->make('migrator');

        $plan = UpgradePlan::build($migrator);

        $refusals = $plan->refusals();
        $warnings = $plan->warnings();

        if ($this->option('json')) {
            $this->line((string) json_encode($plan->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        } else {
            $this->report($plan, $refusals, $warnings);
        }

        if ($refusals !== []) {
            return self::FAILURE;
        }

        if ($warnings !== [] && $this->option('strict') === true) {
            if (! $this->option('json')) {
                $this->error('--strict: '.count($warnings).' warning(s) treated as refusals.');
            }

            return self::FAILURE;
        }

        if ($this->option('confirm') !== true) {
            if (! $this->option('json')) {
                $this->newLine();
                $this->line($plan->hasWork()
                    ? 'Pre-flight passed. Re-run with --confirm to apply it.'
                    : 'Pre-flight passed. Nothing to apply.');
            }

            return self::SUCCESS;
        }

        return $this->apply($plan, $maintenance);
    }

    /**
     * Run the upgrade.
     *
     * 🛑 The order is maintenance mode, then the log row, then the migrations.
     * Each step exists to make the next one's failure legible: the window is
     * open before any DDL so a half-finished schema is never serving the
     * dashboard, and the row is written before the DDL so a killed process
     * leaves evidence rather than silence.
     */
    private function apply(UpgradePlan $plan, MaintenanceMode $maintenance): int
    {
        $release = $plan->toStamp ?? 'unknown';

        /*
         * 🛑 Only lift what this command engaged. An operator who turned
         * maintenance mode on themselves before upgrading did so for a reason
         * this command cannot see, and ending the run by lifting it would
         * return a dashboard to service that somebody had deliberately taken
         * out of it.
         */
        $alreadyDown = $maintenance->active();

        if (! $alreadyDown) {
            $maintenance->enable('Upgrading to '.$release, 600);
            $this->line('Maintenance mode engaged. Documentation keeps serving (§15.3).');
        }

        $id = $this->open($plan, $release);

        try {
            $this->bound();

            $before = count($plan->pending);
            $exit = $this->call('migrate', ['--force' => true]);

            if ($exit !== self::SUCCESS) {
                throw new \RuntimeException('migrate exited '.$exit);
            }

            // §10.7: a release may add or remove theme tokens (RM-801, B25-17).
            $this->callSilently('docup:branding-sync');

            $this->close($id, 'succeeded', $before, null);

            // §8.22.4: after the schema is in place, so the event lands on the upgraded schema.
            OperatorAudit::record('installation.upgraded', 'installation', ['release' => $release, 'migrations' => $before]);

            if (! $alreadyDown) {
                $maintenance->disable();
                $this->line('Maintenance mode lifted.');
            }

            $this->info('Upgraded to '.$release.'.');

            return self::SUCCESS;
        } catch (\Throwable $failure) {
            $this->close($id, 'failed', 0, $failure->getMessage());

            /*
             * 🛑 Maintenance mode STAYS ON after a failed upgrade, and that is the
             * safe default rather than an oversight. The schema is in a state
             * nothing has verified, and letting the dashboard write to it is
             * worse than leaving it unavailable - while §15.3's whole point is
             * that documentation is still being served throughout.
             */
            $this->error('Upgrade failed: '.$failure->getMessage());
            $this->error('Maintenance mode is still ON, deliberately: the schema is unverified.');
            $this->line('Check `docup:doctor`, then either fix forward or restore from backup (§15.2).');
            $this->line('When the installation is known good: `php artisan docup:maintenance off`.');

            return self::FAILURE;
        }
    }

    /**
     * Bound how long a migration may wait for a metadata lock.
     *
     * 🛑 §10.9's "migration timeouts", and the single highest-value line in this
     * command. MySQL's `lock_wait_timeout` defaults to a year, so a DDL that
     * cannot get its metadata lock waits - and every later query against that
     * table queues BEHIND the waiting DDL. One long-running read turns one
     * slow migration into a total outage of that table. Failing after a bounded
     * wait turns the same event into a failed upgrade an operator can retry.
     */
    private function bound(): void
    {
        $seconds = max(1, (int) $this->option('lock-wait'));

        DB::statement('SET SESSION lock_wait_timeout = '.$seconds);
        DB::statement('SET SESSION innodb_lock_wait_timeout = '.$seconds);

        $this->line('Metadata lock wait bounded to '.$seconds.'s (§10.9).');
    }

    /** Record that an upgrade has started. Returns the row id, or null when unrecordable. */
    private function open(UpgradePlan $plan, string $release): ?string
    {
        if (! DB::getSchemaBuilder()->hasTable('schema_releases')) {
            /*
             * The first run creates this table as part of its own migration
             * set, so there is nowhere to record the start of the run that
             * creates the place to record it. Noted and continued.
             */
            $this->line('No upgrade log yet; this run creates it.');

            return null;
        }

        $id = Uuid::v7();

        DB::table('schema_releases')->insert([
            'id' => $id,
            'release' => $release,
            'previous_release' => $plan->from === null ? null : (string) $plan->from,
            'outcome' => 'running',
            'migrations_run' => 0,
            'started_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $id;
    }

    /** Record how the upgrade ended. */
    private function close(?string $id, string $outcome, int $migrations, ?string $detail): void
    {
        if (! DB::getSchemaBuilder()->hasTable('schema_releases')) {
            return;
        }

        if ($id === null) {
            /*
             * The log did not exist when the run started and does now, because
             * this run's migrations created it. Record the outcome anyway: an
             * installation whose first upgrade is missing from its own history
             * cannot answer "what did we come from" on the second.
             */
            DB::table('schema_releases')->insert([
                'id' => Uuid::v7(),
                'release' => $this->releaseStamp(),
                'previous_release' => null,
                'outcome' => $outcome,
                'migrations_run' => $migrations,
                'detail' => $detail,
                'started_at' => now(),
                'finished_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return;
        }

        DB::table('schema_releases')->where('id', $id)->update([
            'outcome' => $outcome,
            'migrations_run' => $migrations,
            'detail' => $detail,
            'finished_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function releaseStamp(): string
    {
        $stamp = config('docup.release');

        return is_string($stamp) && $stamp !== '' ? $stamp : 'unknown';
    }

    /**
     * @param  list<string>  $refusals
     * @param  list<string>  $warnings
     */
    private function report(UpgradePlan $plan, array $refusals, array $warnings): void
    {
        $this->line('From: '.($plan->from === null ? 'not recorded' : (string) $plan->from));
        $this->line('To:   '.($plan->toStamp ?? 'not stamped'));
        $this->newLine();

        if (! $plan->hasWork()) {
            $this->line('No pending migrations.');
        } else {
            $this->line(count($plan->pending).' pending migration(s), '.count($plan->changes).' statement(s):');

            foreach ($plan->pending as $name) {
                $this->line('  '.$name);
            }

            $contractions = $plan->contractions();

            if ($contractions !== []) {
                $this->newLine();
                $this->line('Contractions (governed by §10.9):');

                foreach ($contractions as $change) {
                    $this->line('  '.implode(', ', $change->removes).'  '.$change->sql);
                }
            }
        }

        foreach ($plan->notes() as $note) {
            $this->newLine();
            $this->line('note: '.$note);
        }

        foreach ($warnings as $warning) {
            $this->newLine();
            $this->warnAsidePlain('warning: '.$warning);
        }

        foreach ($refusals as $refusal) {
            $this->newLine();
            $this->error('refused: '.$refusal);
        }
    }
}
