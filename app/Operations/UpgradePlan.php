<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Operations;

use Illuminate\Database\Migrations\Migrator;
use Illuminate\Database\Query\Grammars\MySqlGrammar;
use Illuminate\Support\Facades\DB;

/**
 * What `docup:upgrade` would do, decided before it does any of it.
 *
 * §15.3 asks for "`docup:upgrade` with pre-flight checks" and §10.9 supplies the
 * checks: the expand/contract rule, the hot-table list, `migrate --pretend` plus a
 * pre-upgrade size estimator. This assembles all of it into one answer so the
 * command can refuse before it has changed anything.
 *
 * 🛑 **Nothing here writes.** Every statement is collected through the
 * connection's own `pretend()`, which is the mechanism `migrate --pretend` uses,
 * so building a plan against production is safe by construction and not by
 * care. {@see UpgradePlanTest} asserts it: a plan built over the real migration
 * set leaves the schema untouched.
 */
final class UpgradePlan
{
    /**
     * Migrations whose `up()` cannot be pretended, and why.
     *
     * 🛑 **A declared exception, not a skip.** `select` returns nothing while a
     * connection is pretending, so a migration that READS the database to
     * decide what to do sees an empty server and refuses. That is a limit of
     * the mechanism rather than a defect in the migration - but it means the
     * expand/contract rule cannot be applied to it mechanically, so each one is
     * named here with its reason, and `UpgradePlanTest` asserts this list is
     * exactly the set that fails. A new unanalysable migration therefore fails
     * the build, and whoever adds it has to either rewrite it so it can be
     * pretended or declare it here and say why.
     *
     * Each entry is reviewed by hand, which is the honest description of what
     * is protecting it.
     *
     * @var array<string, string>
     */
    public const array UNANALYSABLE = [
        /*
         * Reads `SHOW COLLATION` to refuse MariaDB before converting the
         * schema, so under pretend it sees no collations and refuses. It
         * removes nothing: every statement it runs is an `ALTER TABLE ...
         * CONVERT TO CHARACTER SET`, which is a rewrite.
         */
        '2026_10_21_195900_convert_schema_to_utf8mb4_0900_ai_ci' => 'reads SHOW COLLATION to refuse MariaDB (§11.1); converts character sets and removes nothing',
    ];

    /**
     * Cache of required migration files, mirroring the framework's own.
     *
     * @var array<string, object>
     */
    private static array $required = [];

    /**
     * @param  list<SchemaChange>  $changes  every statement the pending migrations would run
     * @param  list<string>  $pending  the pending migration names, in order
     * @param  array<string, int>  $rowCounts  approximate row counts for the hot tables involved
     * @param  string|null  $outstanding  an upgrade that started and never finished
     * @param  array<string, string>  $unanalysed  migrations whose `up()` could not be pretended
     * @param  list<string>  $missingPrivileges  what the migrations need and the database account lacks
     * @param  string|null  $account  that account, named only when it lacks something
     */
    private function __construct(
        public readonly ?ReleaseLine $from,
        public readonly ?ReleaseLine $to,
        public readonly ?string $toStamp,
        public readonly array $changes,
        public readonly array $pending,
        public readonly array $rowCounts,
        public readonly ?string $outstanding,
        public readonly array $unanalysed,
        public readonly array $missingPrivileges = [],
        public readonly ?string $account = null,
    ) {}

    /** Decide, from the pending migrations, what `docup:upgrade` would do (§15.3, §10.9). */
    public static function build(Migrator $migrator): self
    {
        $stamp = config('docup.release');
        $stamp = is_string($stamp) && $stamp !== '' ? $stamp : null;

        $pending = self::pending($migrator);
        $analysis = self::changes($migrator, $pending);

        /*
         * 🛑 Asked only when there is something to migrate. Nothing pending
         * needs no DDL, and the application's own account, which §8.22.1
         * keeps from changing any table's definition, can
         * still run the dry run and an empty upgrade.
         */
        $missing = $pending === [] ? [] : SchemaPrivileges::missingForMigrations();

        return new self(
            from: self::recordedRelease(),
            to: $stamp === null ? null : ReleaseLine::tryParse($stamp),
            toStamp: $stamp,
            changes: $analysis['changes'],
            pending: array_map($migrator->getMigrationName(...), $pending),
            rowCounts: self::rowCounts($analysis['changes']),
            outstanding: self::outstanding(),
            unanalysed: $analysis['unanalysed'],
            missingPrivileges: $missing,
            account: $missing === [] ? null : SchemaPrivileges::account(),
        );
    }

