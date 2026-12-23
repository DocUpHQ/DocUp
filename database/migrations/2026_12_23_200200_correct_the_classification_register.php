<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

use App\Support\DataClassification;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Corrects rows of the §8.22.7 register that told an operator something the
 * product does not do (RM-782, B35-10 and B36-10).
 *
 * A `retention_class` is either a RetentionClass case, a period
 * config/retention.php defines and a job enforces, or the name of a table,
 * meaning the value lives as long as its row there. Six values were neither:
 * 'credentials', 'artifact', 'analytics_rollup', 'preview',
 * 'notification_digests' and the literal '400 days'. Each now names the table
 * the column is in, which is what each meant. ClassificationRegisterTest holds
 * every later migration to the rule.
 *
 * Three columns that hold the id of the person who acted were operational with
 * no erasure, unlike every other actor column. They are pseudonymous now.
 *
 * Down puts back what was there, so a rollback leaves the register as the
 * earlier migrations wrote it.
 */
return new class extends Migration
{
    /** Where up() records the value it replaced: at most 91 + 39 characters, inside the 255. */
    private const MARKER = 'retention class was: ';

    /** The values that were neither a class nor a table. */
    private const UNDEFINED = ['credentials', 'artifact', 'analytics_rollup', 'preview', 'notification_digests', '400 days'];

    /** @var list<array{0: string, 1: string, 2: string}> */
    private const ACTORS = [
        ['project_version_drift_events', 'decided_by', 'actor; §8.22.6 tombstoned on erasure'],
        ['role_inheritance_requests', 'requested_by', 'the first approver; the audit chain names them too'],
        ['role_inheritance_requests', 'decided_by', '🛑 §8.2.9: never the requester'],
    ];

    public function up(): void
    {
        /** @var list<object{table_name: string, column_name: string, retention_class: string, note: string|null}> $rows */
        $rows = DB::table('data_class_annotations')->whereIn('retention_class', self::UNDEFINED)
            ->get(['table_name', 'column_name', 'retention_class', 'note'])->all();

        foreach ($rows as $row) {
            // The old value goes into the note, so down() can put it back.
            $marker = self::MARKER.$row->retention_class;

            DB::table('data_class_annotations')
                ->where('table_name', $row->table_name)->where('column_name', $row->column_name)
                ->update([
                    'retention_class' => $row->table_name,
                    'note' => $row->note === null || $row->note === '' ? $marker : $row->note.'; '.$marker,
                ]);
        }

        foreach (self::ACTORS as [$table, $column]) {
            DB::table('data_class_annotations')->where('table_name', $table)->where('column_name', $column)
                ->update(['classification' => 'pseudonymous', 'erasure' => 'platform']);
        }

        DataClassification::annotate('break_glass_grants', [
            ['user_id', 'personal', 'platform', 'audit_events', 'kept as a security record: erasure empties the users row, never deletes it'],
            ['reason', 'personal', 'platform', 'audit_events', 'overwritten on erasure; the grant row is kept as a security record'],
        ]);
    }

    public function down(): void
    {
        /** @var list<object{table_name: string, column_name: string, note: string}> $rows */
        $rows = DB::table('data_class_annotations')->where('note', 'like', '%'.self::MARKER.'%')
            ->get(['table_name', 'column_name', 'note'])->all();

        foreach ($rows as $row) {
            $at = (int) strrpos($row->note, self::MARKER);
            $kept = rtrim(substr($row->note, 0, $at), '; ');

            DB::table('data_class_annotations')
                ->where('table_name', $row->table_name)->where('column_name', $row->column_name)
                ->update([
                    'retention_class' => substr($row->note, $at + strlen(self::MARKER)),
                    'note' => $kept === '' ? null : $kept,
                ]);
        }

        foreach (self::ACTORS as [$table, $column, $note]) {
            DataClassification::annotate($table, [[$column, 'operational', 'not_applicable', null, $note]]);
        }

        DataClassification::annotate('break_glass_grants', [
            ['user_id', 'personal', 'platform', 'audit_events', 'cascades with the account; the audit chain is the reviewable copy (§8.22.5)'],
            ['reason', 'personal', 'platform', 'audit_events', 'operator prose, may name a person; chain holds the reviewable copy'],
        ]);
    }
};
