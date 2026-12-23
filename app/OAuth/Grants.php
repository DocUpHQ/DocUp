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
use App\Models\ReaderIdentity;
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
        $lifetime = self::lifetimeSeconds($organisation, $code->sessionSeconds);

        return $this->open([
            'organisation_id' => $code->organisationId,
            'client' => $code->clientId,
            'resource' => $code->resource,
            'binding_id' => $code->bindingId,
            'subject_hash' => $code->subjectHash,
            'reader_identity_id' => $code->readerIdentityId,
            'user_id' => $code->userId,
        ], $lifetime, 'code_exchanged', refreshable: true);
    }

    /**
     * A new grant on an identity provider's word (§8.24.12), with one access
     * token and nothing to refresh it.
     *
     * 🛑 It ends with that token. "The client asks the identity provider
     * again, which is where the policy lives", so somebody the provider no
     * longer vouches for is out within the hour.
     *
     * @param  bool  $groupsVouched  whether the provider said which groups the reader is in
     */
    public function grantFromAssertion(ReaderIdentity $identity, string $clientId, string $resource, bool $groupsVouched, Organisation $organisation): TokenPair
    {
        return $this->open([
            'organisation_id' => $organisation->id,
            'client' => $clientId,
            'resource' => $resource,
            'binding_id' => $identity->binding_id,
            'subject_hash' => $identity->subject_hash,
            'reader_identity_id' => $identity->id,
            'agreed_by' => 'identity_provider',
            'groups_vouched' => $groupsVouched,
        ], self::ACCESS_SECONDS, 'assertion_exchanged', refreshable: false);
    }

    /**
     * Write a grant, audit it and issue its first tokens.
     *
     * @param  array{organisation_id: string, client: string, ...<string, bool|string|null>}  $grant
     * @param  string  $reason  fixed vocabulary: code_exchanged, assertion_exchanged
     */
    private function open(array $grant, int $lifetime, string $reason, bool $refreshable): TokenPair
    {
        $grantId = Uuid::v7();
        $expires = now()->addSeconds($lifetime);

        DB::table('oauth_grants')->insert($grant + [
            'id' => $grantId,
            'scope' => AuthorizationRequests::SCOPE,
            'expires_at' => $expires,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Audit::record(
            action: 'oauth.grant_issued',
            actorType: ActorType::System,
            organisationId: $grant['organisation_id'],
            subjectType: 'oauth_grant',
            subjectId: $grantId,
            reasonCode: $reason,
            payload: ['client_id_hash' => hash('sha256', $grant['client']), 'lifetime_seconds' => (string) $lifetime],
        );

        return $this->tokens($grantId, $grant['organisation_id'], $expires->getTimestamp(), $refreshable);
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
     * @param  string  $reason  fixed vocabulary: refresh_reuse, code_replay, revoked_by_client, client_blocked, …
     * @param  string|null  $actorId  raw 16 bytes, the person who ended it; null when no person did
     * @return bool whether this call ended it
     */
    public function revoke(string $grantId, string $organisationId, string $reason, ?string $actorId = null): bool
    {
        $revoked = DB::table('oauth_grants')->where('id', $grantId)->whereNull('revoked_at')->update([
            'revoked_at' => now(),
            'revoked_reason' => $reason,
            'updated_at' => now(),
        ]);

        if ($revoked === 1) {
            Audit::record(
                action: $reason === 'refresh_reuse' ? 'oauth.refresh_reuse_refused' : 'oauth.grant_revoked',
                actorType: $actorId === null ? ActorType::System : ActorType::User,
                organisationId: $organisationId,
                actorId: $actorId,
                subjectType: 'oauth_grant',
                subjectId: $grantId,
                reasonCode: $reason,
            );
        }

        return $revoked === 1;
    }

    /**
     * 🛑 §8.24.11: end every live grant of the clients a rule covers, in one
     * organisation or everywhere. Compared per client rather than in SQL,
     * because a block on a host is about a URL's host, which a `LIKE` over
     * the whole URL would get wrong.
     *
     * @param  \Closure(string): bool  $covers  given a `client_id`
     * @param  string|null  $organisationId  raw 16 bytes; null for every organisation
     * @param  string  $reason  fixed vocabulary: client_blocked, client_refused, client_removed
     * @param  string|null  $actorId  raw 16 bytes
     * @return int how many grants were revoked
     */
    public function revokeForClients(\Closure $covers, ?string $organisationId, string $reason, ?string $actorId): int
    {
        $live = static fn () => DB::table('oauth_grants')
            ->whereNull('revoked_at')
            ->when($organisationId !== null, static fn ($query) => $query->where('organisation_id', $organisationId));
        $ended = 0;

        foreach ($live()->distinct()->pluck('client') as $client) {
            if (! is_string($client) || ! $covers($client)) {
                continue;
            }

            foreach ($live()->where('client_hash', hash('sha256', $client, true))->get(['id', 'organisation_id']) as $grant) {
                $ended += $this->revoke((string) $grant->id, (string) $grant->organisation_id, $reason, $actorId) ? 1 : 0;
            }
        }

        return $ended;
    }

    /** The organisation's grant lifetime in days, 1 to 90 (§8.24.10). */
    public static function days(Organisation $organisation): int
    {
        $configured = $organisation->getAttribute('agent_grant_days');

        return max(1, min(self::GRANT_DAYS_MAX, is_numeric($configured) ? (int) $configured : 30));
    }

    /**
     * How long a new grant lasts, as the consent screen says and as
     * {@see self::grantFromCode()} issues.
     *
     * 🛑 §8.24.10: "a grant ends at the earlier of the organisation's grant
     * lifetime … and, for a reader from an external binding, that binding's
     * reader-session lifetime, so an agent never outlives the session its
     * reader would hold on a documentation origin."
     *
     * @param  int|null  $sessionSeconds  an external binding's reader-session lifetime
     */
    public static function lifetimeSeconds(Organisation $organisation, ?int $sessionSeconds): int
    {
        $seconds = self::days($organisation) * 86400;

        return $sessionSeconds === null ? $seconds : min($seconds, max(1, $sessionSeconds));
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
        return $this->revokeOf('user_id', $userId, $organisationId, $reason);
    }

    /**
     * End every live grant of one reader identity, when it is erased.
     *
     * @param  string  $readerIdentityId  raw 16 bytes
     * @param  string  $reason  fixed vocabulary: reader_erased
     * @return int how many grants were revoked
     */
    public function revokeForReader(string $readerIdentityId, string $reason): int
    {
        return $this->revokeOf('reader_identity_id', $readerIdentityId, null, $reason);
    }

    /**
     * 🛑 §8.24.12: end every live grant in an organisation that its identity
     * provider agreed to, when the organisation stops trusting that provider
     * with it. Those a reader consented to are theirs, and stay.
     *
     * @param  string  $organisationId  raw 16 bytes
     * @param  string  $reason  fixed vocabulary: identity_provider_changed
     * @param  string|null  $actorId  raw 16 bytes
     * @return int how many grants were revoked
     */
    public function revokeAgreedByProvider(string $organisationId, string $reason, ?string $actorId): int
    {
        return $this->revokeOf('agreed_by', 'identity_provider', $organisationId, $reason, $actorId);
    }

    /** @param  'user_id'|'reader_identity_id'|'agreed_by'  $column  whose grants */
    private function revokeOf(string $column, string $id, ?string $organisationId, string $reason, ?string $actorId = null): int
    {
        $grants = DB::table('oauth_grants')
            ->where($column, $id)
            ->whereNull('revoked_at')
            ->when($organisationId !== null, static fn ($query) => $query->where('organisation_id', $organisationId))
            ->get(['id', 'organisation_id']);

        foreach ($grants as $grant) {
            $this->revoke((string) $grant->id, (string) $grant->organisation_id, $reason, $actorId);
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
            // §8.24.11: neither blocked, nor refused, nor waiting for approval.
            || ! $clients->isAllowed((string) $row->client, $organisation)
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
            groupsVouched: (int) $row->groups_vouched === 1,
        );
    }

    /**
     * An access token for a grant, and a refresh token where it may have one.
     *
     * @param  int  $grantExpires  unix seconds; no token outlives its grant
     */
    private function tokens(string $grantId, string $organisationId, int $grantExpires, bool $refreshable = true): TokenPair
    {
        $access = SecretToken::generate(self::ACCESS_PREFIX);
        $refresh = $refreshable ? SecretToken::generate(self::REFRESH_PREFIX) : null;
        $accessExpires = min(time() + self::ACCESS_SECONDS, $grantExpires);

        foreach ([[$access, 'access', $accessExpires], [$refresh, 'refresh', $grantExpires]] as [$secret, $kind, $expires]) {
            if ($secret === null) {
                continue;
            }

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
                'oauth_grants.groups_vouched',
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