    /**
     * Hard stops. A non-empty list means the upgrade must not start.
     *
     * @return list<string>
     */
    public function refusals(): array
    {
        $refusals = [];

        if ($this->toStamp === null) {
            $refusals[] = 'this tree carries no release stamp, so there is no version to upgrade to. '
                .'A release tag carries its number in the RELEASE file at the root of the tree; '
                .'between releases the file says "'.ReleaseLine::UNRELEASED.'". Check out the release '
                .'you are upgrading to: a development tree is not upgraded, it is rebuilt.';
        } elseif ($this->to === null) {
            $refusals[] = 'the RELEASE file says "'.$this->toStamp.'", which is not a MAJOR.MINOR.PATCH '
                .'release identifier. The jump rule of §15.3 cannot be applied to it.';
        }

        if ($this->outstanding !== null) {
            $refusals[] = 'an upgrade to '.$this->outstanding.' started and never recorded an outcome. '
                .'Something killed it part way, so the schema is in an unknown state: '
                .'check `docup:doctor`, then restore from backup (§15.2) if the migrations did not all land. '
                .'Resolve that row before upgrading again.';
        }

        if ($this->from !== null && $this->to !== null) {
            $jump = $this->to->refusalFrom($this->from);

            if ($jump !== null) {
                $refusals[] = $jump;
            }
        }

        foreach ($this->unledgered() as $target => $reason) {
            $refusals[] = $reason;
        }

        foreach ($this->unclassified() as $change) {
            $refusals[] = 'unrecognised statement in '.$change->migration.', which the expand/contract rule cannot '
                .'judge, so the upgrade stops until the classifier recognises it (§10.9): '.$change->sql;
        }

        /*
         * 🛑 Refused here, before maintenance mode, rather than left to the
         * first `ALTER` to fail. MySQL does not roll DDL back, so a run that
         * dies part way leaves the window open over a schema nothing has
         * verified, and this failure is certain before the run starts.
         */
        if ($this->missingPrivileges !== []) {
            $refusals[] = 'the database account this runs as ('.$this->account.') lacks '
                .implode(', ', $this->missingPrivileges).', which the pending migrations need. '
                .'That is deliberate once deploy/mysql/init/30-application-principal.sql is applied: '
                .'the application\'s own account cannot change a table\'s definition, so it cannot '
                .'remove the audit log\'s guards (§8.22.1), and so it cannot migrate either. '
                .'Run the upgrade as the database\'s owner (docs/operator/docs/upgrading.md).';
        }

        return $refusals;
    }

    /**
     * Things an operator should read before saying yes, which do not stop the run.
     *
     * @return list<string>
     */
    public function warnings(): array
    {
        $warnings = [];

        foreach ($this->blocking() as $change) {
            $hot = $change->hot;

            if ($hot === null) {
                continue;
            }

            /*
             * 🛑 A lock on a table that does not exist yet cannot be felt.
             *
             * {@see rowCounts()} returns an entry for every hot table it was
             * asked about THAT EXISTS, so a missing key means the table is not
             * there - this release creates it. On a fresh install the whole
             * migration set is pending, which made two perfectly safe
             * statements in the initial schema (a dropped foreign key and a
             * `MODIFY` on `builds`, both against zero rows) refuse the install
             * under `--strict`. Warning about a lock nobody can wait for is how
             * a check earns the reputation that gets it switched off.
             */
            if (! array_key_exists($hot->value, $this->rowCounts)) {
                continue;
            }

            $rows = $this->rowCounts[$hot->value];

            $warnings[] = $change->kind === SchemaChangeKind::Data
                ? $hot->value.': a data statement on a hot table of roughly '.number_format($rows).' rows'
                    .'. '.$hot->why().'. It locks every row it touches; run it in batches, or in a '
                    .'maintenance window. Statement: '.$change->sql
                : $hot->value.': '.$change->kind->label().' on a hot table'
                    .' of roughly '.number_format($rows).' rows'
                    .'. '.$hot->why().'. §10.9 prefers ALGORITHM=INSTANT here, and gh-ost or pt-osc '
                    .'when instant is not available. Statement: '.$change->sql;
        }

        foreach ($this->unanalysed as $migration => $why) {
            if (array_key_exists($migration, self::UNANALYSABLE)) {
                continue;
            }

            $warnings[] = $migration.' could not be analysed and is NOT declared in '
                .'UpgradePlan::UNANALYSABLE, so the expand/contract rule was not applied to it. '
                .'Reason: '.$why;
        }

        return $warnings;
    }

