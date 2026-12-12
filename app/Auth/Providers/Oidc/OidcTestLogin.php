<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Auth\Providers\Oidc;

use App\Audit\ActorType;
use App\Audit\Audit;
use App\Auth\Providers\BindingRefused;
use App\Auth\Providers\BindingRejection;
use App\Auth\Providers\Bindings;
use App\Auth\Providers\BindingState;
use App\Models\User;
use App\Support\SecretToken;
use App\Support\Uuid;
use Illuminate\Support\Facades\DB;

/**
 * 🛑 §8.12.19's human test login, for an OIDC binding (RM-2 C-01).
 *
 * > "`verifying → active` requires a passed probe **and** a human test login."
 *
 * A probe proves the provider answers; only a person signing in through it
 * proves the binding as configured lets a person in — the client secret is
 * right, the redirect URI is registered, the claims arrive. The state machine
 * has always demanded the second, and until this class nothing could supply
 * it: {@see Bindings::recordTestLogin()} had no caller outside the tests.
 *
 * The flow is the reader's own OIDC code flow with PKCE, nonce and single-use
 * state, through the same discovery, token endpoint and ID-token verifier —
 * so a binding passes its test login only by passing exactly the checks a
 * reader's sign-in will face. It differs in where it ends: a verified ID token
 * here records who verified the binding and when, and provisions **no** reader
 * identity and mints **no** reader session. Signing in to test a binding must
 * not give the operator a reader identity they did not ask for.
 *
 * 🛑 **It answers on the reader callback URL**, because ADR 0008 registers
 * exactly one redirect URI at the provider. The callback asks {@see self::owns()}
 * first, and a state this table does not hold continues down the reader path
 * unchanged.
 */
