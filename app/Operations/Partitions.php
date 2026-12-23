<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Operations;

use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * §10.9's partition-management job: the sole adder of partitions.
 *
 * ## 🛑 Maintenance is never `ADD PARTITION`
 *
 * This is the whole reason the class exists, and it is not obvious from the
 * requirement. §10.9 asks for a `MAXVALUE` catch-all AND a job that keeps the
 * horizon topped up, and those two requirements interfere: MySQL refuses to
 * append a partition below the last boundary, and `MAXVALUE` is by definition
 * the highest there is. Demonstrated on MySQL 8.4:
 *
 *     ALTER TABLE t ADD PARTITION (PARTITION p2027_01 VALUES LESS THAN ('2027-02-01'));
 *     ERROR 1493 (HY000): VALUES LESS THAN value must be strictly increasing
 *                         for each partition
 *
 * So every top-up is a `REORGANIZE PARTITION pmax INTO (…, pmax)` — the
 * catch-all is split, and a new catch-all takes its place.
 *
 * ## 🛑 Which is why an occupied catch-all is a different job
 *
 * `REORGANIZE` cannot run online. Also demonstrated:
 *
 *     ALTER TABLE t ALGORITHM=INPLACE, LOCK=NONE, REORGANIZE PARTITION pmax INTO (…);
 *     ERROR 1845 (0A000): LOCK=NONE is not supported for this operation.
 *                         Try LOCK=SHARED.
 *
 * `LOCK=SHARED` blocks writes for the duration, and the duration is decided by
 * how many rows are in the partition being reorganised. An EMPTY `pmax` has
 * nothing to copy, so the statement is effectively metadata and safe to run
 * nightly on a §10.9 hot table. An OCCUPIED `pmax` holds however many rows
 * landed there while maintenance was not running, and reorganising it copies
 * every one of them with writes blocked.
 *
 * That is the asymmetry the alerting hangs off: while the catch-all is empty
 * the cheap repair is available and this job takes it unasked. Once rows have
 * landed in it the cheap repair is gone, and what is left belongs in the
 * maintenance window — so the scheduled run refuses, says so, and the operator
 * runs it under `docup:maintenance`. A job that quietly did the expensive thing
 * would turn a missed cron into a write stall nobody scheduled.
 *
 * ## 🛑 Emptiness is tested, not estimated
 *
 * `information_schema.PARTITIONS.TABLE_ROWS` is an InnoDB estimate and reports
 * zero for a partition that holds rows. The decision above is load-bearing, so
 * it is made with `SELECT … FROM t PARTITION (pmax)`, which is exact.
 *
 * ## 🛑 Every statement that changes a layout runs as the maintenance principal
 *
 * §8.22.1, as amended, takes every definition-changing privilege away from
 * the application's database user, and triggers refuse its changes to the
 * audit tables (D2-03; the struck "INSERT and SELECT only", RM-794 B07-17). So `REORGANIZE` and `DROP PARTITION` go through
 * {@see MaintenancePrincipal}, whose grants cover these two tables and
 * nothing else. The reads that decide what to run stay on the default
 * connection, because `doctor` surveys the layout from a container that has
 * no maintenance credentials.
 *
 * @see PartitionedTable for the layouts, and for why the horizon lives there
 */
final class Partitions
{
    /**
     * 🛑 Seconds the DDL may wait for its metadata lock.
     *
     * The same reasoning as the upgrade command's bound: MySQL's default is a
     * year, and every query against the table queues behind a waiting DDL, so
     * an unbounded wait turns one long-running read into an outage of a hot
     * table. Short, because this job runs nightly and has nothing to gain from
     * persistence — tomorrow's run will try again.
     */
    public const int LOCK_WAIT_SECONDS = 10;

