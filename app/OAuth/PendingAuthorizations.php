<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\OAuth;

use App\Audit\ActorType;
use App\Audit\Audit;
use App\Auth\OrganisationContext;
use App\Auth\Providers\Oidc\OidcExchange;
use App\Models\Organisation;
use App\Support\SecretToken;
use App\Support\Uuid;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * 🛑 The sole reader and writer of `oauth_pending_authorizations` (§8.24.8).
 *
 * A validated `/oauth/authorize` request waits here while its reader signs in
 * and consents. Three facts make it safe to leave the dashboard and come back:
 *
 * 1. **The browser that began it is named by its dashboard session**, under
 *    {@see self::SESSION_KEY}. Nothing in a URL names the row.
 * 2. **A binding's answer is not yet the browser's.** An identity provider
 *    returns to DocUp in whatever browser completed its login, so a sign-in
 *    leaves the row *signed in* with a one-use claim, and only the session
 *    that began the request can {@see self::claim()} it. Without this, an
 *    attacker could start a request, send a victim to the provider's login
 *    link, and receive a grant in the victim's name: the session swap
 *    §8.12.10's handoff closes with its PKCE verifier, closed here the same
 *    way.
 * 3. **Everything is single use, by conditional update.** A row is signed in
 *    once, claimed once and consumed once, and a race between two requests
 *    is decided by the database's affected-row count.
 */
