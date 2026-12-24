<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Operations;

use App\Support\StreamedRows;
use Illuminate\Support\Facades\DB;

/**
 * The MySQL half of §15.2's backup, written by PHP rather than by `mysqldump`.
 *
 * 🛑 **Why not `mysqldump`.** It is not in the application image, and putting
 * it there means choosing between two wrong clients. Debian's
 * `default-mysql-client` is MariaDB's, whose dump opens with a MariaDB-only
 * `M!999999` sandbox directive, inside a comment MySQL's own client cannot read — so an operator who
 * restores with the `mysql` binary from the database image, which is the one
 * they have, gets a syntax error on line one of their disaster recovery. The
 * alternative is Oracle's apt repository, which is a third-party repository
 * added to the runtime image in the phase whose other half is supply-chain
 * attestation (§17). Neither belongs here.
 *
 * So the hard parts are asked of the server instead of reimplemented:
 * `SHOW CREATE TABLE` returns the authoritative DDL, which is what carries the
 * two RANGE-partitioned tables (§8.22.1), the 115 generated columns, every
 * foreign key and every index. Nothing in this class parses or rebuilds a
 * schema; it transcribes what MySQL says about itself.
 *
 * What this class does own, and what a naive dumper gets wrong:
 *
 * - 🛑 **Generated columns are excluded from every INSERT.** MySQL rejects a
 *   value for a generated column outright, so one `id_text` in a column list
 *   fails the restore at the first row of that table. There are 115 of them.
 * - 🛑 **Binary columns are written as `X'hex'` literals.** 378 columns are
 *   `BINARY(16)` or a blob, and a UUIDv7 primary key contains bytes that are
 *   not valid UTF-8; written as a quoted string it is corrupted by the
 *   connection charset on the way back in, and the corruption is silent — a
 *   row with a different primary key, which looks like a successful restore.
 * - 🛑 **Triggers are written last, in their own section.** §8.22.1's
 *   append-only triggers are created by a database administrator, because
 *   CREATE TRIGGER needs SUPER while binary logging is on and the application's
 *   user must never hold it, so they are the one part of a restore that can
 *   fail on privileges. Last means the data is already in; separate means the failure
 *   is reported as a missing control with the grant that fixes it, rather than
 *   as a failed restore the operator retries from the start.
 *
 * Rows come through {@see StreamedRows}, so a 500 MB table is written with flat
 * memory, which is the same reason §8.8.2 reads archives in chunks.
 */
final class DatabaseDump
{
    /** Bumped when the file format changes in a way a restore must notice. */
    public const string FORMAT = 'docup.dump/1';

    private const int ROWS_PER_INSERT = 200;

    /** Whichever comes first, so that long rows fit in memory and in one packet of the server's. */
    private const int BYTES_PER_INSERT = 1_048_576;

    /** The marker `DatabaseRestore` and the `mysql` client both switch on. */
    public const string TRIGGER_SECTION = '-- SECTION: triggers';

    /**
     * Two dollars, the convention `mysqldump` uses, chosen for that reason:
     * an operator reading this file has seen it before.
     */
    public const string TRIGGER_DELIMITER = '$$';

    /** Numeric types written without quotes. */
    private const array NUMERIC = [
        'tinyint', 'smallint', 'mediumint', 'int', 'bigint',
        'decimal', 'float', 'double', 'bit',
    ];

    private const array BINARY = [
        'binary', 'varbinary', 'blob', 'tinyblob', 'mediumblob', 'longblob',
    ];

    /**
     * @param  resource  $handle  an open, writable stream
     * @param  list<string>  $skip  tables to omit; every one is recorded in the manifest
     * @return array{format: string, schema: string, server: string, tables: array<string, int>, skipped: list<string>, triggers: list<string>, bytes: int}
     */
    public function writeTo(mixed $handle, array $skip = []): array
    {
        /*
         * 🛑 One snapshot for every table (RM-666, §15.2). Each table was read
         * in its own autocommit statement, alphabetically, so a publish
         * between two of them left a dump whose versions named manifests, or
         * manifests builds, that it did not hold; the restore turns foreign
         * keys off, and nothing said so. Inside a caller's transaction the
         * reads already share one view, and a START TRANSACTION here would
         * commit the caller's work, so it is opened only when none is.
         */
        if (DB::transactionLevel() > 0) {
            return $this->dumpTo($handle, $skip);
        }

        DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        DB::statement('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY');

        try {
            return $this->dumpTo($handle, $skip);
        } finally {
            DB::statement('COMMIT');
        }
    }

