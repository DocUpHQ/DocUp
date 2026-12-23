<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Six indexes repeated another on the same table (RM-782, B35-13).
 *
 * Each was written on every insert and stored, and gave no query anything the
 * other did not. Two are on §10.9's hot tables: `audit_events`, which every
 * dashboard change adds to in its own transaction and keeps for 400 days, and
 * `search_documents`. 🛑 Those two are dropped `ALGORITHM=INPLACE, LOCK=NONE`,
 * so MySQL refuses rather than blocks writes if it cannot do it online (§10.9).
 * IndexOverlapTest refuses a new one.
 */
return new class extends Migration
{
    /** @var list<array{0: string, 1: string, 2: string}> table, index, its columns */
    private const REPEATED = [
        ['audit_events', 'audit_events_chain_seq_index', '`chain_key`, `sequence`'],
        ['search_documents', 'search_documents_generation_index', '`build_id`, `build_generation`'],
        ['reader_policy_rules', 'reader_policy_rules_evaluation_index', '`policy_id`, `position`'],
        ['provider_group_mappings', 'provider_group_mappings_binding_index', '`binding_id`'],
        ['auth_provider_bindings', 'auth_provider_bindings_scope_index', '`scope_type`, `scope_key`'],
        ['role_assignments', 'role_assignments_subject_type_subject_id_index', '`subject_type`, `subject_id`'],
    ];

    public function up(): void
    {
        foreach (self::REPEATED as [$table, $index]) {
            // Guarded, so a lock timeout part-way leaves a migration that can run again.
            if (! Schema::hasIndex($table, $index)) {
                continue;
            }

            DB::statement("ALTER TABLE `{$table}` DROP INDEX `{$index}`, ALGORITHM=INPLACE, LOCK=NONE");
        }
    }

    public function down(): void
    {
        foreach (self::REPEATED as [$table, $index, $columns]) {
            if (Schema::hasIndex($table, $index)) {
                continue;
            }

            DB::statement("ALTER TABLE `{$table}` ADD INDEX `{$index}` ({$columns}), ALGORITHM=INPLACE, LOCK=NONE");
        }
    }
};