    /**
     * Facts about this installation that an operator should see and nothing can fix.
     *
     * 🛑 Separate from {@see warnings()} because `--strict` fails on a warning,
     * and a warning nobody can act on makes `--strict` useless. "No previous
     * release is recorded" is true of every installation the first time it runs
     * this command, so as a warning it failed CI on a fresh database forever
     * — which is how a strict mode gets switched off rather than fixed.
     *
     * A warning says the project or the operator has something to do. A note
     * says what is true.
     *
     * @return list<string>
     */
    public function notes(): array
    {
        $notes = [];

        if ($this->from === null) {
            $notes[] = 'no previous release is recorded, so this is the first upgrade this installation '
                .'has run through `docup:upgrade`. The supported-jump rule of §15.3 cannot be checked '
                .'against a version nothing recorded; this run is recorded as the baseline.';
        }

        foreach ($this->unanalysed as $migration => $why) {
            if (! array_key_exists($migration, self::UNANALYSABLE)) {
                continue;
            }

            $notes[] = $migration.' cannot be analysed and is declared as such ('
                .self::UNANALYSABLE[$migration].'). It is reviewed by hand. Reason: '.$why;
        }

        return $notes;
    }

    /**
     * Contractions this release makes that the ledger does not permit.
     *
     * Keyed by the removal target so one column cannot be reported twice when
     * two migrations touch it.
     *
     * @return array<string, string>
     */
    public function unledgered(): array
    {
        $release = $this->to;

        if ($release === null) {
            return [];
        }

        $problems = [];

        foreach ($this->changes as $change) {
            if (! $change->governed()) {
                continue;
            }

            /*
             * 🛑 An Unknown statement has no removal target to look up, so it
             * cannot be ledgered and is reported as unclassified instead. The
             * project fixes those by classifying them, never by declaring a
             * removal that is not happening - a ledger full of entries that
             * remove nothing is a ledger nobody reads.
             */
            foreach ($change->removes as $target) {
                if (isset($problems[$target])) {
                    continue;
                }

                $refusal = ContractLedger::refusalFor($target, $release);

                if ($refusal !== null) {
                    $problems[$target] = $refusal.' (from '.$change->migration.')';
                }
            }
        }

        return $problems;
    }

    /** @return list<SchemaChange> */
    public function contractions(): array
    {
        return array_values(array_filter(
            $this->changes,
            static fn (SchemaChange $change): bool => $change->kind === SchemaChangeKind::Contract,
        ));
    }

    /** @return list<SchemaChange> */
    public function unclassified(): array
    {
        return array_values(array_filter(
            $this->changes,
            static fn (SchemaChange $change): bool => $change->kind === SchemaChangeKind::Unknown,
        ));
    }

    /** @return list<SchemaChange> statements that could hold a lock on a hot table */
    public function blocking(): array
    {
        return array_values(array_filter(
            $this->changes,
            static fn (SchemaChange $change): bool => $change->mayBlockHotTable(),
        ));
    }

