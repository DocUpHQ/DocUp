<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Operations;

use App\Operations\DatabaseDump;
use App\Operations\DatabaseRestore;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The statement-level hazards of a hand-written dump, against a real MySQL.
 *
 * One throwaway table, dropped and restored, carrying every shape that breaks
 * a naive dumper: a `BINARY(16)` primary key, a generated column, JSON, a
 * value holding a quote and a semicolon, a multi-line value, a backslash, a
 * NULL and a decimal. 🛑 Each of these has a specific failure mode and none of
 * them is an error — they all produce a restore that reports success:
 *
 * - a binary key written as a quoted string comes back with different bytes,
 *   so the row is present and nothing references it;
 * - a generated column in the INSERT list is rejected by MySQL, which is the
 *   one that fails loudly, and there are 115 of them in this schema;
 * - a semicolon inside a quoted value splits the statement, and the first half
 *   is often valid SQL.
 *
 * 🛑 No `DatabaseTransactions` here. The DDL this test runs commits
 * implicitly, so a transaction would be a false promise; the table is dropped
 * in `tearDown` instead, and nothing else in the schema is touched — the dump
 * is taken with every other table skipped.
 */
final class DumpRoundTripTest extends TestCase
{
    private const string TABLE = 'dump_round_trip_fixture';

    protected function setUp(): void
    {
        parent::setUp();

        DB::unprepared('DROP TABLE IF EXISTS `'.self::TABLE.'`');
        DB::unprepared(
            'CREATE TABLE `'.self::TABLE.'` ('
            .'`id` BINARY(16) NOT NULL, '
            .'`label` VARCHAR(255) NOT NULL, '
            .'`body` LONGTEXT NULL, '
            .'`payload` JSON NULL, '
            .'`amount` DECIMAL(12,2) NOT NULL DEFAULT 0, '
            .'`id_text` VARCHAR(36) GENERATED ALWAYS AS (LOWER(HEX(`id`))) VIRTUAL, '
            .'`created_at` DATETIME(3) NULL, '
            // RM-803 (B31-5): a computed default, which EXTRA calls DEFAULT_GENERATED.
            .'`noted_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, '
            .'PRIMARY KEY (`id`)'
            .') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4',
        );
    }

    protected function tearDown(): void
    {
        DB::unprepared('DROP TABLE IF EXISTS `'.self::TABLE.'`');

        parent::tearDown();
    }

    /**
     * 🛑 RM-471: a table larger than PHP's memory is dumped. 40 MB of rows here,
     * in far less than 40 MB, because at 128 MB the backup of a real
     * installation stopped, and every one after it.
     */
    public function test_a_table_is_dumped_without_being_held_in_memory(): void
    {
        foreach (range(1, 40) as $row) {
            DB::insert(
                'INSERT INTO `'.self::TABLE.'` (`id`, `label`, `body`) VALUES (UUID_TO_BIN(UUID()), ?, REPEAT(?, 1048576))',
                ['row '.$row, 'x'],
            );
        }

        $file = tmpfile();
        $this->assertIsResource($file);
        gc_collect_cycles();
        memory_reset_peak_usage();
        $before = memory_get_usage();

        $skip = array_values(array_diff(app(DatabaseDump::class)->tables((string) DB::getDatabaseName()), [self::TABLE]));
        $result = app(DatabaseDump::class)->writeTo($file, $skip);

        $this->assertSame(40, $result['tables'][self::TABLE] ?? null);
        $this->assertGreaterThan(40 * 1_048_576, fstat($file)['size'] ?? 0);
        $this->assertLessThan(16 * 1_048_576, memory_get_peak_usage() - $before);
        $this->assertSame(1, DB::scalar('SELECT 1'), 'the connection is left as it was');
    }

