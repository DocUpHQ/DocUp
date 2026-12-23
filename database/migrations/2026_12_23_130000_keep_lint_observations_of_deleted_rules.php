<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

use App\Access\PolicyLinter;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * §8.12.22: keep a deleted rule's last observation until the linter has
 * compared it (RM-488).
 *
 * The observation was deleted with its rule, so the nightly linter never saw a
 * rule go. Deleting a deny rule widens access, and through the product a
 * widening is always a delete and an add, so the linter reported none of them.
 * Without the cascade the row stays until {@see PolicyLinter}
 * reports the deletion and removes it. The project's cascade still removes
 * every observation with the project.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('policy_lint_observations', function (Blueprint $table): void {
            $table->dropForeign(['rule_id']);
        });
    }

    public function down(): void
    {
        // Observations of rules already deleted would break the constraint.
        DB::table('policy_lint_observations')
            ->whereNotIn('rule_id', DB::table('reader_policy_rules')->select('id'))
            ->delete();

        Schema::table('policy_lint_observations', function (Blueprint $table): void {
            $table->foreign('rule_id')->references('id')->on('reader_policy_rules')->cascadeOnDelete();
        });
    }
};
