<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

use App\Support\DataClassification;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * §8.24.10's authorization server (§10.10): codes, grants and tokens.
 *
 * > "`oauth_authorization_codes` (hash, client, endpoint, PKCE challenge,
 * > reader identity; single use, live at most 60 seconds), `oauth_grants`
 * > (organisation, client, reader identity as `(binding_id, subject_hash)`,
 * > the DocUp user where there is one, lifetimes, revocation) and
 * > `oauth_tokens` (hash, grant, kind, expiry, rotation). 🛑 No token column
 * > holds anything but a hash."
 *
 * `oauth_clients` and `oauth_client_approvals` belong to the clients ticket
 * (RM-362). A client is held here as its `client_id`, which for a Client ID
 * Metadata Document is an https URL, so it is text with a hash beside it for
 * the index; the clients table will key on the same hash. The column is
 * `client`, not `client_id`, because §9.1 reserves `*_id` for BINARY(16) keys.
 *
 * 🛑 §9.1.4: every secret is `SecretToken::generate()`, 256 CSPRNG bits,
 * stored as a SHA-256 hash with an indexed prefix of the hash. Primary keys
 * are UUIDv7 and are never the secret.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organisations', function (Blueprint $table): void {
            // §8.24.10: "the organisation's grant lifetime (default 30 days, at most 90)".
            $table->unsignedTinyInteger('agent_grant_days')->default(30);
        });

        DataClassification::annotate('organisations', [
            ['agent_grant_days', 'operational', 'not_applicable', null, '§8.24.10: 1 to 90, default 30'],
        ]);

        Schema::create('oauth_authorization_codes', function (Blueprint $table): void {
            $table->uuidKey();
            $table->binary('organisation_id', 16, true);
            $table->char('secret_hash_prefix', 12);
            $table->char('secret_hash', 64);
            $table->string('client', 2048);
            $table->binary('client_hash', 32, true)->storedAs('UNHEX(SHA2(client, 256))');
            $table->string('redirect_uri', 2048);
            // RFC 7636: BASE64URL(SHA-256(verifier)) is always 43 characters.
            $table->char('code_challenge', 43);
            $table->string('resource', 512);
            $table->binary('binding_id', 16, true);
            $table->binary('subject_hash', 32, true);
            $table->binary('reader_identity_id', 16, true)->nullable();
            $table->binary('user_id', 16, true)->nullable();
            $table->unsignedInteger('session_seconds')->nullable();
            $table->datetime('expires_at', 3);
            $table->datetime('used_at', 3)->nullable();
            $table->binary('grant_id', 16, true)->nullable();
            $table->datetime('created_at', 3)->nullable();

            $table->index('secret_hash_prefix', 'oauth_codes_prefix_index');
            $table->index('expires_at', 'oauth_codes_expiry_index');
        });

        DataClassification::annotate('oauth_authorization_codes', [
            ['id', 'operational', 'not_applicable', null, null],
            ['id_text', 'derived', 'not_applicable', null, 'generated view of id'],
            ['organisation_id', 'operational', 'not_applicable', null, 'tenancy key (§8.2.1)'],
            ['secret_hash_prefix', 'secret', 'not_applicable', null, 'indexed lookup prefix of the hash'],
            ['secret_hash', 'secret', 'not_applicable', null, '🛑 §9.1.4: CSPRNG, stored hashed'],
            ['client', 'operational', 'not_applicable', null, "the client's client_id, often an https URL"],
            ['client_hash', 'derived', 'not_applicable', null, 'index companion of client'],
            ['redirect_uri', 'operational', 'not_applicable', null, 'matched exactly at exchange'],
            ['code_challenge', 'operational', 'not_applicable', null, 'RFC 7636 S256 challenge'],
            ['resource', 'operational', 'not_applicable', null, 'RFC 8707: the one endpoint the grant reaches'],
            ['binding_id', 'operational', 'not_applicable', null, "§8.12.1: the reader's binding"],
            ['subject_hash', 'pseudonymous', 'platform', null, '§8.12.1: the subject, hashed'],
            ['reader_identity_id', 'pseudonymous', 'platform', null, '§8.12.1: the reader identity'],
            ['user_id', 'pseudonymous', 'platform', null, 'the DocUp user, where there is one'],
            ['session_seconds', 'operational', 'not_applicable', null, "§8.24.10: an external binding's reader-session lifetime"],
            ['expires_at', 'operational', 'not_applicable', null, '🛑 at most 60 seconds after issue; §20.3 sweep is RM-364'],
            ['used_at', 'operational', 'not_applicable', null, '🛑 single use: set once, at exchange'],
            ['grant_id', 'operational', 'not_applicable', null, 'the grant it became; revoked if the code is replayed'],
            ['created_at', 'operational', 'not_applicable', null, null],
        ]);

        Schema::create('oauth_grants', function (Blueprint $table): void {
            $table->uuidKey();
            $table->binary('organisation_id', 16, true);
            $table->string('client', 2048);
            $table->binary('client_hash', 32, true)->storedAs('UNHEX(SHA2(client, 256))');
            $table->string('resource', 512);
            $table->string('scope', 64)->default('docs:read');
            $table->binary('binding_id', 16, true);
            $table->binary('subject_hash', 32, true);
            $table->binary('reader_identity_id', 16, true)->nullable();
            $table->binary('user_id', 16, true)->nullable();
            $table->datetime('expires_at', 3);
            $table->datetime('last_used_at', 3)->nullable();
            $table->datetime('revoked_at', 3)->nullable();
            $table->string('revoked_reason', 64)->nullable();
            $table->datetime('created_at', 3)->nullable();
            $table->datetime('updated_at', 3)->nullable();

            $table->index(['organisation_id', 'revoked_at'], 'oauth_grants_tenant_index');
            $table->index(['client_hash', 'revoked_at'], 'oauth_grants_client_index');
            $table->index(['user_id', 'revoked_at'], 'oauth_grants_user_index');
        });

        DataClassification::annotate('oauth_grants', [
            ['id', 'operational', 'not_applicable', null, null],
            ['id_text', 'derived', 'not_applicable', null, 'generated view of id'],
            ['organisation_id', 'operational', 'not_applicable', null, 'tenancy key (§8.2.1)'],
            ['client', 'operational', 'not_applicable', null, "the client's client_id, often an https URL"],
            ['client_hash', 'derived', 'not_applicable', null, 'index companion of client'],
            ['resource', 'operational', 'not_applicable', null, 'RFC 8707: the one endpoint the grant reaches'],
            ['scope', 'operational', 'not_applicable', null, '§8.24.10: docs:read, the only scope'],
            ['binding_id', 'operational', 'not_applicable', null, "§8.12.1: the reader's binding"],
            ['subject_hash', 'pseudonymous', 'platform', null, '§8.12.1: the subject, hashed'],
            ['reader_identity_id', 'pseudonymous', 'platform', null, '§8.12.1: the reader identity'],
            ['user_id', 'pseudonymous', 'platform', null, 'the DocUp user, where there is one'],
            ['expires_at', 'operational', 'not_applicable', null, '🛑 §8.24.10: the earlier of the two lifetimes; §20.3 sweep is RM-364'],
            ['last_used_at', 'personal', 'platform', null, "§8.24.13: shown on the reader's Account page"],
            ['revoked_at', 'operational', 'not_applicable', null, null],
            ['revoked_reason', 'operational', 'not_applicable', null, 'fixed vocabulary, never free text'],
            ['created_at', 'operational', 'not_applicable', null, null],
            ['updated_at', 'operational', 'not_applicable', null, null],
        ]);

        Schema::create('oauth_tokens', function (Blueprint $table): void {
            $table->uuidKey();
            $table->binary('grant_id', 16, true);
            $table->binary('organisation_id', 16, true);
            $table->enum('kind', ['access', 'refresh']);
            $table->char('secret_hash_prefix', 12);
            $table->char('secret_hash', 64);
            $table->datetime('expires_at', 3);
            $table->datetime('rotated_at', 3)->nullable();
            $table->datetime('created_at', 3)->nullable();

            $table->index('secret_hash_prefix', 'oauth_tokens_prefix_index');
            $table->index(['grant_id', 'kind'], 'oauth_tokens_grant_index');

            $table->foreign('grant_id', 'oauth_tokens_grant_foreign')->references('id')->on('oauth_grants')->cascadeOnDelete();
        });

        DataClassification::annotate('oauth_tokens', [
            ['id', 'operational', 'not_applicable', null, null],
            ['id_text', 'derived', 'not_applicable', null, 'generated view of id'],
            ['grant_id', 'operational', 'not_applicable', null, 'the grant: the unit of revocation'],
            ['organisation_id', 'operational', 'not_applicable', null, 'tenancy key (§8.2.1)'],
            ['kind', 'operational', 'not_applicable', null, 'access or refresh'],
            ['secret_hash_prefix', 'secret', 'not_applicable', null, 'indexed lookup prefix of the hash'],
            ['secret_hash', 'secret', 'not_applicable', null, '🛑 §9.1.4: CSPRNG, stored hashed'],
            ['expires_at', 'operational', 'not_applicable', null, '🛑 an access token: at most 60 minutes'],
            ['rotated_at', 'operational', 'not_applicable', null, '🛑 a refresh token presented again after this revokes the grant'],
            ['created_at', 'operational', 'not_applicable', null, null],
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('oauth_tokens');
        Schema::dropIfExists('oauth_grants');
        Schema::dropIfExists('oauth_authorization_codes');

        DataClassification::forget('oauth_tokens');
        DataClassification::forget('oauth_grants');
        DataClassification::forget('oauth_authorization_codes');

        Schema::table('organisations', function (Blueprint $table): void {
            $table->dropColumn('agent_grant_days');
        });

        DataClassification::forget('organisations', ['agent_grant_days']);
    }
};