final readonly class OidcTestLogin
{
    /** Ten minutes: long enough to sign in at a provider, short enough not to matter. */
    public const int TTL_SECONDS = 600;

    /**
     * The same collaborators a reader's sign-in uses, so a test login proves the
     * path readers take: the binding, the issuer's metadata, the token exchange,
     * the ID token's verification and the nonce.
     */
    public function __construct(
        private Bindings $bindings,
        private Discovery $discovery,
        private TokenEndpoint $tokens,
        private IdTokenVerifier $verifier,
        private OidcExchange $exchange,
    ) {}

    /**
     * Start a test login, and answer the provider URL the operator opens.
     *
     * @param  string  $bindingId  raw 16 bytes
     * @param  string|null  $returnPath  a dashboard path to come back to; 🛑 the caller's
     *                                   own route, never request input — anything that is
     *                                   not a plain local path is dropped
     * @return array{url: string, expires_at: int}
     *
     * @throws BindingRefused `binding.config_invalid` for a binding that is not
     *                        OIDC or has no issuer or client; `binding.transition_not_permitted`
     *                        for one that is not in `verifying`
     * @throws OidcRefused when the provider cannot be discovered
     */
    public function begin(string $bindingId, User $operator, ?string $returnPath = null, ?int $now = null): array
    {
        $now ??= time();
        $binding = $this->bindings->byId($bindingId);

        if ($binding === null || $binding->type !== 'oidc') {
            throw BindingRefused::of(BindingRejection::ConfigInvalid, 'a test login signs in through an OIDC binding');
        }

        /*
         * 🛑 `verifying` only. A draft has not been probed, and an active
         * binding has already been verified: testing it again would move
         * `verified_at` on a binding readers are using, recording a
         * verification nobody needed and that proves nothing new.
         */
        if ($binding->state !== BindingState::Verifying) {
            throw BindingRefused::of(
                BindingRejection::TransitionNotPermitted,
                'a test login proves a binding in verifying; probe it and move it there first',
            );
        }

        $issuer = $binding->string('issuer');
        $clientId = $binding->string('client_id');

        if ($issuer === null || $clientId === null || $binding->organisationId === null) {
            throw BindingRefused::of(BindingRejection::ConfigInvalid, 'the binding has no issuer or client id');
        }

        $metadata = $this->discovery->metadataFor($binding->id, $issuer);

        $state = SecretToken::generate('docup_oidc_state');
        $nonce = SecretToken::generate('docup_oidc_nonce');
        $verifier = rtrim(strtr(base64_encode(random_bytes(96)), '+/', '-_'), '=');
        $expiresAt = $now + self::TTL_SECONDS;

        DB::table('binding_test_logins')->insert([
            'id' => Uuid::toBytes(Uuid::v7()),
            'organisation_id' => $binding->organisationId,
            'binding_id' => $binding->id,
            'operator_id' => $operator->id,
            'state_hash' => SecretToken::hash($state),
            'state_hash_prefix' => SecretToken::prefix($state),
            'nonce_hash' => SecretToken::hash($nonce),
            'nonce_hash_prefix' => SecretToken::prefix($nonce),
            'code_verifier' => $verifier,
            'return_path' => self::localPath($returnPath),
            'expires_at' => date('Y-m-d H:i:s.v', $expiresAt),
            'created_at' => date('Y-m-d H:i:s.v', $now),
            'updated_at' => date('Y-m-d H:i:s.v', $now),
        ]);

        Audit::record(
            action: 'authz.binding.test_login_started',
            actorType: ActorType::User,
            organisationId: $binding->organisationId,
            actorId: $operator->id,
            subjectType: 'auth_provider_binding',
            subjectId: $binding->id,
        );

        return [
            'url' => AuthorisationRequest::url(
                metadata: $metadata,
                clientId: $clientId,
                redirectUri: AuthorisationRequest::callbackUrl(),
                state: $state,
                nonce: $nonce,
                verifier: $verifier,
                extraScopes: ($scope = $binding->string('groups_scope')) === null ? [] : [$scope],
            ),
            'expires_at' => $expiresAt,
        ];
    }

    /**
     * Whether a callback's `state` is a test login's rather than a reader's.
     *
     * A lookup, not a claim: nothing is consumed, so a reader's state answers
     * false and continues down the reader path exactly as before.
     */
    public function owns(string $state): bool
    {
        return $this->find($state) !== null;
    }

    /**
     * Finish a test login from the shared callback: exchange the code, verify
     * the ID token as a reader's would be verified, and record the
     * verification.
     *
     * @return array{binding: string, return_path: string|null} the binding
     *                                                          verified (raw 16 bytes) and where its operator started
     *
     * @throws OidcRefused for an unknown, spent or expired state, a binding no
     *                     longer in `verifying`, or a token that fails verification
     */
    public function complete(string $state, string $code, ?int $now = null): array
    {
        $now ??= time();
        $row = $this->find($state);

        if ($row === null) {
            throw OidcRefused::of(OidcRejection::StateUnknown, 'no test login matches this state');
        }

        // 🛑 Single use, claimed before anything is sent to the provider.
        $claimed = DB::table('binding_test_logins')
            ->where('id', $row->id)
            ->whereNull('consumed_at')
            ->where('expires_at', '>', date('Y-m-d H:i:s.v', $now))
            ->update([
                'consumed_at' => date('Y-m-d H:i:s.v', $now),
                'updated_at' => date('Y-m-d H:i:s.v', $now),
            ]);

        if ($claimed !== 1) {
            throw OidcRefused::of(OidcRejection::StateExpired, 'the test login expired or was already completed');
        }

        $binding = $this->bindings->byId((string) $row->binding_id);
        $issuer = $binding?->string('issuer');
        $clientId = $binding?->string('client_id');

        if ($binding === null || $binding->state !== BindingState::Verifying || $issuer === null || $clientId === null) {
            throw OidcRefused::of(OidcRejection::ConfigInvalid, 'the binding is no longer waiting for a test login');
        }

        $metadata = $this->discovery->metadataFor($binding->id, $issuer);

        $tokens = $this->tokens->exchange(
            metadata: $metadata,
            clientId: $clientId,
            clientSecret: $binding->secret('client_secret'),
            redirectUri: AuthorisationRequest::callbackUrl(),
            code: $code,
            verifier: (string) $row->code_verifier,
        );

        $presented = OidcExchange::presentedNonce($tokens['id_token']);

        if ($presented === null || ! $this->exchange->nonceMatches((string) $row->nonce_hash, $presented)) {
            throw OidcRefused::of(OidcRejection::NonceMismatch, 'the token does not answer this test login');
        }

        // Every check a reader's sign-in faces; the claims themselves are not kept.
        $this->verifier->claimsFor(
            token: $tokens['id_token'],
            bindingId: $binding->id,
            metadata: $metadata,
            clientId: $clientId,
            expectedNonce: $presented,
            accessToken: $tokens['access_token'],
        );

        $this->bindings->recordTestLogin($binding->id, (string) $row->operator_id);

        return ['binding' => $binding->id, 'return_path' => self::localPath($row->return_path)];
    }

    private function find(string $state): ?\stdClass
    {
        if ($state === '') {
            return null;
        }

        $digest = SecretToken::hash($state);

        foreach (
            DB::table('binding_test_logins')
                ->where('state_hash_prefix', SecretToken::prefix($state))
                ->get(['id', 'binding_id', 'operator_id', 'state_hash', 'nonce_hash', 'code_verifier', 'return_path']) as $candidate
        ) {
            if (is_string($candidate->state_hash) && hash_equals($candidate->state_hash, $digest)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * 🛑 A same-origin path or nothing. `//host` and `/\host` are other
     * origins to a browser, so a path is kept only when it starts with one
     * slash followed by something else.
     */
    private static function localPath(mixed $path): ?string
    {
        return is_string($path) && preg_match('#^/(?![/\\\\])[^\\s]*$#', $path) === 1 ? $path : null;
    }
}
