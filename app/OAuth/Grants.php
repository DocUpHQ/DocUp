<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\OAuth;

use App\Audit\ActorType;
use App\Audit\Audit;
use App\Auth\Providers\Bindings;
use App\Exceptions\OAuthError;
use App\Models\Organisation;
use App\Support\SecretToken;
use App\Support\Uuid;
use Illuminate\Support\Facades\DB;

/**
 * §8.24.10's grants and their tokens.
 *
 * A grant is the unit of revocation. Its access tokens live at most 60
 * minutes and are bound to one endpoint and one client. Its refresh token
 * rotates on every use, and 🛑 a rotated refresh token presented again
 * revokes the whole grant, because either the client or a thief has a copy
 * and the server cannot tell which.
 */
final readonly class Grants
{
    /** 🛑 §8.24.10: "An access token lives at most 60 minutes". */
    public const int ACCESS_SECONDS = 3600;

    /** §8.24.10: an organisation's grant lifetime, 1 to 90 days. */
    public const int GRANT_DAYS_MAX = 90;

    public const string ACCESS_PREFIX = 'docup_oat';

    public const string REFRESH_PREFIX = 'docup_ort';

    /** A new grant from a spent code, with its first tokens. */
    public function grantFromCode(RedeemedCode $code, Organisation $organisation): TokenPair
    {
        $grantId = Uuid::v7();
        $configured = $organisation->getAttribute('agent_grant_days');
        $days = max(1, min(self::GRANT_DAYS_MAX, is_numeric($configured) ? (int) $configured : 30));
        $seconds = $days * 86400;

        /*
         * 🛑 §8.24.10: "a grant ends at the earlier of the organisation's grant
         * lifetime … and, for a reader from an external binding, that
         * binding's reader-session lifetime, so an agent never outlives the
         * session its reader would hold on a documentation origin."
         */
        if ($code->sessionSeconds !== null) {
            $seconds = min($seconds, max(1, $code->sessionSeconds));
        }

        $expires = now()->addSeconds($seconds);

        DB::transaction(function () use ($grantId, $code, $expires): void {
            DB::table('oauth_grants')->insert([
                'id' => $grantId,
                'organisation_id' => $code->organisationId,
                'client' => $code->clientId,
                'resource' => $code->resource,
                'scope' => AuthorizationRequests::SCOPE,
                'binding_id' => $code->bindingId,
                'subject_hash' => $code->subjectHash,
                'reader_identity_id' => $code->readerIdentityId,
                'user_id' => $code->userId,
                'expires_at' => $expires,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });

        Audit::record(
            action: 'oauth.grant_issued',
            actorType: ActorType::System,
            organisationId: (string) $code->organisationId,
            subjectType: 'oauth_grant',
            subjectId: $grantId,
            payload: ['client_id_hash' => hash('sha256', (string) $code->clientId), 'lifetime_seconds' => (string) $seconds],
        );

        return $this->tokens($grantId, (string) $code->organisationId, $expires->getTimestamp());
    }

    /**
     * Rotate a refresh token: the old one is spent, a new pair is issued.
     *
     * @throws OAuthError `invalid_grant` for anything but a live refresh token
     *                    of this client and this resource; a reused one also
     *                    revokes its grant
     */
    public function refresh(string $refreshToken, string $clientId, string $resource): TokenPair
    {
        $row = $this->find($refreshToken, 'refresh', self::REFRESH_PREFIX);

        if ($row === null) {
            throw OAuthError::invalidGrant();
        }

        if ($row->rotated_at !== null) {
            $this->revoke((string) $row->grant_id, (string) $row->organisation_id, 'refresh_reuse');

            throw OAuthError::invalidGrant();
        }

        if (! $this->live($row) || ! hash_equals((string) $row->client, $clientId) || ! hash_equals((string) $row->resource, $resource)) {
            throw OAuthError::invalidGrant();
        }

        // 🛑 Conditional, so two refreshes racing with one token cannot both rotate it.
        $rotated = DB::table('oauth_tokens')->where('id', $row->id)->whereNull('rotated_at')->update(['rotated_at' => now()]);

        if ($rotated !== 1) {
            $this->revoke((string) $row->grant_id, (string) $row->organisation_id, 'refresh_reuse');

            throw OAuthError::invalidGrant();
        }

        return $this->tokens((string) $row->grant_id, (string) $row->organisation_id, (int) strtotime((string) $row->grant_expires_at));
    }

    /**
     * The grant a presented access or refresh token belongs to, or null.
     *
     * @return array{grantId: string, organisationId: string, clientId: string}|null
     */
    public function ownerOf(string $token): ?array
    {
        $row = str_starts_with($token, self::REFRESH_PREFIX.'_')
            ? $this->find($token, 'refresh', self::REFRESH_PREFIX)
            : $this->find($token, 'access', self::ACCESS_PREFIX);

        return $row === null ? null : [
            'grantId' => (string) $row->grant_id,
            'organisationId' => (string) $row->organisation_id,
            'clientId' => (string) $row->client,
        ];
    }

    /**
     * Revoke a grant, once, audited.
     *
     * @param  string  $reason  fixed vocabulary: refresh_reuse, code_replay, revoked_by_client, …
     */
    public function revoke(string $grantId, string $organisationId, string $reason): void
    {
        $revoked = DB::table('oauth_grants')->where('id', $grantId)->whereNull('revoked_at')->update([
            'revoked_at' => now(),
            'revoked_reason' => $reason,
            'updated_at' => now(),
        ]);

        if ($revoked === 1) {
            Audit::record(
                action: $reason === 'refresh_reuse' ? 'oauth.refresh_reuse_refused' : 'oauth.grant_revoked',
                actorType: ActorType::System,
                organisationId: $organisationId,
                subjectType: 'oauth_grant',
                subjectId: $grantId,
                reasonCode: $reason,
            );
        }
    }

    /**
     * 🛑 §8.24.8 (RM-361): end every live grant a DocUp user holds, in one
     * organisation or everywhere. Called when the user loses their last role
     * in an organisation and when they are erased, so an agent never
     * outlives the person it reads as.
     *
     * @param  string  $userId  raw 16 bytes
     * @param  string|null  $organisationId  raw 16 bytes; null for every organisation
     * @param  string  $reason  fixed vocabulary: member_removed, user_erased
     * @return int how many grants were revoked
     */
    public function revokeForUser(string $userId, ?string $organisationId, string $reason): int
    {
        $grants = DB::table('oauth_grants')
            ->where('user_id', $userId)
            ->whereNull('revoked_at')
            ->when($organisationId !== null, static fn ($query) => $query->where('organisation_id', $organisationId))
            ->get(['id', 'organisation_id']);

        foreach ($grants as $grant) {
            $this->revoke((string) $grant->id, (string) $grant->organisation_id, $reason);
        }

        return $grants->count();
    }

    /**
     * 🛑 §8.24.10 and §10.8: validate an access token on an MCP request. One
     * indexed lookup, no positive cache, so a revocation, a block or a
     * deprovisioned reader takes effect on the next request.
     */
    public function access(string $token, Organisation $organisation, string $resource, ClientDirectory $clients, Bindings $bindings): ?ValidatedAccess
    {
        if (! str_starts_with($token, self::ACCESS_PREFIX.'_')) {
            return null;
        }

        $row = $this->find($token, 'access', self::ACCESS_PREFIX);

        if ($row === null
            || ! $this->live($row)
            || strtotime((string) $row->expires_at) <= time()
            || ! hash_equals((string) $row->organisation_id, $organisation->id)
            || ! hash_equals((string) $row->resource, $resource)
            || $row->deprovisioned_at !== null
            || $clients->isBlocked((string) $row->client)
            /*
             * §8.24.8: the binding the reader signed in through is still
             * active. A DocUp user's grant names no binding: their membership
             * and erasure end it instead ({@see self::revokeForUser()}).
             */
            || (is_string($row->binding_id) && ! $bindings->isActive($row->binding_id))) {
            return null;
        }

        // Written at most once a minute: last-used is for a reader's Account page, not an audit trail.
        if ($row->last_used_at === null || strtotime((string) $row->last_used_at) < time() - 60) {
            DB::table('oauth_grants')->where('id', $row->grant_id)->update(['last_used_at' => now()]);
        }

        return new ValidatedAccess(
            grantId: (string) $row->grant_id,
            clientId: (string) $row->client,
            bindingId: is_string($row->binding_id) ? $row->binding_id : null,
            subjectHash: is_string($row->subject_hash) ? $row->subject_hash : null,
            readerIdentityId: is_string($row->reader_identity_id) ? $row->reader_identity_id : null,
            userId: is_string($row->user_id) ? $row->user_id : null,
        );
    }

    /**
     * An access token and a rotated refresh token for a grant.
     *
     * @param  int  $grantExpires  unix seconds; no token outlives its grant
     */
    private function tokens(string $grantId, string $organisationId, int $grantExpires): TokenPair
    {
        $access = SecretToken::generate(self::ACCESS_PREFIX);
        $refresh = SecretToken::generate(self::REFRESH_PREFIX);
        $accessExpires = min(time() + self::ACCESS_SECONDS, $grantExpires);

        foreach ([[$access, 'access', $accessExpires], [$refresh, 'refresh', $grantExpires]] as [$secret, $kind, $expires]) {
            DB::table('oauth_tokens')->insert([
                'id' => Uuid::v7(),
                'grant_id' => $grantId,
                'organisation_id' => $organisationId,
                'kind' => $kind,
                'secret_hash_prefix' => SecretToken::prefix($secret),
                'secret_hash' => SecretToken::hash($secret),
                'expires_at' => date('Y-m-d H:i:s', $expires),
                'created_at' => now(),
            ]);
        }

        return new TokenPair($access, $refresh, max(1, $accessExpires - time()), $grantId);
    }

    /** The token row with its grant, by hash prefix then a constant-time comparison. */
    private function find(string $token, string $kind, string $prefix): ?\stdClass
    {
        if (! str_starts_with($token, $prefix.'_')) {
            return null;
        }

        $candidates = DB::table('oauth_tokens')
            ->join('oauth_grants', 'oauth_grants.id', '=', 'oauth_tokens.grant_id')
            ->leftJoin('reader_identities', 'reader_identities.id', '=', 'oauth_grants.reader_identity_id')
            ->where('oauth_tokens.secret_hash_prefix', SecretToken::prefix($token))
            ->where('oauth_tokens.kind', $kind)
            ->limit(8)
            ->get([
                'oauth_tokens.id',
                'oauth_tokens.grant_id',
                'oauth_tokens.secret_hash',
                'oauth_tokens.expires_at',
                'oauth_tokens.rotated_at',
                'oauth_grants.organisation_id',
                'oauth_grants.client',
                'oauth_grants.resource',
                'oauth_grants.binding_id',
                'oauth_grants.subject_hash',
                'oauth_grants.reader_identity_id',
                'oauth_grants.user_id',
                'oauth_grants.expires_at as grant_expires_at',
                'oauth_grants.revoked_at',
                'oauth_grants.last_used_at',
                'reader_identities.deprovisioned_at',
            ]);

        foreach ($candidates as $row) {
            if (is_string($row->secret_hash) && SecretToken::matches($token, $row->secret_hash)) {
                return $row;
            }
        }

        return null;
    }

    /** Whether the token's grant is unrevoked and unexpired. */
    private function live(\stdClass $row): bool
    {
        return $row->revoked_at === null && strtotime((string) $row->grant_expires_at) > time();
    }
}
