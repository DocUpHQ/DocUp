<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * An OIDC or SAML sign-in returns the reader to the whole address they asked
 * for (§8.12.10).
 *
 * ReaderHandoff::safeReturnPath() accepts a path of up to 2,048 characters,
 * and reader_handoff_codes holds that much, but these two exchanges held 512
 * and the code cut the path to fit. An encoded path grows fast: one Japanese
 * character is nine. A reader sent to sign in from a long address came back
 * to its first 512 characters, sometimes cut inside a %XX sequence, and got a
 * 404 (RM-782, B36-8).
 */
return new class extends Migration
{
    private const EXCHANGES = ['oidc_authorisation_requests', 'saml_auth_requests'];

    public function up(): void
    {
        foreach (self::EXCHANGES as $exchange) {
            Schema::table($exchange, function (Blueprint $table): void {
                $table->string('return_path', 2048)->nullable()->change();
            });
        }
    }

    public function down(): void
    {
        foreach (self::EXCHANGES as $exchange) {
            // Rows live for minutes; a longer path is cut as it was before.
            DB::table($exchange)->whereRaw('CHAR_LENGTH(`return_path`) > 512')
                ->update(['return_path' => DB::raw('LEFT(`return_path`, 512)')]);

            Schema::table($exchange, function (Blueprint $table): void {
                $table->string('return_path', 512)->nullable()->change();
            });
        }
    }
};
