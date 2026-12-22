<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

use App\Support\DataClassification;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * §8.24.12: an organisation's agents connecting on its identity provider's
 * word, with no consent screen.
 *
 * - The organisation names one of its bindings, or none, which is the default.
 *   No foreign key: the setting is read against the bindings agents may use
 *   on every exchange, so one that is gone or disabled admits nobody.
 * - A grant says who agreed to it, so that turning this off ends those and no
 *   other, and whether the provider vouched for the reader's groups.
 * - `id_jag_replays` is what makes an assertion single-use.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organisations', function (Blueprint $table): void {
            $table->binary('agent_idp_binding_id', 16, true)->nullable();
        });

        DataClassification::annotate('organisations', [
            ['agent_idp_binding_id', 'operational', 'not_applicable', null, '§8.24.12: the binding whose provider may connect agents; null for none'],
        ]);

        Schema::table('oauth_grants', function (Blueprint $table): void {
            $table->enum('agreed_by', ['reader', 'identity_provider'])->default('reader');
            $table->boolean('groups_vouched')->default(true);
        });

        DataClassification::annotate('oauth_grants', [
            ['agreed_by', 'operational', 'not_applicable', null, '§8.24.12: the reader at the consent screen, or their identity provider'],
            ['groups_vouched', 'operational', 'not_applicable', null, '🛑 §8.24.12: false when the provider did not say which groups the reader is in, so theirs do not count'],
        ]);

        Schema::create('id_jag_replays', function (Blueprint $table): void {
            $table->uuidKey();
            $table->binary('assertion_hash', 32, true);
            $table->datetime('expires_at', 3);

            // 🛑 The latch: of two presentations, one insert wins.
            $table->unique('assertion_hash', 'id_jag_replays_assertion_unique');
            $table->index('expires_at', 'id_jag_replays_expiry_index');
        });

        DataClassification::annotate('id_jag_replays', [
            ['id', 'operational', 'not_applicable', null, null],
            ['id_text', 'derived', 'not_applicable', null, 'generated view of id'],
            ['assertion_hash', 'operational', 'not_applicable', null, "§8.24.12: SHA-256 of the assertion's issuer and jti; names nobody"],
            ['expires_at', 'operational', 'not_applicable', null, 'when the assertion would be refused as expired anyway; swept by docup:readers:maintain'],
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('id_jag_replays');
        DataClassification::forget('id_jag_replays');

        Schema::table('oauth_grants', function (Blueprint $table): void {
            $table->dropColumn(['agreed_by', 'groups_vouched']);
        });
        DataClassification::forget('oauth_grants', ['agreed_by', 'groups_vouched']);

        Schema::table('organisations', function (Blueprint $table): void {
            $table->dropColumn('agent_idp_binding_id');
        });
        DataClassification::forget('organisations', ['agent_idp_binding_id']);
    }
};
