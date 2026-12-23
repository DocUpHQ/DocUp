<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Room for the sealed form of the largest value each column takes (§10).
 *
 * A component variable and a repository token are each accepted up to 4,096
 * bytes, and each is stored sealed: JSON, with its escaping (a line break is
 * two characters), plus a 24-byte nonce and a 16-byte tag, in a 4,096-byte
 * column. A value near the limit, or a key file with many line breaks, was
 * accepted and then refused by MySQL as a 500 (RM-781, B35-7). 16 KiB holds
 * the worst case, a value of nothing but escaped characters, with room left.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('component_variables', function (Blueprint $table): void {
            $table->binary('ciphertext', 16384, false)->nullable()->change();
        });

        Schema::table('repository_credentials', function (Blueprint $table): void {
            $table->binary('ciphertext', 16384, false)->change();
        });
    }

    public function down(): void
    {
        Schema::table('component_variables', function (Blueprint $table): void {
            $table->binary('ciphertext', 4096, false)->nullable()->change();
        });

        Schema::table('repository_credentials', function (Blueprint $table): void {
            $table->binary('ciphertext', 4096, false)->change();
        });
    }
};
