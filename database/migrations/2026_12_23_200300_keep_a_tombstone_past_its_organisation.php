<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A hostname's 90-day quarantine outlives the organisation that released it
 * (§8.10.9, §20.3).
 *
 * Deleting an organisation releases each of its hostnames into a tombstone,
 * and the purge removes the organisation 30 days later. The tombstone's key
 * cascaded, so the purge took the tombstones too, 60 days early, and another
 * organisation could claim a hostname whose DNS still pointed here (RM-782,
 * B35-6). The key now sets the column to null instead: the tombstone still
 * blocks the host, and nobody may reclaim it, which is right once its owner is
 * gone. The retention sweep still removes it at 90 days.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('domain_tombstones', function (Blueprint $table): void {
            $table->dropForeign(['organisation_id']);
        });

        DB::statement('ALTER TABLE `domain_tombstones` MODIFY `organisation_id` BINARY(16) NULL');

        Schema::table('domain_tombstones', function (Blueprint $table): void {
            $table->foreign('organisation_id')->references('id')->on('organisations')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('domain_tombstones', function (Blueprint $table): void {
            $table->dropForeign(['organisation_id']);
        });

        // A tombstone whose organisation was purged cannot be kept under the old key.
        DB::table('domain_tombstones')->whereNull('organisation_id')->delete();
        DB::statement('ALTER TABLE `domain_tombstones` MODIFY `organisation_id` BINARY(16) NOT NULL');

        Schema::table('domain_tombstones', function (Blueprint $table): void {
            $table->foreign('organisation_id')->references('id')->on('organisations')->cascadeOnDelete();
        });
    }
};