final readonly class PendingAuthorizations
{
    /**
     * 🛑 How long a reader has to sign in and consent: ten minutes, as
     * {@see OidcExchange::TTL_SECONDS} allows for a
     * provider round trip, which this one may contain.
     */
    public const int TTL_SECONDS = 600;

    /** The dashboard session key naming the browser's pending request. */
    public const string SESSION_KEY = 'oauth.pending';

    /** Prefix of the one-use claim a sign-in returns with. */
    public const string CLAIM_PREFIX = 'docup_oacl';

    /**
     * @param  OrganisationContext  $context  crossed deliberately: the request
     *                                        arrives with no tenant context, and
     *                                        its resource named the organisation
     */
    public function __construct(
        private OrganisationContext $context,
    ) {}

    /**
     * Hold a validated request for its reader, and name it in this browser's
     * dashboard session. A second request from the same browser replaces the
     * first.
     */
    public function open(Request $request, AuthorizationRequest $authorization): void
    {
        $id = Uuid::toBytes(Uuid::v7());

        DB::table('oauth_pending_authorizations')->insert([
            'id' => $id,
            'organisation_id' => $authorization->organisation->id,
            'client' => $authorization->client->id,
            'redirect_uri' => $authorization->redirectUri,
            'state' => $authorization->state,
            'code_challenge' => $authorization->codeChallenge,
            'resource' => $authorization->resource,
            'issuer' => $authorization->issuer,
            'expires_at' => now()->addSeconds(self::TTL_SECONDS),
            'created_at' => now(),
        ]);

        $request->session()->put(self::SESSION_KEY, Uuid::toText($id));
    }

    /**
     * This browser's pending request, while it can still be signed in to:
     * live and unconsumed. Null when the session names none.
     */
    public function forBrowser(Request $request): ?PendingAuthorization
    {
        $named = $request->hasSession() ? $request->session()->get(self::SESSION_KEY) : null;
        $id = is_string($named) ? Uuid::tryToBytes($named) : null;

        return $id === null ? null : $this->live($id);
    }

    /**
     * Record that a binding vouched for the reader, and return the claim the
     * browser must bring back to {@see self::claim()}.
     *
     * 🛑 Once only: a second sign-in against the same request is refused, so
     * a request cannot be re-pointed at another reader after the first.
     *
     * @param  string  $pendingId  raw 16 bytes, from the leg's own exchange row
     * @return string|null the claim, or null when the request is gone, spent or already signed in
     */
    public function signIn(string $pendingId, AuthorizingReader $reader): ?string
    {
        $claim = SecretToken::generate(self::CLAIM_PREFIX);

        $signed = DB::table('oauth_pending_authorizations')
            ->where('id', $pendingId)
            ->whereNull('signed_in_at')
            ->whereNull('consumed_at')
            ->where('expires_at', '>', now())
            ->update([
                'binding_id' => $reader->bindingId,
                'subject_hash' => $reader->subjectHash,
                'reader_identity_id' => $reader->readerIdentityId,
                'user_id' => $reader->userId,
                'session_seconds' => $reader->sessionSeconds,
                'claim_hash' => SecretToken::hash($claim),
                'signed_in_at' => now(),
            ]);

        return $signed === 1 ? $claim : null;
    }

    /**
     * 🛑 The browser that began the request takes the sign-in as its own.
     *
     * The session must name the row the sign-in completed, and the claim must
     * be that row's. Claiming again from the same browser, a refresh, returns
     * the same request; a claim that arrives in any other browser, which is
     * where an attacker's link would deliver it, finds nothing here and is
     * spent by {@see self::spendClaim()}.
     */
    public function claim(Request $request, string $claim): ?PendingAuthorization
    {
        $pending = $this->forBrowser($request);

        if ($pending === null || ! str_starts_with($claim, self::CLAIM_PREFIX.'_')) {
            return null;
        }

        $row = DB::table('oauth_pending_authorizations')->where('id', $pending->id)->first(['claim_hash']);

        if ($row === null || ! is_string($row->claim_hash) || ! SecretToken::matches($claim, $row->claim_hash)) {
            return null;
        }

        DB::table('oauth_pending_authorizations')
            ->where('id', $pending->id)
            ->whereNotNull('signed_in_at')
            ->whereNull('claimed_at')
            ->update(['claimed_at' => now()]);

        $claimed = $this->live($pending->id);

        return $claimed?->reader === null ? null : $claimed;
    }

    /**
     * Spend a request whose claim arrived in a browser that did not begin it
     * (see {@see self::claim()}), so neither browser can use it afterwards. A
     * request the right browser already claimed is left alone: the claim
     * buys nothing without that browser's session.
     *
     * @param  string  $claim  as presented
     */
    public function spendClaim(string $claim): void
    {
        if (! str_starts_with($claim, self::CLAIM_PREFIX.'_')) {
            return;
        }

        DB::table('oauth_pending_authorizations')
            ->where('claim_hash', SecretToken::hash($claim))
            ->whereNull('claimed_at')
            ->whereNull('consumed_at')
            ->update(['consumed_at' => now()]);
    }

    /**
     * 🛑 Issue the code: spend the request, then hand the reader's identity to
     * {@see AuthorizationCodes::issue()}. Called only from the consent step,
     * once the reader agreed (§8.24.11: consent is never skipped).
     *
     * @return string|null the client's redirect with the code, or null when
     *                     the request was spent or never claimed
     */
    public function issue(PendingAuthorization $pending, AuthorizationRequest $authorization, AuthorizationCodes $codes): ?string
    {
        if ($pending->reader === null || ! $this->consume($pending->id, requireClaim: true)) {
            return null;
        }

        Audit::record(
            action: 'oauth.reader_authorized',
            actorType: $pending->reader->userId === null ? ActorType::System : ActorType::User,
            organisationId: $pending->organisationId,
            actorId: $pending->reader->userId,
            subjectType: 'oauth_pending_authorization',
            subjectId: $pending->id,
            reasonCode: 'agreed_by_reader',
            payload: [
                'client' => $pending->clientId,
                'binding' => $pending->reader->bindingId === null ? 'docup' : Uuid::toText($pending->reader->bindingId),
            ],
        );

        return $codes->issue($authorization, $pending->reader);
    }

    /**
     * Spend the request and tell the client the reader refused, or could not
     * be asked.
     */
    public function refuse(PendingAuthorization $pending, string $description): string
    {
        $this->consume($pending->id, requireClaim: false);

        return $pending->redirect(['error' => 'access_denied', 'error_description' => $description]);
    }

    /**
     * The reader said no on the consent screen: audited as their decision,
     * and told to the client as RFC 6749's `access_denied`.
     */
    public function decline(PendingAuthorization $pending): string
    {
        Audit::record(
            action: 'oauth.consent_refused',
            actorType: $pending->reader?->userId === null ? ActorType::System : ActorType::User,
            organisationId: $pending->organisationId,
            actorId: $pending->reader?->userId,
            subjectType: 'oauth_pending_authorization',
            subjectId: $pending->id,
            reasonCode: 'refused_by_reader',
            payload: ['client' => $pending->clientId],
        );

        return $this->refuse($pending, 'The reader refused.');
    }

    /**
     * The organisation the request is for, across tenants by its key.
     */
    public function organisation(PendingAuthorization $pending): ?Organisation
    {
        return $this->context->acrossAllOrganisations(
            static fn (): ?Organisation => Organisation::query()->whereKey($pending->organisationId)->first(),
        );
    }

    /**
     * Delete requests this many minutes past their window (§20.3). A spent
     * request carries nothing the audit chain does not.
     */
    public function sweep(int $minutes): int
    {
        return DB::table('oauth_pending_authorizations')->where('expires_at', '<=', now()->subMinutes($minutes))->delete();
    }

    /** @param  string  $id  raw 16 bytes */
    private function consume(string $id, bool $requireClaim): bool
    {
        $query = DB::table('oauth_pending_authorizations')
            ->where('id', $id)
            ->whereNull('consumed_at')
            ->where('expires_at', '>', now());

        if ($requireClaim) {
            $query->whereNotNull('claimed_at');
        }

        return $query->update(['consumed_at' => now()]) === 1;
    }

    /** @param  string  $id  raw 16 bytes */
    private function live(string $id): ?PendingAuthorization
    {
        $row = DB::table('oauth_pending_authorizations')
            ->where('id', $id)
            ->whereNull('consumed_at')
            ->where('expires_at', '>', now())
            ->first();

        if ($row === null) {
            return null;
        }

        $reader = $row->claimed_at === null ? null : new AuthorizingReader(
            bindingId: is_string($row->binding_id) ? $row->binding_id : null,
            subjectHash: is_string($row->subject_hash) ? $row->subject_hash : null,
            readerIdentityId: is_string($row->reader_identity_id) ? $row->reader_identity_id : null,
            userId: is_string($row->user_id) ? $row->user_id : null,
            sessionSeconds: is_numeric($row->session_seconds) ? (int) $row->session_seconds : null,
        );

        return new PendingAuthorization(
            id: (string) $row->id,
            organisationId: (string) $row->organisation_id,
            clientId: (string) $row->client,
            redirectUri: (string) $row->redirect_uri,
            state: is_string($row->state) ? $row->state : null,
            codeChallenge: (string) $row->code_challenge,
            resource: (string) $row->resource,
            issuer: (string) $row->issuer,
            reader: $reader,
        );
    }
}