    /**
     * 🛑 Dump, drop, restore, and every byte is where it was.
     *
     * The comparison is database state against database state, read back with
     * one `SELECT` before and after. Comparing against the values the test
     * inserted would be wrong in both directions: MySQL normalises a JSON
     * document on the way in, so `é` is stored as the character it
     * denotes, and a test asserting the literal would fail against a correct
     * dump. What "byte-identical" means here is that the rows the server holds
     * after the restore are the rows it held before it.
     */
    public function test_a_table_survives_a_dump_and_a_restore(): void
    {
        $this->seedRows();

        $before = $this->contents();
        $dump = $this->dump();

        DB::unprepared('DROP TABLE `'.self::TABLE.'`');

        $applied = $this->apply($dump);

        $this->assertGreaterThanOrEqual(2, $applied['statements']);
        $this->assertSame([], $applied['trigger_failures']);

        $after = $this->contents();

        $this->assertSame($before, $after, 'the restored rows differ from the rows that were dumped');
        $this->assertCount(2, $after);

        // Named, because each of these is a different silent corruption and a
        // diff of two large arrays does not say which one happened.
        $this->assertSame($before[0]['id'], $after[0]['id'], 'the BINARY(16) key did not survive');
        $this->assertSame($before[0]['id_text'], $after[0]['id_text'], 'the generated column was not recomputed');
        $this->assertSame($before[0]['body'], $after[0]['body'], 'a multi-line value with a backslash did not survive');
        $this->assertSame($before[0]['payload'], $after[0]['payload'], 'the JSON document did not survive');
        $this->assertNull($after[1]['body'], 'a NULL came back as something else');
        $this->assertSame('2020-01-02 03:04:05', $after[0]['noted_at'], 'a column with a computed default restored as the restore time (RM-803, B31-5)');
    }

    /** 🛑 115 generated columns, and not one of them in an INSERT. */
    public function test_no_insert_names_a_generated_column(): void
    {
        $this->seedRows();

        $this->assertStringNotContainsString('id_text', $this->insertSection($this->dump()));
    }

    /** 🛑 A binary value is a hex literal, never a quoted string. */
    public function test_a_binary_key_is_written_as_a_hex_literal(): void
    {
        $rows = $this->seedRows();
        $inserts = $this->insertSection($this->dump());

        $this->assertStringContainsString("X'".bin2hex((string) $rows[0]['id'])."'", $inserts);
    }

    /**
     * 🛑 The delimiter parser, and the failure isolation around it.
     *
     * The statement below holds four semicolons inside one body. A reader that
     * splits the file on `;` sends `CREATE TRIGGER ... BEGIN` to the server by
     * itself, and what comes back is a syntax error naming a line number in a
     * file nobody wrote by hand. This asserts the section is read as ONE
     * statement, and that its failure is collected rather than thrown — which
     * is what lets a restore finish and still report a missing control.
     */
    public function test_the_trigger_section_is_read_as_whole_statements(): void
    {
        $dump = '-- docup.dump/1'.PHP_EOL
            .'SET FOREIGN_KEY_CHECKS = 0;'.PHP_EOL
            .DatabaseDump::TRIGGER_SECTION.PHP_EOL
            .'DELIMITER '.DatabaseDump::TRIGGER_DELIMITER.PHP_EOL
            .'CREATE TRIGGER `dump_round_trip_guard` BEFORE UPDATE ON `'.self::TABLE.'` FOR EACH ROW BEGIN'.PHP_EOL
            .'    SET @a = 1;'.PHP_EOL
            .'    SET @b = 2;'.PHP_EOL
            ."    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'no; not like that';".PHP_EOL
            .'END'.DatabaseDump::TRIGGER_DELIMITER.PHP_EOL
            .'DELIMITER ;'.PHP_EOL;

        $applied = $this->apply($dump);

        /*
         * 🛑 ONE trigger statement, however it turned out. Whether the CREATE
         * succeeds depends on a server privilege this test deliberately does
         * not require: `CREATE TRIGGER` needs SUPER while binary logging is on,
         * which the application user must never hold, so on a stock MySQL the
         * statement is attempted and refused. What is under test is the READER
         * — a parser that split the body on its inner semicolons would produce
         * three fragments, so the count would not be one either way.
         *
         * An earlier version asserted `triggers === 1` and passed only on a
         * server where `log_bin_trust_function_creators` happened to be on. CI
         * found it. A test whose result depends on an undeclared server
         * variable is worse than no test, because it reports a privilege as a
         * parser bug.
         */
        $this->assertSame(
            1,
            $applied['triggers'] + count($applied['trigger_failures']),
            'the body was split on its inner semicolons',
        );
        $this->assertSame(1, $applied['statements']);
    }

