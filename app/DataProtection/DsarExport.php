<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\DataProtection;

use App\Auth\OrganisationContext;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Support\Facades\DB;

/**
 * Builds a subject-access export from §8.22.7's register.
 *
 * 🛑 **Driven by {@see PersonalDataRegister}, never by a list written here.**
 * That is the whole of §8.22.7's "verified complete … by an automated
 * column-coverage test": the register is joined to the schema's
 * `data_class_annotations` by `ColumnCoverageTest`, so a personal column with
 * no register entry fails CI. A second list in this file would be a second
 * place for a column to be missing, and the one place the gate does not look.
 *
 * So there is no `SELECT name, email FROM users` anywhere below. The columns
 * come from the register, which means an export cannot be more complete than
 * the classification and cannot be less.
 *
 * ## Spanning tenants, by declaration
 *
 * A person's data is wherever it is. A subject-access request is not scoped to
 * one organisation, and §8.2.1's context throws rather than defaulting, so the
 * span is stated once here — the explicitness that context exists to force.
 */
final class DsarExport
{
    /** @param  OrganisationContext  $context  reads across organisations */
    public function __construct(private readonly OrganisationContext $context) {}

    /**
     * Every personal-data row held about one subject.
     *
     * @return array{
     *     subject: array{type: string, id: string},
     *     generated_at: string,
     *     boundary: list<string>,
     *     tables: array<string, array{note: string, rows: list<array<string, mixed>>}>,
     *     erased: array<int, array{erased_at: string, operator_actions: list<string>}>,
     * }
     */
    public function forSubject(DataSubject $subject, string $subjectId, ?string $email = null): array
    {
        /** @var array{subject: array{type: string, id: string}, generated_at: string, boundary: list<string>, tables: array<string, array{note: string, rows: list<array<string, mixed>>}>, erased: array<int, array{erased_at: string, operator_actions: list<string>}>} $bundle */
        $bundle = $this->context->acrossAllOrganisations(
            fn (): array => [
                'subject' => ['type' => $subject->value, 'id' => bin2hex($subjectId)],
                'generated_at' => now()->toIso8601String(),
                'boundary' => ErasureBoundary::STATEMENTS,
                'tables' => $this->tables($subject, $subjectId, $email),
                'erased' => $this->tombstones($subject, $subjectId),
            ],
        );

        return $bundle;
    }

    /**
     * One entry per table the register ties to this subject, rows included.
     *
     * A table with no rows is kept rather than dropped: "we hold nothing here"
     * is an answer a subject-access request is entitled to, and a bundle
     * listing only the tables with hits reads as a complete picture of a
     * person's data while being a picture of the parts that exist.
     *
     * @return array<string, array{note: string, rows: list<array<string, mixed>>}>
     */
    private function tables(DataSubject $subject, string $subjectId, ?string $email): array
    {
        $out = [];

        foreach (PersonalDataRegister::tablesFor($subject) as $table) {
            $entry = PersonalDataRegister::table($table, $subject);

            $out[$table] = [
                'note' => $entry['note'],
                'rows' => $this->rows($table, $entry, $subjectId, $email),
            ];
        }

        return $out;
    }

    /**
     * The rows of one table belonging to the subject.
     *
     * @param  array{subject: DataSubject, via: string|null, match: 'key'|'email'|'none', columns: array<string, array{action: ErasureAction, replacement?: string|null, why?: string}>, export: list<string>, note: string}  $entry
     * @return list<array<string, mixed>>
     */
    private function rows(string $table, array $entry, string $subjectId, ?string $email): array
    {
        $via = $entry['via'];

        if ($via === null || $entry['match'] === 'none') {
            /*
             * An installation-level value belongs to nobody a request can
             * name, so it is reported by the erasure boundary rather than
             * exported as this person's data. Returning it here would attribute
             * the installation's ACME contact to whoever asked first.
             */
            return [];
        }

        if ($entry['match'] === 'email' && $email === null) {
            return [];
        }

        $columns = array_values(array_unique(array_merge(
            array_keys($entry['columns']),
            $entry['export'],
        )));

        $query = DB::table($table)->select($this->selectList($table, $columns));

        if ($entry['match'] === 'email') {
            $query->where($via, $email);
        } else {
            $query->where($via, $subjectId);
        }

        /** @var list<array<string, mixed>> $rows */
        $rows = array_map(
            static fn (object $row): array => (array) $row,
            $query->orderBy($via)->get()->all(),
        );

        return $rows;
    }

    /**
     * The select list, with binary identifiers rendered readable.
     *
     * 🛑 `BIN_TO_UUID` rather than the raw bytes. A bundle a person is entitled
     * to read must be readable: sixteen bytes of binary in a JSON string is
     * either mangled by the encoder or escaped into something nobody can match
     * against anything.
     *
     * @param  list<string>  $columns
     * @return list<Expression|string>
     */
    private function selectList(string $table, array $columns): array
    {
        $binary = $this->binaryColumns($table);
        $select = [];

        foreach ($columns as $column) {
            /*
             * 🛑 The column name comes from the register and from `SHOW
             * COLUMNS`, which is the schema's own spelling — not from a
             * request. `ColumnCoverageTest` additionally asserts every
             * register entry names a column the schema has. The suppression
             * says that, rather than hiding it: a literal-string expression
             * cannot be built from a loop over a declaration.
             */
            $select[] = in_array($column, $binary, true)
                // @phpstan-ignore argument.type
                ? DB::raw('BIN_TO_UUID(`'.$column.'`) AS `'.$column.'`')
                : $column;
        }

        return $select;
    }

    /**
     * The `BINARY(16)` columns of a table, from the schema rather than a list.
     *
     * @return list<string>
     */
    private function binaryColumns(string $table): array
    {
        /** @var list<object{Field: string, Type: string}> $rows */
        $rows = DB::select('SHOW COLUMNS FROM `'.$table.'`');

        $binary = [];

        foreach ($rows as $row) {
            if (str_starts_with(mb_strtolower($row->Type), 'binary(16)')) {
                $binary[] = $row->Field;
            }
        }

        return $binary;
    }

    /**
     * Any §8.22.9 tombstone already recorded for this subject.
     *
     * Included because a subject who asks what is held after asking to be
     * erased is entitled to the answer "this, and the record that you asked".
     *
     * @return array<int, array{erased_at: string, operator_actions: list<string>}>
     */
    private function tombstones(DataSubject $subject, string $subjectId): array
    {
        if ($subject === DataSubject::Installation) {
            return [];
        }

        /** @var list<object{erased_at: string, operator_actions: string}> $rows */
        $rows = DB::select(
            'SELECT `erased_at`, `operator_actions` FROM `erasure_requests` '
                .'WHERE `subject_type` = ? AND `subject_id` = ? ORDER BY `erased_at`',
            [$subject->value, $subjectId],
        );

        $out = [];

        foreach ($rows as $row) {
            /** @var list<string> $actions */
            $actions = json_decode($row->operator_actions, true, 512, JSON_THROW_ON_ERROR);

            $out[] = ['erased_at' => $row->erased_at, 'operator_actions' => $actions];
        }

        return $out;
    }
}
