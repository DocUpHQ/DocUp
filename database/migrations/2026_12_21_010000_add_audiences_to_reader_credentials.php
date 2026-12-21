<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

use App\Support\DataClassification;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * §8.24.8 and §10.10: `reader_credentials.audiences` — `docs` and `mcp`.
 *
 * > "A reader token … whose audience includes `mcp` … Existing tokens carry
 * > the `docs` audience only, and none gains `mcp` without an explicit,
 * > audited write."
 *
 * 🛑 So the default is `docs` and nothing else: every existing token keeps
 * reading documentation origins and reaches no agent endpoint until somebody
 * chooses that. A `SET` rather than JSON, because the values are a closed
 * list and MySQL then refuses any other.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reader_credentials', function (Blueprint $table): void {
            $table->set('audiences', ['docs', 'mcp'])->default('docs');
        });

        DataClassification::annotate('reader_credentials', [
            ['audiences', 'operational', 'not_applicable', null, '§8.24.8: docs and/or mcp; docs only by default'],
        ]);
    }

    public function down(): void
    {
        Schema::table('reader_credentials', function (Blueprint $table): void {
            $table->dropColumn('audiences');
        });

        DataClassification::forget('reader_credentials', ['audiences']);
    }
};
