<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

use App\Support\DataClassification;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 🛑 §8.12.19's human test login, for OIDC (Phase 42, RM-2 C-01).
 *
 * `verifying → active` has always required a passed probe **and** a human test
 * login, and nothing could record the second: the state machine refused the
 * transition and no flow existed to satisfy it. This is that flow's pending
 * request — the OIDC `state`, `nonce` and PKCE verifier of a sign-in an
 * operator started to prove a binding works, and who started it.
 *
 * 🛑 **A table of its own, not a kind of reader request.**
 * `oidc_authorisation_requests` holds a reader's way back — a verified domain,
 * a project and §8.12.10's handoff challenge, all NOT NULL because a reader
 * request without them is a request that cannot end safely. A test login has
 * none of them and ends somewhere else: in a recorded verification, never in a
 * reader session. Sharing the table would mean making those columns nullable
 * for every reader request to accommodate a request that is not a reader's.
 *
 * Both flows share one callback URL, because ADR 0008 registers exactly one
 * redirect URI at the provider. The callback tells them apart by which table
 * holds the state.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('binding_test_logins', function (Blueprint $table): void {
            $table->uuidKey();
            $table->uuidForeign('organisation_id');
            $table->uuidForeign('binding_id');

            // The operator who started it, and who will be recorded as having verified.
            $table->uuidForeign('operator_id');

            $table->tokenHash('state_hash');
            $table->tokenHash('nonce_hash');

            $table->string('code_verifier', 128)->collation('ascii_bin');
            // Where the operator started, so the callback can bring them back. Set by
            // the server from its own route, never from a request parameter.
            $table->string('return_path', 512)->nullable();

            $table->datetime('expires_at', 3);
            $table->datetime('consumed_at', 3)->nullable();

            $table->datetime('created_at', 3)->nullable();
            $table->datetime('updated_at', 3)->nullable();

            $table->unique('state_hash', 'binding_test_logins_state_unique');
            $table->index('expires_at', 'binding_test_logins_expiry_index');

            $table->foreign('organisation_id')->references('id')->on('organisations')->cascadeOnDelete();
            $table->foreign('binding_id')->references('id')->on('auth_provider_bindings')->cascadeOnDelete();
            $table->foreign('operator_id')->references('id')->on('users')->cascadeOnDelete();
        });

        DataClassification::annotate('binding_test_logins', [
            ['id', 'operational', 'not_applicable', null, null],
            ['id_text', 'derived', 'not_applicable', null, 'generated view of id'],
            ['organisation_id', 'operational', 'not_applicable', null, 'tenancy key (§8.2.1)'],
            ['binding_id', 'operational', 'not_applicable', null, '§8.12.19: the binding being verified'],
            ['operator_id', 'operational', 'not_applicable', null, 'cascades with the user; the request is minutes long'],
            ['state_hash', 'secret', 'not_applicable', null, '🛑 §9.1.4: CSPRNG, stored hashed'],
            ['state_hash_prefix', 'secret', 'not_applicable', null, 'indexed lookup prefix of the hash'],
            ['nonce_hash', 'secret', 'not_applicable', null, '🛑 §8.12.18: single-use, by the consumed_at latch'],
            ['nonce_hash_prefix', 'secret', 'not_applicable', null, "tokenHash()'s prefix; the nonce is found by state"],
            ['code_verifier', 'secret', 'not_applicable', null, '🛑 §8.12.18: S256, the back-channel leg'],
            ['return_path', 'operational', 'not_applicable', null, 'a dashboard path the server chose; never request input'],
            ['expires_at', 'operational', 'not_applicable', null, 'short; a test login is not durable'],
            ['consumed_at', 'operational', 'not_applicable', null, '🛑 §8.12.18: the single-use latch'],
            ['created_at', 'operational', 'not_applicable', null, null],
            ['updated_at', 'operational', 'not_applicable', null, null],
        ]);
    }

    public function down(): void
    {
        DataClassification::forget('binding_test_logins');

        Schema::dropIfExists('binding_test_logins');
    }
};
