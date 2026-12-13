<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\DataProtection;

use App\DataProtection\DataSubject;
use App\DataProtection\ErasureAction;
use App\DataProtection\PersonalDataRegister;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\TestCase;

/**
 * 🛑 §8.22.7's column-coverage test. This file is the clause.
 *
 * "Every column MUST carry a data-classification annotation; CI MUST fail when
 * an unclassified column is introduced; and `dsar:export` and `erase` MUST be
 * verified complete against that classification by an automated
 * column-coverage test. This is what makes erasure coverage *provable* rather
 * than asserted."
 *
 * Phase 35's exit criterion restates it as a thing that must actually fail:
 * "adding a classified personal-data column without extending the export fails
 * CI".
 *
 * ## Why this shape and not a list of assertions about the export
 *
 * The failure §8.22.7 guards against is not a wrong decision — it is a
 * decision nobody made. A column added with a `personal` annotation and no
 * export entry produces an export that runs, succeeds, and silently omits it.
 * Nothing in the product behaves differently; the only observable consequence
 * is that a subject-access request answered next year is incomplete, and
 * nobody involved will ever know.
 *
 * So the gate joins two independent registers — the schema's
 * `data_class_annotations`, written by the migration that created each column,
 * and {@see PersonalDataRegister}, which says what export and erasure do — and
 * fails on any column present in one and absent from the other. Neither
 * register can be satisfied by editing the other half.
 */
final class ColumnCoverageTest extends TestCase
{
    use DatabaseTransactions;

    /**
     * 🛑 Every column classified `personal` is covered by export and erasure.
     *
     * This is the assertion the exit criterion names. A new `personal` column
     * with no entry in the register fails here, and the message says which.
     */
    public function test_every_personal_column_is_covered(): void
    {
        $annotated = $this->annotated('personal');
        $declared = PersonalDataRegister::columns();

        $uncovered = array_values(array_diff($annotated, $declared));

        $this->assertSame(
            [],
            $uncovered,
            '🛑 §8.22.7: these columns are classified as personal data and `App\DataProtection\\'
                .'PersonalDataRegister` does not say what `dsar:export` exports or what `docup:erase` does to '
                .'them, so a subject-access request would answer incompletely and nothing would report it: '
                .implode(', ', $uncovered),
        );
    }

    /**
     * And nothing is declared that the schema does not classify as personal.
     *
     * The mirror direction, which catches a column that was reclassified or
     * dropped. A register entry for a column that no longer holds personal
     * data reads as coverage and is not.
     */
    public function test_nothing_is_declared_that_is_not_personal(): void
    {
        $annotated = $this->annotated('personal');
        $stale = array_values(array_diff(PersonalDataRegister::columns(), $annotated));

        $this->assertSame(
            [],
            $stale,
            'these columns are declared in the personal-data register and are not classified `personal` in '
                .'`data_class_annotations` — either the classification changed or the column is gone: '
                .implode(', ', $stale),
        );
    }

    /**
     * 🛑 A column classified `not_applicable` for erasure is never declared
     * erasable.
     *
     * §8.22.9: "Analytics visitor hashes make reader erasure impossible **by
     * design** — that is the point, and it is why the salt must be destroyed."
     * A register entry claiming to erase `page_views.visitor_hash` would be a
     * promise the product cannot keep, and the honest answer is the one the
     * clause gives.
     */
    public function test_a_not_applicable_column_is_not_claimed_as_erasable(): void
    {
        /** @var list<object{table_name: string, column_name: string}> $rows */
        $rows = DB::select(
            "SELECT `table_name`, `column_name` FROM `data_class_annotations` WHERE `erasure` = 'not_applicable'",
        );

        $declared = PersonalDataRegister::columns();
        $claimed = [];

        foreach ($rows as $row) {
            $column = $row->table_name.'.'.$row->column_name;

            if (in_array($column, $declared, true)) {
                $claimed[] = $column;
            }
        }

        $this->assertSame(
            [],
            $claimed,
            '§8.22.9: these columns are classified as not erasable and the register claims to erase them: '
                .implode(', ', $claimed),
        );
    }

    /**
     * 🛑 Keeping personal data is a decision, so it carries its reason.
     *
     * `Retain` and `OperatorAction` are the two outcomes that leave personal
     * data in place. A reader of this register a year from now has to be able
     * to tell "we thought about this and here is why" from "nobody got round
     * to it", and the only thing that distinguishes them is a written reason.
     */
    public function test_every_retained_column_states_why(): void
    {
        $silent = [];

        foreach (PersonalDataRegister::TABLES as $table => $entry) {
            foreach ($entry['columns'] as $column => $declared) {
                $stated = ($declared['why'] ?? '') !== '';

                if (in_array($declared['action'], [ErasureAction::Retain, ErasureAction::OperatorAction], true)
                    && ! $stated) {
                    $silent[] = $table.'.'.$column;
                }
            }
        }

        $this->assertSame(
            [],
            $silent,
            'these columns survive erasure with no stated reason, which is indistinguishable from an '
                .'oversight: '.implode(', ', $silent),
        );
    }

