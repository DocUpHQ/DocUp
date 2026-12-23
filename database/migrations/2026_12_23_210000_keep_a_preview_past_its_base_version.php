<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A preview outlives the version it was cloned from (§8.20.4).
 *
 * Purging a preview's base version cascaded to the `version_previews` row,
 * which is the only record that expires the preview, while the preview's own
 * version stayed active and published. When the pull request closed, nothing
 * found it, and unmerged documentation stayed up for good (RM-684, B36-2). The
 * key now sets the column to null instead: the preview can still be closed,
 * and deleting a base version closes its open previews first.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->baseKey(survivesThePurge: true);
    }

    public function down(): void
    {
        // A preview whose base was purged cannot be kept under the old key.
        DB::table('version_previews')->whereNull('base_version_id')->delete();
        $this->baseKey(survivesThePurge: false);
    }

    /** Re-declare the base version's key: nullable and set null, or required and cascading. */
    private function baseKey(bool $survivesThePurge): void
    {
        Schema::table('version_previews', static fn (Blueprint $table) => $table->dropForeign(['base_version_id']));

        DB::statement('ALTER TABLE `version_previews` MODIFY `base_version_id` BINARY(16) '.($survivesThePurge ? 'NULL' : 'NOT NULL'));

        Schema::table('version_previews', static function (Blueprint $table) use ($survivesThePurge): void {
            $key = $table->foreign('base_version_id')->references('id')->on('project_versions');
            $survivesThePurge ? $key->nullOnDelete() : $key->cascadeOnDelete();
        });
    }
};
