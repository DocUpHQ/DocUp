<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * §8.14.7, §8.14.11: one asset row per kind, not per image (RM-799, B29-5).
 *
 * The unique index was over the scope and the content hash, so one image
 * uploaded as a logo and then as a favicon was one row, kind `logo`, and the
 * favicon token refused it. The bytes on disk are still shared: their path
 * is the hash. Existing rows already satisfy the wider index.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('theme_assets', function ($table): void {
            $table->unique(['scope_type', 'scope_key', 'kind', 'content_hash'], 'theme_assets_scope_kind_hash_unique');
            $table->dropUnique('theme_assets_scope_hash_unique');
        });
    }

    /** 🛑 Fails while one image is stored under two kinds, which is the state this allows. */
    public function down(): void
    {
        Schema::table('theme_assets', function ($table): void {
            $table->unique(['scope_type', 'scope_key', 'content_hash'], 'theme_assets_scope_hash_unique');
            $table->dropUnique('theme_assets_scope_kind_hash_unique');
        });
    }
};