    /**
     * What the layout looks like now, against what it should be.
     *
     * @return array{
     *     partitioned: bool,
     *     partitions: array<string, string>,
     *     covered_to: string|null,
     *     missing: list<string>,
     *     gaps: list<string>,
     *     catch_all: bool,
     *     catch_all_occupied: bool,
     * }
     */
    public function survey(PartitionedTable $table, ?CarbonImmutable $at = null): array
    {
        $at ??= CarbonImmutable::now('UTC');
        $existing = $this->existing($table);

        if ($existing === []) {
            return [
                'partitioned' => false,
                'partitions' => [],
                'covered_to' => null,
                'missing' => [],
                'gaps' => [],
                'catch_all' => false,
                'catch_all_occupied' => false,
            ];
        }

        $catchAll = array_key_exists(PartitionedTable::CATCH_ALL, $existing);

        $bounds = [];

        foreach ($existing as $name => $description) {
            if ($name === PartitionedTable::CATCH_ALL) {
                continue;
            }

            // RANGE COLUMNS boundaries come back quoted, e.g. "'2026-12-01'".
            $bounds[] = trim($description, "'\" ");
        }

        $coveredTo = $bounds === [] ? null : max($bounds);

        $missing = [];
        $gaps = [];

        foreach ($table->wanted($at) as $start) {
            $boundary = $table->boundary($start);

            if (in_array($boundary, $bounds, true)) {
                continue;
            }

            /*
             * 🛑 Only a period past current coverage can be appended by
             * reorganising the catch-all: the boundaries in a REORGANIZE must
             * be strictly increasing, so a period BELOW `covered_to` would be
             * rejected by the same ERROR 1493 that rules out `ADD PARTITION`.
             *
             * A gap below coverage cannot arise from this job and retention
             * (which drops from the oldest end), so it means hand-written DDL.
             * Reported rather than attempted, because the statement that would
             * fix it reorganises a partition holding live rows and that is not
             * a decision a nightly job should take.
             */
            if ($coveredTo !== null && $boundary <= $coveredTo) {
                $gaps[] = $boundary;

                continue;
            }

            $missing[] = $boundary;
        }

        return [
            'partitioned' => true,
            'partitions' => $existing,
            'covered_to' => $coveredTo,
            'missing' => $missing,
            'gaps' => $gaps,
            'catch_all' => $catchAll,
            'catch_all_occupied' => $catchAll && $this->occupied($table),
        ];
    }

    /**
     * Top the horizon up.
     *
     * @param  bool  $permitRebuild  the caller is inside a maintenance window,
     *                               so an occupied catch-all may be reorganised
     * @return array{
     *     table: string,
     *     added: list<string>,
     *     statement: string|null,
     *     alert: string|null,
     *     note: string,
     * }
     */
    public function maintain(
        PartitionedTable $table,
        bool $permitRebuild = false,
        bool $dryRun = false,
        ?CarbonImmutable $at = null,
    ): array {
        $survey = $this->survey($table, $at);

        if (! $survey['partitioned']) {
            return $this->outcome($table, [], null, sprintf(
                '%s is not partitioned, so there is no horizon to maintain and retention cannot drop a partition — %s',
                $table->table(),
                $table->why(),
            ), 'nothing to do: the table is not partitioned');
        }

        if (! $survey['catch_all']) {
            /*
             * 🛑 Reported as an alert and NOT repaired. Without the catch-all
             * an insert past the last boundary fails outright, so this is the
             * urgent case — but adding one means reorganising the highest
             * partition, which holds live rows. The operator is told, in the
             * strongest terms the output has, rather than having a hot-table
             * rebuild started for them at 02:40.
             */
            return $this->outcome($table, [], null, sprintf(
                '%s has no %s partition: an insert past %s will FAIL, not degrade — %s',
                $table->table(),
                PartitionedTable::CATCH_ALL,
                $survey['covered_to'] ?? 'the last boundary',
                $table->why(),
            ), 'no catch-all partition');
        }

        if ($survey['gaps'] !== []) {
            return $this->outcome($table, [], null, sprintf(
                '%s is missing %d partition(s) BELOW its coverage (%s); these cannot be appended and need hand-written DDL',
                $table->table(),
                count($survey['gaps']),
                implode(', ', $survey['gaps']),
            ), 'gap below coverage');
        }

        if ($survey['missing'] === []) {
            return $this->outcome($table, [], null, null, sprintf(
                'horizon covered to %s, %d partitions, catch-all %s',
                $survey['covered_to'] ?? 'unknown',
                count($survey['partitions']),
                $survey['catch_all_occupied'] ? 'OCCUPIED' : 'empty',
            ));
        }

        if ($survey['catch_all_occupied'] && ! $permitRebuild) {
            return $this->outcome($table, [], null, sprintf(
                'rows have landed in %s.%s, so topping the horizon up now would copy them with writes blocked. '
                .'Run it inside a maintenance window with --rebuild, or clear the backlog first',
                $table->table(),
                PartitionedTable::CATCH_ALL,
            ), 'deferred: the catch-all is occupied and the repair blocks writes');
        }

        $statement = $this->statement($table, $survey['missing']);

        $missing = $survey['missing'];
        $furthest = $missing[count($missing) - 1];

        if ($dryRun) {
            return $this->outcome($table, $missing, $statement, null, sprintf(
                'would add %d partition(s), covering to %s',
                count($missing),
                $furthest,
            ));
        }

        try {
            $ddl = MaintenancePrincipal::connection();
            $this->bound($ddl);
            $ddl->statement($statement);
        } catch (\Throwable $thrown) {
            return $this->outcome($table, [], $statement, sprintf(
                'could not extend %s: %s — %s',
                $table->table(),
                $thrown->getMessage(),
                $table->why(),
            ), 'failed');
        }

        return $this->outcome($table, $missing, $statement, null, sprintf(
            'added %d partition(s), covering to %s',
            count($missing),
            $furthest,
        ));
    }

