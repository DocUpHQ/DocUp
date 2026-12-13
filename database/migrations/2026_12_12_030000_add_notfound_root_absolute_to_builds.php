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
 * What the ingestor saw in a build's `404.html` (Phase 43, RM-49 B-60; §8.11.5).
 *
 * > "The ingestor MUST therefore record whether a `404.html` contains
 * > root-absolute references, and the chain MUST **skip** one so flagged
 * > whenever the project is served at a non-root `path_prefix` or under a
 * > component-mount prefix."
 *
 * `NotFoundChain::mayServeBuildPage()` has taken this answer as a parameter
 * since Phase 17, and nothing recorded it, so the chain's build-page link had
 * no caller. Three states, and the NULL is load-bearing: a build with no
 * `404.html`, and every build ingested before this column, have no answer —
 * and the chain reads "no answer" as root-absolute, because "unknown" must not
 * read as "safe at any depth".
 *
 * 🛑 `ALGORITHM=INSTANT` and at the end: `builds` grows with every build, and
 * a nullable column needs no backfill to be correct.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            ALTER TABLE `builds`
              ADD COLUMN `notfound_root_absolute` TINYINT(1) NULL,
              ALGORITHM=INSTANT
            SQL);

        DataClassification::annotate('builds', [
            ['notfound_root_absolute', 'operational', 'not_applicable', null, '§8.11.5: the build 404.html has root-absolute references; NULL is unknown and reads as true'],
        ]);
    }

    public function down(): void
    {
        Schema::table('builds', function (Blueprint $table): void {
            $table->dropColumn('notfound_root_absolute');
        });

        DataClassification::forget('builds', ['notfound_root_absolute']);
    }
};
