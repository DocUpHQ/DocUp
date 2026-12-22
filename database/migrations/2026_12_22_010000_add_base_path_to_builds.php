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
 * The address a build was made for (§8.7.11, RM-388).
 *
 * Docusaurus, VitePress and Astro write the address they are served from into
 * every page, so a build of one works at that address and is a page without
 * styles at any other. NULL is a build that works wherever it is mounted, which
 * is every other generator's and every build before this column.
 *
 * On the row as well as inside `content_key`, because a digest can be compared
 * and not read. §8.5.2's short-circuit has to know that the address moved while
 * the sources did not, and §8.7.5's selectors have to choose, among a shared
 * component's builds, the one made for the version being composed.
 *
 * 🛑 `ALGORITHM=INSTANT` and at the end, as the other late columns of `builds`
 * are: the table grows with every build, and a nullable column needs no backfill.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            ALTER TABLE `builds`
              ADD COLUMN `base_path` VARCHAR(512) NULL,
              ALGORITHM=INSTANT
            SQL);

        DataClassification::annotate('builds', [
            ['base_path', 'operational', 'not_applicable', null, '§8.7.11: the path this build was made to be served from; NULL is any'],
        ]);
    }

    public function down(): void
    {
        Schema::table('builds', function (Blueprint $table): void {
            $table->dropColumn('base_path');
        });

        DataClassification::forget('builds', ['base_path']);
    }
};