    /**
     * The one statement that extends a layout.
     *
     * 🛑 One statement for every missing period, not one per period. Each
     * reorganise of the catch-all blocks writes briefly, and the boundaries
     * must increase strictly — so fourteen separate statements would be
     * fourteen write blocks AND would only work in order. One is both cheaper
     * and the only form that cannot be issued wrongly.
     *
     * @param  list<string>  $boundaries  exclusive upper bounds, ascending
     */
    public function statement(PartitionedTable $table, array $boundaries): string
    {
        $pieces = [];

        foreach ($boundaries as $boundary) {
            $start = CarbonImmutable::parse($boundary, 'UTC');
            $periodStart = $table->monthly() ? $start->subMonth() : $start->subDay();

            $pieces[] = sprintf(
                "PARTITION `%s` VALUES LESS THAN ('%s')",
                $table->partitionName($periodStart),
                $boundary,
            );
        }

        $pieces[] = sprintf('PARTITION `%s` VALUES LESS THAN (MAXVALUE)', PartitionedTable::CATCH_ALL);

        return sprintf(
            'ALTER TABLE `%s` REORGANIZE PARTITION `%s` INTO (%s)',
            $table->table(),
            PartitionedTable::CATCH_ALL,
            implode(', ', $pieces),
        );
    }

    /**
     * The partition list for a table being created, catch-all included.
     *
     * 🛑 Called by the migrations that create these tables, so that a fresh
     * install's layout and the layout this job maintains come from one
     * definition. Before this existed the horizon was a `private const` in each
     * migration, and the drift that allows is not hypothetical: `doctor` was
     * checking `audit_events` for "a partition beyond next month" while the
     * real horizon had already shortened by a month, and reported a pass.
     *
     * `PartitionsTest::test_a_fresh_layout_matches_what_maintenance_expects`
     * fails if the two ever disagree again — which is the only way this helper
     * is safer than the constants it replaced, since an application class a
     * migration depends on can change under it.
     *
     * Takes no database connection: a migration calls it while building DDL,
     * and §10.9's pre-upgrade pretend walks every migration's `up()`.
     */
    public function initialPartitions(PartitionedTable $table, ?CarbonImmutable $from = null): string
    {
        $pieces = [];

        foreach ($table->wanted($from ?? CarbonImmutable::now('UTC')) as $start) {
            $pieces[] = sprintf(
                "  PARTITION `%s` VALUES LESS THAN ('%s')",
                $table->partitionName($start),
                $table->boundary($start),
            );
        }

        $pieces[] = sprintf('  PARTITION `%s` VALUES LESS THAN (MAXVALUE)', PartitionedTable::CATCH_ALL);

        return implode(",\n", $pieces);
    }

    /**
     * A table's partitions and their raw boundary descriptions.
     *
     * @return array<string, string>
     */
    private function existing(PartitionedTable $table): array
    {
        /** @var list<object{PARTITION_NAME: string|null, PARTITION_DESCRIPTION: string|null}> $rows */
        $rows = DB::select(
            'SELECT PARTITION_NAME, PARTITION_DESCRIPTION
               FROM information_schema.PARTITIONS
              WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND PARTITION_NAME IS NOT NULL
              ORDER BY PARTITION_ORDINAL_POSITION',
            [DB::connection()->getDatabaseName(), $table->table()],
        );

        $partitions = [];

        foreach ($rows as $row) {
            if ($row->PARTITION_NAME === null) {
                continue;
            }

            $partitions[$row->PARTITION_NAME] = (string) $row->PARTITION_DESCRIPTION;
        }

        return $partitions;
    }

