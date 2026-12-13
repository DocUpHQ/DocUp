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
 * Which break-glass window admitted a read (Phase 40, RM-213; §8.12.20, §20.3).
 *
 * `ReaderContext::$breakGlassId` is an id rather than a boolean so that the
 * decision log can say which window admitted a read — with three activations
 * an hour permitted, "an override was used" and "this one" are different
 * answers. The column it was for did not exist, so an override's read was
 * recorded as `allow:break_glass` with nothing joining it to the grant, its
 * holder or its reason.
 *
 * 🛑 `ALGORITHM=INSTANT`, at the end, no index — for the reasons
 * `2026_12_11_100100_add_decision_evidence_to_access_decisions_table` gives:
 * this table is hot (§10.9), a rebuild would hold every partition, and the
 * question is asked by hand about a known window.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            ALTER TABLE `access_decisions`
              ADD COLUMN `break_glass_grant_id` BINARY(16) NULL,
              ALGORITHM=INSTANT
            SQL);

        DataClassification::annotate('access_decisions', [
            ['break_glass_grant_id', 'operational', 'not_applicable', 'access_decisions', '§8.12.20, §20.3: the break-glass grant that admitted the read; no FK'],
        ]);
    }

    public function down(): void
    {
        Schema::table('access_decisions', function (Blueprint $table): void {
            $table->dropColumn('break_glass_grant_id');
        });

        DataClassification::forget('access_decisions', ['break_glass_grant_id']);
    }
};
