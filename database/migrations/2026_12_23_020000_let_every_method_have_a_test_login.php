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
 * §8.12.19's human test login, for every sign-in method (RM-437).
 *
 * The table held an OpenID Connect test login and nothing else, and a binding
 * leaves `verifying` only through one. So a SAML, LDAP, client-certificate,
 * trusted-header, network or portal binding could never be made active.
 *
 * - `organisation_id` may be null: a binding for the whole installation belongs
 *   to no organisation (§8.12.3), OpenID Connect ones included.
 * - The nonce and the PKCE verifier are OpenID Connect's alone.
 * - `in_response_to` is SAML's: the request the assertion must answer.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('binding_test_logins', function (Blueprint $table): void {
            $table->binary('organisation_id', 16, true)->nullable()->change();
            $table->char('nonce_hash', 64)->nullable()->change();
            $table->string('nonce_hash_prefix', 12)->nullable()->change();
            $table->string('code_verifier', 128)->collation('ascii_bin')->nullable()->change();
            $table->string('in_response_to', 64)->collation('ascii_bin')->nullable();
        });

        DataClassification::annotate('binding_test_logins', [
            ['in_response_to', 'operational', 'not_applicable', null, '🛑 §8.12.18: what InResponseTo must match; not an identifier (§9.1.1)'],
        ]);
    }

    public function down(): void
    {
        // The rows live ten minutes, and the narrower table cannot hold the new kinds.
        DB::table('binding_test_logins')->whereNull('nonce_hash')->orWhereNull('organisation_id')->delete();

        DataClassification::forget('binding_test_logins', ['in_response_to']);

        Schema::table('binding_test_logins', function (Blueprint $table): void {
            $table->dropColumn('in_response_to');
            $table->binary('organisation_id', 16, true)->nullable(false)->change();
            $table->char('nonce_hash', 64)->nullable(false)->change();
            $table->string('nonce_hash_prefix', 12)->nullable(false)->change();
            $table->string('code_verifier', 128)->collation('ascii_bin')->nullable(false)->change();
        });
    }
};