    /**
     * @S@ The trigger count means triggers, and the section's tolerance stops at
     * the triggers.
     *
     * A real dump closes with `SET FOREIGN_KEY_CHECKS = 1` AFTER the final
     * `DELIMITER ;`, so that statement lands inside the trigger section. Counted
     * as a trigger it made `docup:restore` report "9 triggers" for four @D@ a
     * number an operator is meant to compare against `docup:doctor`. Worse, the
     * section swallows failures by design, so had that statement failed, the
     * restore would have reported a missing CONTROL while actually leaving
     * foreign-key checking off on a schema it told the operator had restored.
     */
    public function test_the_trigger_section_counts_only_triggers(): void
    {
        $dump = '-- docup.dump/1'.PHP_EOL
            .'SET FOREIGN_KEY_CHECKS = 0;'.PHP_EOL
            .DatabaseDump::TRIGGER_SECTION.PHP_EOL
            .'DELIMITER '.DatabaseDump::TRIGGER_DELIMITER.PHP_EOL
            .'DROP TRIGGER IF EXISTS `dump_round_trip_guard`'.DatabaseDump::TRIGGER_DELIMITER.PHP_EOL
            .'CREATE TRIGGER `dump_round_trip_guard` BEFORE UPDATE ON `'.self::TABLE.'` FOR EACH ROW BEGIN'.PHP_EOL
            ."    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'no';".PHP_EOL
            .'END'.DatabaseDump::TRIGGER_DELIMITER.PHP_EOL
            .'DELIMITER ;'.PHP_EOL
            .'SET FOREIGN_KEY_CHECKS = 1;'.PHP_EOL;

        $applied = $this->apply($dump);

        /*
         * Privilege-independent for the reason the test above gives: the CREATE
         * may legitimately be refused. What is pinned is the CLASSIFICATION —
         * one trigger statement, and the DROP and the trailing SET counted as
         * neither a trigger nor a trigger failure.
         */
        $this->assertSame(
            1,
            $applied['triggers'] + count($applied['trigger_failures']),
            'the DROP and the SET were counted as triggers',
        );
        $this->assertSame(2, $applied['statements'], 'the trailing SET was not applied as an ordinary statement');
    }

    /**
     * @S@ A non-trigger statement in the trigger section still fails loudly.
     *
     * The other half of the rule above: tolerance is for the controls, which an
     * unprivileged restore legitimately cannot create. Anything else in there
     * is ordinary SQL, and a failure is a failed restore.
     */
    public function test_a_broken_statement_in_the_trigger_section_is_not_swallowed(): void
    {
        $dump = '-- docup.dump/1'.PHP_EOL
            .DatabaseDump::TRIGGER_SECTION.PHP_EOL
            .'SET SESSION no_such_variable_at_all = 1;'.PHP_EOL;

        $this->expectException(QueryException::class);

        $this->apply($dump);
    }

    /**
     * 🛑 A semicolon inside a value is not a statement end.
     *
     * `PDO::quote()` writes a backslash escape, so the parser has to know
     * MySQL's string rules rather than SQL's. A value of `it's; fine` is what
     * a reader who did not would break on.
     */
    public function test_a_quoted_semicolon_does_not_end_a_statement(): void
    {
        $this->seedRows();

        $dump = $this->dump();

        DB::unprepared('DROP TABLE `'.self::TABLE.'`');

        $this->apply($dump);

        /** @var object{c: int} $count */
        $count = DB::selectOne(
            'SELECT COUNT(*) AS c FROM `'.self::TABLE.'` WHERE `label` LIKE ?',
            ['%semicolon%'],
        );

        $this->assertSame(1, (int) $count->c);
    }