    /**
     * Does the catch-all hold anything?
     *
     * 🛑 An exact test. See the class docblock: the estimate in
     * `information_schema` reports zero for an occupied partition, and this
     * answer decides whether a write-blocking rebuild is started.
     */
    private function occupied(PartitionedTable $table): bool
    {
        /** @var list<object{occupied: int|string}> $rows */
        $rows = DB::select(sprintf(
            'SELECT EXISTS(SELECT 1 FROM `%s` PARTITION (`%s`) LIMIT 1) AS occupied',
            $table->table(),
            PartitionedTable::CATCH_ALL,
        ));

        return $rows !== [] && (int) $rows[0]->occupied === 1;
    }

    /**
     * Partitions wholly before a cutoff, oldest first, never the catch-all.
     *
     * `PARTITION_DESCRIPTION` for a RANGE COLUMNS partition is its quoted
     * exclusive upper bound, so a partition whose bound is at or before the
     * cutoff holds nothing at or after it. Retention drops whole partitions
     * and never a partial one: a row inside the window is never removed to
     * make a period tidy.
     *
     * @param  string  $cutoff  `Y-m-d`; everything before it is past retention
     * @return list<string>
     */
    public function expired(PartitionedTable $table, string $cutoff): array
    {
        $expired = [];

        foreach ($this->existing($table) as $name => $description) {
            if ($name === PartitionedTable::CATCH_ALL) {
                continue;
            }

            $bound = trim($description, "'\" ");

            /*
             * Compared as dates, because a DATETIME column's description may
             * carry a time ('2026-01-01 00:00:00') and a string comparison
             * against a bare date would then treat midnight as later than the
             * date itself.
             */
            if (preg_match('/^\d{4}-\d{2}-\d{2}/', $bound) === 1 && substr($bound, 0, 10) <= $cutoff) {
                $expired[] = $name;
            }
        }

        return $expired;
    }

    /**
     * Drop partitions as the maintenance principal, one statement each.
     *
     * 🛑 One statement per partition, oldest first. A failure stops the run
     * and is thrown, so the caller can report what was and was not dropped.
     * A single multi-partition statement would succeed or fail as a whole,
     * and then a partition another session holds open would block every
     * other expired one.
     *
     * 🛑 The name is checked against the layout's own naming before it is
     * interpolated. It comes from `information_schema`, not from a request,
     * but this statement destroys data, and a partition renamed by hand is a
     * reason to stop, not to guess.
     *
     * @param  list<string>  $partitions  as returned by {@see self::expired()}
     *
     * @throws \InvalidArgumentException when a name is not one this class creates
     * @throws QueryException when MySQL refuses the drop
     */
    public function drop(PartitionedTable $table, array $partitions): void
    {
        if ($partitions === []) {
            return;
        }

        $ddl = MaintenancePrincipal::connection();
        $this->bound($ddl);

        foreach ($partitions as $partition) {
            if (preg_match('/^p\d{4}_\d{2}(_\d{2})?$/', $partition) !== 1) {
                throw new \InvalidArgumentException(sprintf(
                    'Refusing to drop partition "%s" of %s: not a name this layout creates',
                    $partition,
                    $table->table(),
                ));
            }

            $ddl->statement(sprintf('ALTER TABLE `%s` DROP PARTITION `%s`', $table->table(), $partition));
        }
    }

    /** Bound the metadata lock wait. {@see self::LOCK_WAIT_SECONDS} for why. */
    private function bound(ConnectionInterface $connection): void
    {
        $connection->statement('SET SESSION lock_wait_timeout = '.self::LOCK_WAIT_SECONDS);
        $connection->statement('SET SESSION innodb_lock_wait_timeout = '.self::LOCK_WAIT_SECONDS);
    }

    /**
     * @param  list<string>  $added
     * @return array{table: string, added: list<string>, statement: string|null, alert: string|null, note: string}
     */
    private function outcome(
        PartitionedTable $table,
        array $added,
        ?string $statement,
        ?string $alert,
        string $note,
    ): array {
        return [
            'table' => $table->table(),
            'added' => $added,
            'statement' => $statement,
            'alert' => $alert,
            'note' => $note,
        ];
    }
}
