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
 * §8.24.8's sign-in step for an agent (RM-361).
 *
 * 1. `oauth_pending_authorizations`: a validated `/oauth/authorize` request
 *    waiting for its reader to sign in and consent. The dashboard session of
 *    the browser that began it names the row, so no new cookie exists (§12.4
 *    is one table). A sign-in through an identity provider returns with a
 *    one-use claim, which that same session must present.
 * 2. The OIDC and SAML exchange rows gain a second destination. A row now
 *    ends either in §8.12.10's handoff to a documentation origin (the domain,
 *    project, challenge and return path) or in a pending authorization, and a
 *    CHECK makes it exactly one. One exchange, so the provider checks that
 *    guard a reader's sign-in are the same checks that guard an agent's.
 * 3. A grant made through DocUp's own sign-in names its user and no binding.
 *    The dashboard session is not a binding row (the `portal_session` driver
 *    reads it wherever it is), so `binding_id` and `subject_hash` are null
 *    exactly then, and a CHECK keeps every grant naming a reader.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('oauth_pending_authorizations', function (Blueprint $table): void {
            $table->uuidKey();
            $table->binary('organisation_id', 16, true);
            $table->string('client', 2048);
            $table->string('redirect_uri', 2048);
            // RFC 6749 VSCHAR, rebuilt from an allowlist before it is stored.
            $table->string('state', 512)->nullable();
            $table->char('code_challenge', 43);
            $table->string('resource', 512);
            $table->string('issuer', 512);
            $table->binary('binding_id', 16, true)->nullable();
            $table->binary('subject_hash', 32, true)->nullable();
            $table->binary('reader_identity_id', 16, true)->nullable();
            $table->binary('user_id', 16, true)->nullable();
            $table->unsignedInteger('session_seconds')->nullable();
            $table->char('claim_hash', 64)->nullable();
            $table->datetime('signed_in_at', 3)->nullable();
            $table->datetime('claimed_at', 3)->nullable();
            $table->datetime('consumed_at', 3)->nullable();
            $table->datetime('expires_at', 3);
            $table->datetime('created_at', 3)->nullable();

            $table->foreign('organisation_id')->references('id')->on('organisations')->cascadeOnDelete();
            $table->index('expires_at', 'oauth_pending_expiry_index');
        });

        DataClassification::annotate('oauth_pending_authorizations', [
            ['id', 'operational', 'not_applicable', null, null],
            ['id_text', 'derived', 'not_applicable', null, 'generated view of id'],
            ['organisation_id', 'operational', 'not_applicable', null, 'tenancy key (§8.2.1)'],
            ['client', 'operational', 'not_applicable', null, "the client's client_id, often an https URL"],
            ['redirect_uri', 'operational', 'not_applicable', null, 'the registered redirect, exactly'],
            ['state', 'operational', 'not_applicable', null, "the client's state, VSCHAR only, echoed unchanged"],
            ['code_challenge', 'operational', 'not_applicable', null, 'RFC 7636 S256 challenge'],
            ['resource', 'operational', 'not_applicable', null, 'RFC 8707: the endpoint'],
            ['issuer', 'operational', 'not_applicable', null, 'RFC 9207 iss, as at the request'],
            ['binding_id', 'operational', 'not_applicable', null, "§8.12.1: the reader's binding; null for a DocUp user"],
            ['subject_hash', 'pseudonymous', 'platform', null, '§8.12.1: the subject, hashed'],
            ['reader_identity_id', 'pseudonymous', 'platform', null, '§8.12.1: the reader identity'],
            ['user_id', 'pseudonymous', 'platform', null, 'the DocUp user, where there is one'],
            ['session_seconds', 'operational', 'not_applicable', null, "§8.24.10: an external binding's reader-session lifetime"],
            ['claim_hash', 'secret', 'not_applicable', null, '🛑 §9.1.4: one-use, CSPRNG, stored hashed; proves the browser that signed in is the one that began'],
            ['signed_in_at', 'operational', 'not_applicable', null, 'when a binding vouched for the reader'],
            ['claimed_at', 'operational', 'not_applicable', null, 'when the browser holding the cookie claimed the sign-in'],
            ['consumed_at', 'operational', 'not_applicable', null, '🛑 single use: set once, when a code is issued or refused'],
            ['expires_at', 'operational', 'not_applicable', null, '🛑 ten minutes after the request'],
            ['created_at', 'operational', 'not_applicable', null, null],
        ]);

        foreach (['oidc_authorisation_requests', 'saml_auth_requests'] as $exchange) {
            Schema::table($exchange, function (Blueprint $table): void {
                $table->binary('domain_id', 16, true)->nullable()->change();
                $table->binary('project_id', 16, true)->nullable()->change();
                $table->char('handoff_challenge', 43)->charset('ascii')->collation('ascii_bin')->nullable()->change();
                $table->string('return_path', 512)->nullable()->change();
                $table->binary('oauth_pending_id', 16, true)->nullable();
                $table->foreign('oauth_pending_id')->references('id')->on('oauth_pending_authorizations')->cascadeOnDelete();
            });

            /*
             * 🛑 Exactly one destination. A row naming both could be finished
             * either way, and one naming neither has nowhere to send a reader.
             */
            DB::statement('ALTER TABLE `'.$exchange.'` ADD CONSTRAINT `'.$exchange.'_one_destination` CHECK ((`domain_id` IS NULL) <> (`oauth_pending_id` IS NULL))');

            DataClassification::annotate($exchange, [
                ['oauth_pending_id', 'operational', 'not_applicable', null, '§8.24.8: the agent authorization this sign-in completes, instead of a handoff'],
            ]);
        }

        foreach (['oauth_authorization_codes', 'oauth_grants'] as $grantTable) {
            Schema::table($grantTable, function (Blueprint $table): void {
                $table->binary('binding_id', 16, true)->nullable()->change();
                $table->binary('subject_hash', 32, true)->nullable()->change();
            });

            /*
             * 🛑 A reader, always: a binding's subject, or a DocUp user. The two
             * binding columns are present or absent together.
             */
            DB::statement('ALTER TABLE `'.$grantTable.'` ADD CONSTRAINT `'.$grantTable.'_names_a_reader` CHECK ((`binding_id` IS NULL) = (`subject_hash` IS NULL) AND (`binding_id` IS NOT NULL OR `user_id` IS NOT NULL))');
        }
    }

    public function down(): void
    {
        foreach (['oauth_authorization_codes', 'oauth_grants'] as $grantTable) {
            DB::statement('ALTER TABLE `'.$grantTable.'` DROP CHECK `'.$grantTable.'_names_a_reader`');
            DB::table($grantTable)->whereNull('binding_id')->delete();

            Schema::table($grantTable, function (Blueprint $table): void {
                $table->binary('binding_id', 16, true)->nullable(false)->change();
                $table->binary('subject_hash', 32, true)->nullable(false)->change();
            });
        }

        foreach (['oidc_authorisation_requests', 'saml_auth_requests'] as $exchange) {
            DB::statement('ALTER TABLE `'.$exchange.'` DROP CHECK `'.$exchange.'_one_destination`');
            DB::table($exchange)->whereNull('domain_id')->delete();

            Schema::table($exchange, function (Blueprint $table) use ($exchange): void {
                $table->dropForeign($exchange.'_oauth_pending_id_foreign');
                $table->dropColumn('oauth_pending_id');
                $table->binary('domain_id', 16, true)->nullable(false)->change();
                $table->binary('project_id', 16, true)->nullable(false)->change();
                $table->char('handoff_challenge', 43)->charset('ascii')->collation('ascii_bin')->nullable(false)->change();
                $table->string('return_path', 512)->nullable(false)->change();
            });

            DataClassification::forget($exchange, ['oauth_pending_id']);
        }

        Schema::dropIfExists('oauth_pending_authorizations');
        DataClassification::forget('oauth_pending_authorizations');
    }
};