    /** Whether any migration is pending. */
    public function hasWork(): bool
    {
        return $this->pending !== [];
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'from' => $this->from === null ? null : (string) $this->from,
            'to' => $this->toStamp,
            'pending' => $this->pending,
            'statements' => count($this->changes),
            'contractions' => array_map(
                static fn (SchemaChange $change): array => [
                    'migration' => $change->migration,
                    'removes' => $change->removes,
                    'sql' => $change->sql,
                ],
                $this->contractions(),
            ),
            'hot_tables' => $this->rowCounts,
            'blocking' => array_map(
                static fn (SchemaChange $change): array => [
                    'table' => $change->hot?->value,
                    'kind' => $change->kind->label(),
                    'sql' => $change->sql,
                ],
                $this->blocking(),
            ),
            'unanalysed' => $this->unanalysed,
            'refusals' => $this->refusals(),
            'warnings' => $this->warnings(),
            'notes' => $this->notes(),
        ];
    }

    /**
     * The newest release recorded as having succeeded, or null.
     *
     * 🛑 Ordered by `started_at` and not by the version string. "1.10.0" sorts
     * before "1.9.0" as text, and an upgrade history ordered alphabetically
     * would report the wrong source version on the tenth minor release.
     */
    private static function recordedRelease(): ?ReleaseLine
    {
        if (! self::logExists()) {
            return null;
        }

        $newest = DB::table('schema_releases')
            ->where('outcome', 'succeeded')
            ->orderByDesc('started_at')
            ->value('release');

        return is_string($newest) ? ReleaseLine::tryParse($newest) : null;
    }

    /** The release of an upgrade that started and never finished, or null. */
    private static function outstanding(): ?string
    {
        if (! self::logExists()) {
            return null;
        }

        $running = DB::table('schema_releases')
            ->where('outcome', 'running')
            ->orderByDesc('started_at')
            ->value('release');

        return is_string($running) ? $running : null;
    }

    /**
     * Is the upgrade log itself present?
     *
     * The migration that creates it is part of the release that introduced
     * `docup:upgrade`, so the very first run happens while the table does not
     * yet exist. Treating that as "no history" is correct; treating it as an
     * error would make the feature unable to run the migration that enables it.
     */
    private static function logExists(): bool
    {
        return DB::getSchemaBuilder()->hasTable('schema_releases');
    }

    /**
     * Every statement in a set of migration paths, run or not.
     *
     * 🛑 This is how the expand/contract rule is enforced at AUTHORING time, and
     * it needs no database of its own: `pretend()` never executes, so a
     * migration that ran months ago still reports the SQL it would run.
     * `UpgradePlanTest` walks the whole project with this and fails on a
     * statement the classifier does not recognise, so an unclassifiable
     * migration is caught by the commit that writes it rather than by the
     * operator whose upgrade it refuses.
     *
     * @param  list<string>  $paths
     * @return list<SchemaChange>
     */
    public static function statementsIn(Migrator $migrator, array $paths): array
    {
        return self::changes($migrator, array_values($migrator->getMigrationFiles($paths)))['changes'];
    }

    /**
     * Migrations in these paths whose `up()` could not be pretended at all.
     *
     * @param  list<string>  $paths
     * @return array<string, string> migration name => why
     */
    public static function unanalysableIn(Migrator $migrator, array $paths): array
    {
        return self::changes($migrator, array_values($migrator->getMigrationFiles($paths)))['unanalysed'];
    }

    /**
     * Pending migration file paths, in the order the migrator would run them.
     *
     * @return list<string>
     */
    private static function pending(Migrator $migrator): array
    {
        $paths = array_values(array_unique([...$migrator->paths(), database_path('migrations')]));

        $files = $migrator->getMigrationFiles($paths);

        /*
         * 🛑 `repositoryExists()` first. `getRan()` reads the `migrations` table
         * and throws when it is absent, which is the state of a database
         * nothing has migrated yet — an operator's very first install, and every
         * CI run. Without this guard the pre-flight crashed exactly where it
         * is most wanted, and the crash looked like a broken installation
         * rather than a missing table.
         *
         * No repository means nothing has run, so everything is pending.
         */
        $ran = $migrator->repositoryExists() ? $migrator->getRepository()->getRan() : [];

        $pending = [];

        foreach ($files as $name => $path) {
            if (! in_array($name, $ran, true)) {
                $pending[] = $path;
            }
        }

        return $pending;
    }

    /**
     * Every statement the pending migrations would run, classified.
     *
     * @param  list<string>  $pending
     * @return array{changes: list<SchemaChange>, unanalysed: array<string, string>}
     */
    private static function changes(Migrator $migrator, array $pending): array
    {
        $changes = [];
        $unanalysed = [];

        foreach ($pending as $path) {
            $name = $migrator->getMigrationName($path);
            $migration = self::instantiate($migrator, $path, $name);

            if (! method_exists($migration, 'up')) {
                continue;
            }

            $pretended = self::pretendUp($migration);

            if ($pretended['failure'] !== null) {
                $unanalysed[$name] = $pretended['failure'];
            }

            foreach ($pretended['statements'] as $entry) {
                $sql = is_string($entry['query'] ?? null) ? $entry['query'] : null;

                if ($sql === null || trim($sql) === '') {
                    continue;
                }

                $changes[] = SchemaChange::classify($name, $sql);
            }
        }

        return ['changes' => $changes, 'unanalysed' => $unanalysed];
    }

    /**
     * Collect the statements a migration's `up()` would run, without running them.
     *
     * 🛑 The connection's own `pretend()`, which is the mechanism the framework's
     * `--pretend` uses. Statements are logged and never sent, so this is safe
     * against a live installation - and reading the framework's own output
     * rather than reimplementing migration analysis keeps §15.3 from having
     * a second place for the rule to be wrong.
     *
     * 🛑 The grammar swap is NOT optional here: pretending makes the framework
     * inline every binding into the logged SQL, which throws on this schema's
     * raw-byte UUID keys. {@see PretendGrammar} explains it at length, with the
     * demonstration. Restored in a `finally`, because leaving a connection with
     * a grammar that does not render bindings would silently spoil every query
     * log in the process.
     *
     * @return array{statements: list<array<string, mixed>>, failure: string|null}
     */
    private static function pretendUp(object $migration): array
    {
        if (! method_exists($migration, 'up')) {
            return ['statements' => [], 'failure' => null];
        }

        $connection = DB::connection(self::connectionFor($migration));
        $grammar = $connection->getQueryGrammar();
        $swap = $grammar instanceof MySqlGrammar && ! $grammar instanceof PretendGrammar;

        if ($swap) {
            $connection->setQueryGrammar(new PretendGrammar($connection));
        }

        $failure = null;

        try {
            /** @var list<array<string, mixed>> $logged */
            $logged = $connection->pretend(static function () use ($migration, &$failure): void {
                /*
                 * 🛑 Caught INSIDE the pretend callback, so the statements logged
                 * before the throw are still returned. A migration that reads
                 * the database to decide what to do cannot be pretended at all
                 * - `select` returns nothing while pretending, so a
                 * precondition check sees an empty server and refuses. That is
                 * a real limit of the mechanism, not a defect in the
                 * migration, and {@see UNANALYSABLE} is where each one is
                 * declared rather than silently skipped.
                 */
                try {
                    $migration->up();
                } catch (\Throwable $thrown) {
                    $failure = $thrown->getMessage();
                }
            });

            return ['statements' => $logged, 'failure' => $failure];
        } finally {
            if ($swap) {
                $connection->setQueryGrammar($grammar);
            }
        }
    }

    /**
     * The connection a migration declares, or null for the default.
     *
     * A migration naming its own connection would have its statements
     * classified against the wrong schema, so the declaration is honoured
     * rather than ignored.
     */
    private static function connectionFor(object $migration): ?string
    {
        /*
         * `getConnection()` and never the `$connection` property. The property
         * is protected on `Illuminate\Database\Migrations\Migration`, so
         * `property_exists()` reports it and reading it throws - which is how
         * this was written first, and what the first end-to-end run of the
         * plan builder found.
         */
        if (! method_exists($migration, 'getConnection')) {
            return null;
        }

        /** @var mixed $connection */
        $connection = $migration->getConnection();

        return is_string($connection) && $connection !== '' ? $connection : null;
    }

    /**
     * Instantiate a migration, anonymous class or named.
     *
     * Mirrors the framework's own `resolvePath()`: every migration in this
     * project is `return new class extends Migration`, which has no class name
     * to resolve, so the file is required and the returned object cloned.
     */
    private static function instantiate(Migrator $migrator, string $path, string $name): object
    {
        $cached = self::$required[$path] ?? null;

        if ($cached === null) {
            /** @var mixed $required */
            $required = require $path;

            if (is_object($required)) {
                self::$required[$path] = $required;
                $cached = $required;
            }
        }

        if (is_object($cached)) {
            return clone $cached;
        }

        $migrator->requireFiles([$path]);

        /** @var object $resolved */
        $resolved = $migrator->resolve($name);

        return $resolved;
    }

    /**
     * Approximate row counts for the hot tables a plan touches.
     *
     * 🛑 `information_schema` and never `COUNT(*)`. Counting rows on
     * `access_decisions` is itself the kind of query §10.9 is warning about -
     * a pre-flight check that stalls the installation it is checking would be
     * its own counter-example. The figure is an estimate and is reported as
     * "roughly", because InnoDB's is.
     *
     * @param  list<SchemaChange>  $changes
     * @return array<string, int>
     */
    private static function rowCounts(array $changes): array
    {
        $wanted = [];

        foreach ($changes as $change) {
            if ($change->hot !== null) {
                $wanted[$change->hot->value] = true;
            }
        }

        if ($wanted === []) {
            return [];
        }

        $rows = DB::table('information_schema.TABLES')
            ->select(['TABLE_NAME', 'TABLE_ROWS'])
            ->where('TABLE_SCHEMA', DB::getDatabaseName())
            ->whereIn('TABLE_NAME', array_keys($wanted))
            ->get();

        $counts = [];

        foreach ($rows as $row) {
            /** @var array<string, mixed> $values */
            $values = (array) $row;
            $table = $values['TABLE_NAME'] ?? $values['table_name'] ?? null;
            $count = $values['TABLE_ROWS'] ?? $values['table_rows'] ?? null;

            if (is_string($table)) {
                $counts[$table] = is_numeric($count) ? (int) $count : 0;
            }
        }

        return $counts;
    }
}
