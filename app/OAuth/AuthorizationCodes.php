<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\OAuth;

use App\Exceptions\OAuthCodeReplayed;
use App\Exceptions\OAuthError;
use App\Support\SecretToken;
use App\Support\Uuid;
use Illuminate\Support\Facades\DB;

/**
 * §8.24.10's authorization codes: single use, at most 60 seconds, bound to
 * the client, the redirect, the PKCE challenge, the resource and the reader.
 *
 * Consent (RM-362) calls {@see self::issue()} once the reader has agreed;
 * the token endpoint calls {@see self::redeem()}.
 */
final readonly class AuthorizationCodes
{
    /** 🛑 §8.24.10 and §20.3: "live for 60 seconds". */
    public const int LIFETIME_SECONDS = 60;

    /** The visible marker a leaked code carries (§9.1.4). */
    public const string PREFIX = 'docup_oac';

    /**
     * A code for an authorised request, and the redirect that carries it.
     *
     * @return string the client's redirect, with `code`, `state` and `iss`
     */
    public function issue(AuthorizationRequest $authorization, AuthorizingReader $reader): string
    {
        $code = SecretToken::generate(self::PREFIX);

        DB::table('oauth_authorization_codes')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => $authorization->organisation->id,
            'secret_hash_prefix' => SecretToken::prefix($code),
            'secret_hash' => SecretToken::hash($code),
            'client' => $authorization->client->id,
            'redirect_uri' => $authorization->redirectUri,
            'code_challenge' => $authorization->codeChallenge,
            'resource' => $authorization->resource,
            'binding_id' => $reader->bindingId,
            'subject_hash' => $reader->subjectHash,
            'reader_identity_id' => $reader->readerIdentityId,
            'user_id' => $reader->userId,
            'session_seconds' => $reader->sessionSeconds,
            'expires_at' => now()->addSeconds(self::LIFETIME_SECONDS),
            'created_at' => now(),
        ]);

        return $authorization->redirect(['code' => $code]);
    }

    /**
     * Spend a code, once, for the client, redirect, verifier and resource it
     * was issued for.
     *
     * 🛑 Spent by a conditional UPDATE, so two exchanges racing for one code
     * cannot both win. A code presented again after it was spent is a replay:
     * RFC 6749 §4.1.2 says the server SHOULD revoke what it issued from it,
     * so the grant it became is handed back for revocation.
     *
     * @throws OAuthError `invalid_grant` for every way a code can be wrong
     * @throws OAuthCodeReplayed for a code already spent
     */
    public function redeem(string $code, string $clientId, string $redirectUri, string $verifier, string $resource): RedeemedCode
    {
        $row = null;

        if (str_starts_with($code, self::PREFIX.'_')) {
            foreach (DB::table('oauth_authorization_codes')->where('secret_hash_prefix', SecretToken::prefix($code))->limit(8)->get() as $candidate) {
                if (is_string($candidate->secret_hash) && SecretToken::matches($code, $candidate->secret_hash)) {
                    $row = $candidate;

                    break;
                }
            }
        }

        if ($row === null) {
            throw OAuthError::invalidGrant();
        }

        if ($row->used_at !== null) {
            throw new OAuthCodeReplayed(is_string($row->grant_id) ? $row->grant_id : null);
        }

        $bound = hash_equals((string) $row->client, $clientId)
            && hash_equals((string) $row->redirect_uri, $redirectUri)
            && hash_equals((string) $row->resource, $resource)
            && strtotime((string) $row->expires_at) > time()
            && hash_equals((string) $row->code_challenge, self::challengeOf($verifier));

        // Spent even when it fails: a code that was tried with the wrong verifier is not tried again.
        $spent = DB::table('oauth_authorization_codes')->where('id', $row->id)->whereNull('used_at')->update(['used_at' => now()]);

        if ($spent !== 1) {
            throw new OAuthCodeReplayed(null);
        }

        if (! $bound) {
            throw OAuthError::invalidGrant();
        }

        return RedeemedCode::fromRow($row);
    }

    /** Record the grant a code became, so a replay can revoke it. */
    public function bindGrant(string $codeId, string $grantId): void
    {
        DB::table('oauth_authorization_codes')->where('id', $codeId)->update(['grant_id' => $grantId]);
    }

    /**
     * Delete codes that ran out this many minutes ago (§20.3).
     *
     * A used code is kept until then, so a second use inside its life is still
     * recognised as a replay.
     *
     * @return int how many went
     */
    public function sweep(int $minutes): int
    {
        return DB::table('oauth_authorization_codes')->where('expires_at', '<', now()->subMinutes($minutes))->delete();
    }

    /**
     * RFC 7636 §4.6: BASE64URL(SHA-256(verifier)). A verifier outside RFC
     * 7636's 43–128 unreserved characters yields a value no challenge equals.
     */
    private static function challengeOf(string $verifier): string
    {
        if (preg_match('/^[A-Za-z0-9._~-]{43,128}$/', $verifier) !== 1) {
            return '';
        }

        return rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    }
}