    /**
     * Every column the register names exists, in the register's spelling.
     *
     * A typo in a column name is a silent omission with a plausible-looking
     * entry beside it — the worst of the three possible states.
     */
    public function test_every_declared_column_exists(): void
    {
        $missing = [];

        foreach (PersonalDataRegister::TABLES as $table => $entry) {
            $columns = $this->schemaColumns($table);

            $named = array_merge(
                array_keys($entry['columns']),
                $entry['export'],
                $entry['via'] === null ? [] : [$entry['via']],
            );

            foreach ($named as $column) {
                if (! array_key_exists($column, $columns)) {
                    $missing[] = $table.'.'.$column;
                }
            }
        }

        $this->assertSame([], $missing, 'the register names columns the schema does not have: '.implode(', ', $missing));
    }

    /**
     * 🛑 An overwrite to `null` only where the column accepts null.
     *
     * Otherwise erasure fails at the database, mid-run, with some columns
     * already overwritten and some not — the one outcome worse than not
     * erasing, because the report says it worked for everything up to the
     * failure.
     */
    public function test_an_overwrite_to_null_targets_a_nullable_column(): void
    {
        $offenders = [];

        foreach (PersonalDataRegister::TABLES as $table => $entry) {
            $columns = $this->schemaColumns($table);

            foreach ($entry['columns'] as $column => $declared) {
                if ($declared['action'] !== ErasureAction::Overwrite) {
                    continue;
                }

                /*
                 * A null replacement means "null it". `users.email` declares a
                 * null replacement and is NOT NULL, because its value is
                 * generated per row — so the exemption is named rather than
                 * inferred from the shape.
                 */
                if ($table === 'users' && $column === 'email') {
                    continue;
                }

                if (($declared['replacement'] ?? null) === null && ($columns[$column] ?? 'YES') === 'NO') {
                    $offenders[] = $table.'.'.$column;
                }
            }
        }

        $this->assertSame(
            [],
            $offenders,
            'erasure would null a NOT NULL column and fail part-way through: '.implode(', ', $offenders),
        );
    }

    /**
     * Each subject has at least one table, so a subject is never a label with
     * nothing behind it.
     */
    public function test_every_subject_is_reachable(): void
    {
        foreach (DataSubject::cases() as $subject) {
            $this->assertNotSame(
                [],
                PersonalDataRegister::tablesFor($subject),
                $subject->value.' is declared as a data subject and no table holds its personal data',
            );
        }
    }

    /**
     * 🛑 And the other half of §8.22.7 still holds: no unclassified column.
     *
     * Re-asserted here rather than left to the gate's `docup:classify --check`
     * step, because it is a Phase 35 exit criterion in its own words — "a new
     * unclassified column fails CI" — and the coverage test above is only as
     * complete as the classification it reads.
     */
    public function test_no_column_is_unclassified(): void
    {
        $output = new BufferedOutput;

        $this->assertSame(
            0,
            Artisan::call('docup:classify', ['--check' => true], $output),
            '§8.22.7: a column carries no data classification, so the coverage test above cannot see it: '
                .$output->fetch(),
        );
    }

    /**
     * The `table.column` names annotated with the given classification.
     *
     * @return list<string>
     */
    private function annotated(string $classification): array
    {
        /** @var list<object{table_name: string, column_name: string}> $rows */
        $rows = DB::select(
            'SELECT `table_name`, `column_name` FROM `data_class_annotations` WHERE `classification` = ? '
                .'ORDER BY `table_name`, `column_name`',
            [$classification],
        );

        $columns = array_map(
            static fn (object $row): string => $row->table_name.'.'.$row->column_name,
            $rows,
        );

        sort($columns);

        return $columns;
    }

    /**
     * A table's columns, mapped to whether they accept null.
     *
     * @return array<string, string> column => 'YES'|'NO'
     */
    private function schemaColumns(string $table): array
    {
        /** @var list<object{Field: string, Null: string}> $rows */
        $rows = DB::select('SHOW COLUMNS FROM `'.$table.'`');

        $columns = [];

        foreach ($rows as $row) {
            $columns[$row->Field] = $row->Null;
        }

        return $columns;
    }
}