    /**
     * @param  resource  $handle
     * @param  list<string>  $skip
     * @return array{format: string, schema: string, server: string, tables: array<string, int>, skipped: list<string>, triggers: list<string>, bytes: int}
     */
    private function dumpTo(mixed $handle, array $skip): array
    {
        $schema = (string) DB::connection()->getDatabaseName();
        /** @var object{v: string} $version */
        $version = DB::selectOne('SELECT VERSION() AS v');
        $server = $version->v;
        $bytes = 0;
        $counts = [];

        $bytes += $this->write($handle, $this->header($schema, $server));

        $tables = [];

        foreach ($this->tables($schema) as $table) {
            if (in_array($table, $skip, true)) {
                continue;
            }

            $tables[] = $table;
        }

        foreach ($tables as $table) {
            $bytes += $this->write($handle, PHP_EOL.'-- table: '.$table.PHP_EOL);
            $bytes += $this->write($handle, 'DROP TABLE IF EXISTS `'.$table.'`;'.PHP_EOL);
            $bytes += $this->write($handle, $this->createTable($table).';'.PHP_EOL);

            [$written, $rows] = $this->writeRows($handle, $schema, $table);

            $bytes += $written;
            $counts[$table] = $rows;
        }

        $triggers = $this->triggerNames($schema, $tables);

        if ($triggers !== []) {
            $bytes += $this->write($handle, PHP_EOL.self::TRIGGER_SECTION.PHP_EOL);
            $bytes += $this->write($handle, '--'.PHP_EOL);
            $bytes += $this->write(
                $handle,
                '-- SPEC 8.22.1 append-only enforcement. CREATE TRIGGER needs SUPER'.PHP_EOL
                .'-- while binary logging is on, which the application user must never'.PHP_EOL
                .'-- hold, so docup:restore applies these last and reports a privilege'.PHP_EOL
                .'-- failure as a missing control rather than a failed restore. Fix one'.PHP_EOL
                .'-- by re-running deploy/mysql/init/10-audit-append-only.sql as an'.PHP_EOL
                .'-- administrator; it is idempotent and it is what created them.'.PHP_EOL,
            );

            /*
             * 🛑 DELIMITER, because a trigger body contains semicolons.
             *
             * The directive is CLIENT-side: `mysql` understands it and PDO does
             * not, which is why `DatabaseRestore` reads this section
             * delimiter-aware instead of splitting the file on `;`. Writing it
             * is what keeps the file's second promise - restorable by the
             * `mysql` binary the operator already has - true. Without it that
             * client stops inside the first BEGIN with a syntax error, after
             * the data has been restored, so the restore looks finished and the
             * §8.22.1 append-only control is simply missing.
             */
            $bytes += $this->write($handle, 'DELIMITER '.self::TRIGGER_DELIMITER.PHP_EOL);

            foreach ($triggers as $trigger) {
                $bytes += $this->write($handle, 'DROP TRIGGER IF EXISTS `'.$trigger.'`'.self::TRIGGER_DELIMITER.PHP_EOL);
                $bytes += $this->write($handle, $this->createTrigger($trigger).self::TRIGGER_DELIMITER.PHP_EOL);
            }

            $bytes += $this->write($handle, 'DELIMITER ;'.PHP_EOL);
        }

        $bytes += $this->write($handle, PHP_EOL.$this->footer());

        return [
            'format' => self::FORMAT,
            'schema' => $schema,
            'server' => $server,
            'tables' => $counts,
            'skipped' => $skip,
            'triggers' => $triggers,
            'bytes' => $bytes,
        ];
    }

    /**
     * Base tables in the schema, alphabetically.
     *
     * Alphabetically rather than in dependency order on purpose: the file
     * disables foreign-key checks for its whole length, because a dependency
     * order over 96 tables with cyclic references does not exist, and a dump
     * that has to be topologically sortable is a dump that breaks the next time
     * somebody adds a self-referencing column.
     *
     * @return list<string>
     */
    public function tables(string $schema): array
    {
        /** @var list<object{TABLE_NAME: string}> $rows */
        $rows = DB::select(
            'SELECT TABLE_NAME FROM information_schema.TABLES '
            .'WHERE TABLE_SCHEMA = ? AND TABLE_TYPE = ? ORDER BY TABLE_NAME',
            [$schema, 'BASE TABLE'],
        );

        return array_map(static fn (object $row): string => $row->TABLE_NAME, $rows);
    }

