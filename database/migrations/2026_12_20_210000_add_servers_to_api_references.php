<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

use App\Support\DataClassification;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * §8.23.7: "the dashboard may offer them [the document's `servers`] as
 * suggestions". The https origins a document names, read at ingest so the
 * dashboard never parses a bundle. 🛑 Suggestions only: nothing reads this
 * column to allow anything, because the author controls it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('api_references', function (Blueprint $table): void {
            $table->json('servers')->nullable();
        });

        DataClassification::annotate('api_references', [
            ['servers', 'content', 'content', null, '§8.23.7: suggestions only; never an allowlist'],
        ]);
    }

    public function down(): void
    {
        DataClassification::forget('api_references', ['servers']);

        Schema::table('api_references', function (Blueprint $table): void {
            $table->dropColumn('servers');
        });
    }
};
