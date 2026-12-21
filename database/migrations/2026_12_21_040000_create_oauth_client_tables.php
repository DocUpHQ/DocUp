<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

use App\Support\DataClassification;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * §8.24.11's clients (§10.10): who may be connected, and who decided.
 *
 * - `oauth_clients` holds two kinds. A `metadata` client is a Client ID
 *   Metadata Document DocUp fetched, kept at most 24 hours and shared by every
 *   organisation, because the document is the same for all of them. A
 *   `registered` client was created by one organisation's administrator and
 *   exists nowhere else.
 * - `oauth_client_approvals` is one organisation's decision about one client.
 * - `oauth_client_blocks` is the installation's: a client, or every client
 *   whose identifier is on a host.
 *
 * `client` is the `client_id`, text with a hash beside it for the index, as
 * in `oauth_grants`; §9.1 reserves `*_id` for BINARY(16) keys.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organisations', function (Blueprint $table): void {
            // 🛑 §8.24.11: `approved` is the default, so a new client waits for an administrator.
            $table->enum('agent_client_policy', ['approved', 'any'])->default('approved');
        });

        DataClassification::annotate('organisations', [
            ['agent_client_policy', 'operational', 'not_applicable', null, '§8.24.11: which clients readers may connect'],
        ]);

        Schema::create('oauth_clients', function (Blueprint $table): void {
            $table->uuidKey();
            $table->enum('kind', ['metadata', 'registered']);
            $table->binary('organisation_id', 16, true)->nullable();
            $table->string('client', 2048);
            $table->binary('client_hash', 32, true)->storedAs('UNHEX(SHA2(client, 256))');
            $table->string('name', 120);
            $table->json('redirect_uris');
            $table->char('secret_hash', 64)->nullable();
            $table->binary('created_by', 16, true)->nullable();
            $table->datetime('fetched_at', 3)->nullable();
            $table->datetime('expires_at', 3)->nullable();
            $table->datetime('created_at', 3)->nullable();
            $table->datetime('updated_at', 3)->nullable();

            $table->foreign('organisation_id')->references('id')->on('organisations')->cascadeOnDelete();
            $table->foreign('created_by')->references('id')->on('users')->nullOnDelete();
            $table->unique('client_hash', 'oauth_clients_client_unique');
            $table->index('expires_at', 'oauth_clients_expiry_index');
        });

        DataClassification::annotate('oauth_clients', [
            ['id', 'operational', 'not_applicable', null, null],
            ['id_text', 'derived', 'not_applicable', null, 'generated view of id'],
            ['kind', 'operational', 'not_applicable', null, 'a fetched metadata document, or registered by an administrator'],
            ['organisation_id', 'operational', 'not_applicable', null, 'tenancy key (§8.2.1); null for a metadata document'],
            ['client', 'operational', 'not_applicable', null, "the client's client_id, often an https URL"],
            ['client_hash', 'derived', 'not_applicable', null, 'index companion of client'],
            ['name', 'operational', 'not_applicable', null, 'as the client or the administrator gave it; shown, never trusted'],
            ['redirect_uris', 'operational', 'not_applicable', null, 'the registered redirects, matched exactly'],
            ['secret_hash', 'secret', 'not_applicable', null, '🛑 §9.1.4: a confidential client\'s secret, CSPRNG, stored hashed'],
            ['created_by', 'pseudonymous', 'platform', null, 'the administrator who registered it'],
            ['fetched_at', 'operational', 'not_applicable', null, 'when a metadata document was last fetched'],
            ['expires_at', 'operational', 'not_applicable', null, '🛑 §8.24.11: a metadata document, at most 24 hours after it was fetched'],
            ['created_at', 'operational', 'not_applicable', null, null],
            ['updated_at', 'operational', 'not_applicable', null, null],
        ]);

        Schema::create('oauth_client_approvals', function (Blueprint $table): void {
            $table->uuidKey();
            $table->binary('organisation_id', 16, true);
            $table->string('client', 2048);
            $table->binary('client_hash', 32, true)->storedAs('UNHEX(SHA2(client, 256))');
            $table->string('name', 120);
            $table->enum('state', ['pending', 'approved', 'refused'])->default('pending');
            $table->datetime('requested_at', 3);
            $table->binary('decided_by', 16, true)->nullable();
            $table->datetime('decided_at', 3)->nullable();

            $table->foreign('organisation_id')->references('id')->on('organisations')->cascadeOnDelete();
            $table->foreign('decided_by')->references('id')->on('users')->nullOnDelete();
            $table->unique(['organisation_id', 'client_hash'], 'oauth_client_approvals_unique');
        });

        DataClassification::annotate('oauth_client_approvals', [
            ['id', 'operational', 'not_applicable', null, null],
            ['id_text', 'derived', 'not_applicable', null, 'generated view of id'],
            ['organisation_id', 'operational', 'not_applicable', null, 'tenancy key (§8.2.1)'],
            ['client', 'operational', 'not_applicable', null, "the client's client_id, often an https URL"],
            ['client_hash', 'derived', 'not_applicable', null, 'index companion of client'],
            ['name', 'operational', 'not_applicable', null, 'the client\'s name when it was asked for'],
            ['state', 'operational', 'not_applicable', null, '§8.24.11: pending, approved or refused'],
            ['requested_at', 'operational', 'not_applicable', null, 'when a reader first tried to connect it; no reader is named'],
            ['decided_by', 'pseudonymous', 'platform', null, 'the administrator who decided'],
            ['decided_at', 'operational', 'not_applicable', null, null],
        ]);

        Schema::create('oauth_client_blocks', function (Blueprint $table): void {
            $table->uuidKey();
            $table->enum('kind', ['client', 'host']);
            $table->string('value', 2048);
            $table->binary('value_hash', 32, true)->storedAs('UNHEX(SHA2(value, 256))');
            $table->binary('created_by', 16, true)->nullable();
            $table->datetime('created_at', 3)->nullable();

            $table->foreign('created_by')->references('id')->on('users')->nullOnDelete();
            $table->unique(['kind', 'value_hash'], 'oauth_client_blocks_unique');
        });

        DataClassification::annotate('oauth_client_blocks', [
            ['id', 'operational', 'not_applicable', null, null],
            ['id_text', 'derived', 'not_applicable', null, 'generated view of id'],
            ['kind', 'operational', 'not_applicable', null, 'one client, or every client on a host'],
            ['value', 'operational', 'not_applicable', null, 'the client_id, or the host in lower case'],
            ['value_hash', 'derived', 'not_applicable', null, 'index companion of value'],
            ['created_by', 'pseudonymous', 'platform', null, 'the installation owner who blocked it'],
            ['created_at', 'operational', 'not_applicable', null, null],
        ]);
    }

    public function down(): void
    {
        foreach (['oauth_client_blocks', 'oauth_client_approvals', 'oauth_clients'] as $table) {
            Schema::dropIfExists($table);
            DataClassification::forget($table);
        }

        Schema::table('organisations', function (Blueprint $table): void {
            $table->dropColumn('agent_client_policy');
        });

        DataClassification::forget('organisations', ['agent_client_policy']);
    }
};
