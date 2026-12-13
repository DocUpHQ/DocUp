<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

use App\Support\DataClassification;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 🛑 §8.6.5's "explicit custom order" (Phase 43, RM-111 A-12).
 *
 * The comparator column gains `custom`, and the order it means is stored on
 * the project as a list of version slugs, newest first. On the project rather
 * than as a position on each version row for two reasons: a slug names the
 * same version in every language of a translation group, so one list orders
 * every language's flyout alike; and the list is written whole, so an order
 * can never be half-applied across rows.
 *
 * A version missing from the list ranks below every listed one and among its
 * kind by semver, so a new branch never lands in the middle of a curated list.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(
            "ALTER TABLE projects MODIFY version_comparator ENUM('semver','pep440','calver','alphabetical','custom') NOT NULL DEFAULT 'semver'",
        );

        Schema::table('projects', function (Blueprint $table): void {
            $table->json('version_order')->nullable()->after('version_comparator');
        });

        DataClassification::annotate('projects', [
            ['version_order', 'operational', 'not_applicable', null, '🛑 §8.6.5 explicit custom order, slugs newest first'],
        ]);
    }

    public function down(): void
    {
        Schema::table('projects', function (Blueprint $table): void {
            $table->dropColumn('version_order');
        });

        DB::table('projects')->where('version_comparator', 'custom')->update(['version_comparator' => 'semver']);

        DB::statement(
            "ALTER TABLE projects MODIFY version_comparator ENUM('semver','pep440','calver','alphabetical') NOT NULL DEFAULT 'semver'",
        );

        DataClassification::forget('projects', ['version_order']);
    }
};