    /** The server's own DDL for a table, partitions and all. */
    public function createTable(string $table): string
    {
        /** @var object{'Create Table': string} $row */
        $row = DB::selectOne('SHOW CREATE TABLE `'.$this->identifier($table).'`');

        /** @var string $ddl */
        $ddl = $row->{'Create Table'};

        return $ddl;
    }

    /**
     * The triggers of the tables this dump actually carries.
     *
     * 🛑 Filtered by table, not schema-wide. A dump that omits `audit_events`
     * and carries its append-only trigger produces a restore that fails
     * creating a trigger on a table that is not there — and the failure is
     * reported as a missing security control, which sends the operator looking
     * for a privilege problem they do not have. The skip list is the operator's
     * to use (`--skip-table`), so this has to hold for any subset of it.
     *
     * @param  list<string>  $tables  the tables being dumped
     * @return list<string>
     */
    public function triggerNames(string $schema, ?array $tables = null): array
    {
        /** @var list<object{TRIGGER_NAME: string, EVENT_OBJECT_TABLE: string}> $rows */
        $rows = DB::select(
            'SELECT TRIGGER_NAME, EVENT_OBJECT_TABLE FROM information_schema.TRIGGERS '
            .'WHERE TRIGGER_SCHEMA = ? ORDER BY TRIGGER_NAME',
            [$schema],
        );

        $names = [];

        foreach ($rows as $row) {
            if ($tables !== null && ! in_array($row->EVENT_OBJECT_TABLE, $tables, true)) {
                continue;
            }

            $names[] = $row->TRIGGER_NAME;
        }

        return $names;
    }

    private function createTrigger(string $trigger): string
    {
        /** @var object{'SQL Original Statement': string} $row */
        $row = DB::selectOne('SHOW CREATE TRIGGER `'.$this->identifier($trigger).'`');

        /** @var string $ddl */
        $ddl = $row->{'SQL Original Statement'};

        /*
         * SHOW CREATE TRIGGER returns the statement with a DEFINER clause
         * naming the principal that created it - on a development stack that is
         * `root@localhost`, and on an installation it is whichever account the
         * administrator ran the init SQL as. Stripped, because the target host
         * may well not have that account, and a DEFINER that does not exist
         * makes the CREATE fail with an error naming a user rather than a
         * privilege - which sends the operator looking for the wrong thing.
         */
        return (string) preg_replace('/^CREATE DEFINER=\S+ /', 'CREATE ', $ddl);
    }

    /**
     * @param  resource  $handle
     * @return array{0: int, 1: int} bytes written, rows written
     */
    private function writeRows(mixed $handle, string $schema, string $table): array
    {
        $columns = $this->columns($schema, $table);

        if ($columns === []) {
            return [0, 0];
        }

        $names = array_keys($columns);
        $list = implode(', ', array_map(static fn (string $name): string => '`'.$name.'`', $names));
        $select = 'SELECT '.$list.' FROM `'.$this->identifier($table).'`';

        $bytes = 0;
        $rows = 0;
        $buffer = [];
        $buffered = 0;

        foreach (StreamedRows::of($select) as $row) {
            /** @var array<string, mixed> $values */
            $values = (array) $row;
            $literals = [];

            foreach ($columns as $name => $type) {
                $literals[] = $this->literal($values[$name] ?? null, $type);
            }

            $tuple = '('.implode(',', $literals).')';
            $buffer[] = $tuple;
            $buffered += strlen($tuple);
            $rows++;

            if (count($buffer) >= self::ROWS_PER_INSERT || $buffered >= self::BYTES_PER_INSERT) {
                $bytes += $this->write($handle, $this->insert($table, $list, $buffer));
                $buffer = [];
                $buffered = 0;
            }
        }

        if ($buffer !== []) {
            $bytes += $this->write($handle, $this->insert($table, $list, $buffer));
        }

        return [$bytes, $rows];
    }

