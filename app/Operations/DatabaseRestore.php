<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Operations;

use Illuminate\Support\Facades\DB;

/**
 * Applies a `DatabaseDump` file. The read side of §15.2.
 *
 * 🛑 **The trigger section is applied last and its failures are reported
 * separately.** §8.22.1's append-only triggers are created by a database
 * ADMINISTRATOR, from deploy/mysql/init/10-audit-append-only.sql, because a
 * table-scoped REVOKE is inexpressible against a schema grant and CREATE
 * TRIGGER needs SUPER while binary logging is on. The application's user holds
 * neither, by design. So on a restore run as that user, the data goes in and
 * the triggers do not. Both outcomes are real and they are not the same incident:
 * one is a restore that failed, the other is a restore that succeeded without
 * a control. Reporting them as one would mean either an operator retrying a
 * restore that worked, or - far worse - an installation running with
 * `audit_events` mutable and nothing saying so.
 *
 * 🛑 **The file is read as a stream, statement by statement.** A 20 GB dump
 * cannot be `file_get_contents()`-ed, and `explode(';')` would split the trigger
 * bodies in the middle. The reader is delimiter-aware for that reason, and
 * string-aware so a semicolon inside a quoted value is not a statement end -
 * which, with 2,000 rows of free text in a real installation, it will be.
 */
final class DatabaseRestore
{
    /**
     * @param  resource  $handle  an open, readable stream positioned at the start
     * @return array{statements: int, triggers: int, trigger_failures: list<string>}
     *
     * @throws \RuntimeException when a statement outside the trigger section fails
     */
    public function apply(mixed $handle): array
    {
        $statements = 0;
        $triggers = 0;
        $failures = [];
        $inTriggerSection = false;
        $delimiter = ';';
        $buffer = '';

        while (($line = fgets($handle)) !== false) {
            if (str_starts_with($line, DatabaseDump::TRIGGER_SECTION)) {
                $inTriggerSection = true;

                continue;
            }

            if (str_starts_with($line, 'DELIMITER ')) {
                $delimiter = trim(substr($line, 10));

                continue;
            }

            if ($this->isComment($line) && $buffer === '') {
                continue;
            }

            $buffer .= $line;

            if (! $this->endsWithDelimiter($buffer, $delimiter)) {
                continue;
            }

            $statement = trim(substr(rtrim($buffer), 0, -strlen($delimiter)));
            $buffer = '';

            if ($statement === '') {
                continue;
            }

            if ($inTriggerSection && $this->isTriggerStatement($statement)) {
                $isCreate = stripos($statement, 'CREATE TRIGGER') === 0;

                try {
                    /**
                     * 🛑 `unprepared()` asks for a `literal-string` and this is
                     * not one: Larastan's rule exists so no caller can build SQL
                     * out of request data, and executing a file of SQL is this
                     * class's entire purpose. Ignored here with the containment
                     * written down rather than silenced in the baseline, because
                     * the next person to read this line deserves the argument:
                     *
                     * - the file is named by an operator on the command line,
                     *   who already holds database credentials. Nothing a
                     *   request can reach chooses it.
                     * - `Restore::preflight()` verifies the dump against the
                     *   digest in the manifest before `run()` is called, so a
                     *   file altered after `docup:backup` wrote it is refused.
                     * - there is no narrower primitive. A prepared statement
                     *   cannot carry DDL, and 96 `CREATE TABLE` statements are
                     *   what a restore is.
                     *
                     * @phpstan-ignore argument.type
                     */
                    DB::unprepared($statement);

                    if ($isCreate) {
                        $triggers++;
                    }
                } catch (\Throwable $failure) {
                    /*
                     * Only the CREATE is reported. A `DROP TRIGGER IF EXISTS`
                     * that fails for want of the TRIGGER privilege is followed
                     * immediately by a CREATE that fails for the same reason,
                     * so reporting both would print the same incident twice
                     * under two messages — and the operator has to decide
                     * whether they are one problem or two.
                     */
                    if ($isCreate) {
                        $failures[] = $failure->getMessage();
                    }
                }

                continue;
            }

            /** @phpstan-ignore argument.type (the same dump file; the reason is above) */
            DB::unprepared($statement);
            $statements++;
        }

        if (trim($buffer) !== '') {
            throw new \RuntimeException(
                'the dump ended mid-statement; it is truncated and nothing further was applied',
            );
        }

        return [
            'statements' => $statements,
            'triggers' => $triggers,
            'trigger_failures' => $failures,
        ];
    }

    /**
     * Whether a statement in the trigger section is one of the triggers.
     *
     * 🛑 The section is error-TOLERANT, and that tolerance must not extend past
     * the triggers themselves. The dump closes with `SET FOREIGN_KEY_CHECKS =
     * 1` after the final `DELIMITER ;`, which lands inside the section: counted
     * as a trigger it made `docup:restore` report "9 triggers" for four, and
     * swallowed as a trigger failure it would leave constraint checking off on
     * a schema the operator was told had restored. A statement here that is not
     * a trigger is applied strictly, like any other.
     */
    private function isTriggerStatement(string $statement): bool
    {
        return stripos($statement, 'CREATE TRIGGER') === 0
            || stripos($statement, 'DROP TRIGGER') === 0;
    }

    private function isComment(string $line): bool
    {
        $trimmed = ltrim($line);

        return $trimmed === PHP_EOL || trim($trimmed) === '' || str_starts_with($trimmed, '--');
    }

    /**
     * Whether the buffer ends on an unquoted delimiter.
     *
     * 🛑 Quote-aware, and the quoting rules are MySQL's rather than SQL's: a
     * backslash escapes inside a string literal (unless NO_BACKSLASH_ESCAPES,
     * which this dump does not set), and a doubled quote is a literal quote.
     * `PDO::quote()` writes both forms, so a parser that knows only one of them
     * splits a statement in half on a value containing `\';` - and the half
     * that reaches the server is syntactically valid often enough to be
     * frightening.
     */
    private function endsWithDelimiter(string $buffer, string $delimiter): bool
    {
        $trimmed = rtrim($buffer);

        if (! str_ends_with($trimmed, $delimiter)) {
            return false;
        }

        $inString = null;
        $length = strlen($trimmed);

        for ($i = 0; $i < $length; $i++) {
            $char = $trimmed[$i];

            if ($inString !== null) {
                if ($char === '\\') {
                    $i++;

                    continue;
                }

                if ($char === $inString) {
                    $inString = null;
                }

                continue;
            }

            if ($char === "'" || $char === '"') {
                $inString = $char;
            }
        }

        return $inString === null;
    }
}