    /** 🛑 A dump cut off mid-statement is refused, not half-applied. */
    public function test_a_truncated_dump_is_refused(): void
    {
        $this->seedRows();

        $dump = $this->dump();
        $truncated = substr($dump, 0, (int) (strlen($dump) * 0.6));

        DB::unprepared('DROP TABLE `'.self::TABLE.'`');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('truncated');

        $this->apply($truncated);
    }

    /**
     * 🛑 A trigger belonging to a skipped table is not carried.
     *
     * Every other table is skipped in this file, so the four §8.22.1
     * append-only triggers must not appear in the dump: applying them would
     * drop and fail to recreate the real controls in the test schema, which is
     * the same damage a careless `--skip-table` would do on an installation.
     */
    public function test_a_skipped_tables_trigger_is_not_carried(): void
    {
        $dump = $this->dump();

        $this->assertStringNotContainsString('audit_events_no_update', $dump);
        $this->assertStringNotContainsString(DatabaseDump::TRIGGER_SECTION, $dump);
    }

    /**
     * Every row as the server holds it, with the binary key hex-encoded so a
     * failure prints something a person can compare.
     *
     * @return list<array<string, string|null>>
     */
    private function contents(): array
    {
        /** @var list<object> $rows */
        $rows = DB::select('SELECT * FROM `'.self::TABLE.'` ORDER BY `label`');

        return array_map(static function (object $row): array {
            /** @var array<string, mixed> $values */
            $values = (array) $row;

            $values['id'] = bin2hex((string) $values['id']);

            return array_map(
                static fn (mixed $value): ?string => $value === null ? null : (string) $value,
                $values,
            );
        }, $rows);
    }

    /** @return list<array{id: string, label: string, body: string|null, payload: string|null, amount: string}> */
    private function seedRows(): array
    {
        $rows = [
            [
                'id' => random_bytes(16),
                'label' => 'a semicolon and a quote: it'."\'".'s; fine',
                'body' => 'two'.PHP_EOL.'lines and a backslash \\ and a tab'.chr(9).'end',
                'payload' => '{"nested": {"unicode": "caf\u00e9"}}',
                'amount' => '1234.56',
            ],
            [
                'id' => random_bytes(16),
                'label' => 'b nulls',
                'body' => null,
                'payload' => null,
                'amount' => '0.00',
            ],
        ];

        foreach ($rows as $row) {
            DB::insert(
                'INSERT INTO `'.self::TABLE.'` (`id`, `label`, `body`, `payload`, `amount`, `created_at`, `noted_at`) '
                .'VALUES (?, ?, ?, ?, ?, ?, ?)',
                [$row['id'], $row['label'], $row['body'], $row['payload'], $row['amount'], '2026-12-08 00:00:00.000', '2020-01-02 03:04:05'],
            );
        }

        return $rows;
    }

    /** The dump of this one table, with every other table skipped. */
    private function dump(): string
    {
        $dump = app(DatabaseDump::class);
        $schema = (string) DB::connection()->getDatabaseName();

        $skip = array_values(array_filter(
            $dump->tables($schema),
            static fn (string $table): bool => $table !== self::TABLE,
        ));

        $handle = fopen('php://temp', 'r+b');

        if ($handle === false) {
            $this->fail('no temporary stream');
        }

        $dump->writeTo($handle, $skip);
        rewind($handle);

        $contents = (string) stream_get_contents($handle);
        fclose($handle);

        return $contents;
    }

    /** @return array{statements: int, triggers: int, trigger_failures: list<string>} */
    private function apply(string $dump): array
    {
        $handle = fopen('php://temp', 'r+b');

        if ($handle === false) {
            $this->fail('no temporary stream');
        }

        fwrite($handle, $dump);
        rewind($handle);

        try {
            return app(DatabaseRestore::class)->apply($handle);
        } finally {
            fclose($handle);
        }
    }

    private function insertSection(string $dump): string
    {
        $lines = array_filter(
            explode(PHP_EOL, $dump),
            static fn (string $line): bool => str_starts_with($line, 'INSERT INTO') || str_starts_with($line, '('),
        );

        return implode(PHP_EOL, $lines);
    }
}