    /** @param  list<string>  $tuples */
    private function insert(string $table, string $columns, array $tuples): string
    {
        return 'INSERT INTO `'.$table.'` ('.$columns.') VALUES'.PHP_EOL
            .implode(','.PHP_EOL, $tuples).';'.PHP_EOL;
    }

    /**
     * The insertable columns of a table, mapped to their data type.
     *
     * 🛑 Generated columns are excluded here, which is the one place it can be
     * done once for all 115 of them.
     *
     * @return array<string, string>
     */
    public function columns(string $schema, string $table): array
    {
        /** @var list<object{COLUMN_NAME: string, DATA_TYPE: string, GENERATION_EXPRESSION: string|null}> $rows */
        $rows = DB::select(
            'SELECT COLUMN_NAME, DATA_TYPE, GENERATION_EXPRESSION FROM information_schema.COLUMNS '
            .'WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION',
            [$schema, $table],
        );

        $columns = [];

        foreach ($rows as $row) {
            /*
             * 🛑 A generated column, by its expression. EXTRA reads
             * DEFAULT_GENERATED for an ordinary column whose default is an
             * expression, CURRENT_TIMESTAMP included, and matching GENERATED
             * there left its values out of every backup: failed_jobs.failed_at
             * restored as the moment of the restore (RM-803, B31-5).
             */
            if (($row->GENERATION_EXPRESSION ?? '') !== '') {
                continue;
            }

            $columns[$row->COLUMN_NAME] = strtolower($row->DATA_TYPE);
        }

        return $columns;
    }

    /**
     * One value as a SQL literal, by its declared type.
     *
     * 🛑 A non-scalar here is refused rather than cast. PDO returns a column
     * as `string|int|float|bool|null`, so anything else means the row was not
     * read the way this class believes it was — and the cast that would hide
     * that writes `Array` or an object id into the dump as a value, which
     * restores without complaint.
     *
     * @throws \RuntimeException
     */
    private function literal(mixed $value, string $type): string
    {
        if ($value === null) {
            return 'NULL';
        }

        if (! is_scalar($value)) {
            throw new \RuntimeException(
                'a column value of type '.get_debug_type($value).' cannot be written as a literal',
            );
        }

        $text = is_bool($value) ? ($value ? '1' : '0') : (string) $value;

        if (in_array($type, self::BINARY, true)) {
            return "X'".bin2hex($text)."'";
        }

        if (in_array($type, self::NUMERIC, true) && is_numeric($text)) {
            return $text;
        }

        /*
         * Quoted by PDO against the live connection, so the escaping matches
         * the charset the restore will read it back under. A hand-rolled
         * addslashes() is where multi-byte injection lives.
         */
        return (string) DB::connection()->getPdo()->quote($text);
    }

    /**
     * 🛑 Backtick-quoted identifiers are interpolated, so a backtick in one
     * would end the quoting. No DocUp table or trigger has one; the refusal is
     * here because the alternative is a string that looks safe by convention.
     */
    private function identifier(string $name): string
    {
        if (str_contains($name, '`')) {
            throw new \RuntimeException('identifier contains a backtick and cannot be quoted: '.$name);
        }

        return $name;
    }

    private function header(string $schema, string $server): string
    {
        return '-- '.self::FORMAT.PHP_EOL
            .'-- schema: '.$schema.PHP_EOL
            .'-- server: '.$server.PHP_EOL
            .'-- written: '.gmdate('c').PHP_EOL
            .'--'.PHP_EOL
            .'-- Restorable by docup:restore or by the mysql client. SPEC 15.2.'.PHP_EOL
            .PHP_EOL
            .'SET NAMES utf8mb4;'.PHP_EOL
            ."SET time_zone = '+00:00';".PHP_EOL
            .'SET FOREIGN_KEY_CHECKS = 0;'.PHP_EOL
            ."SET SQL_MODE = 'NO_AUTO_VALUE_ON_ZERO';".PHP_EOL;
    }

    private function footer(): string
    {
        return 'SET FOREIGN_KEY_CHECKS = 1;'.PHP_EOL
            .'-- end of dump'.PHP_EOL;
    }

    /** @param  resource  $handle */
    private function write(mixed $handle, string $text): int
    {
        $written = fwrite($handle, $text);

        if ($written === false) {
            throw new \RuntimeException('the dump stream refused a write; the backup is incomplete');
        }

        return $written;
    }
}
