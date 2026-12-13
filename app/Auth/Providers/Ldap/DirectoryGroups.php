<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Auth\Providers\Ldap;

use App\Access\PolicySimulator;
use App\Auth\OrganisationContext;
use App\Auth\Providers\Bindings;
use App\Auth\Providers\Federation\ReaderProvisioning;
use App\Models\ReaderIdentity;
use App\Readers\Grants\GrantMinter;
use App\Readers\ReaderSessions;
use App\Support\Uuid;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * 🛑 C-15: a group removed in the directory leaves the reader **before** they
 * next sign in.
 *
 * §17's Phase 26b exit criterion reads "an LDAP group removal drops access on
 * the next decision". `reader_groups` is written only by
 * {@see ReaderProvisioning}, and for LDAP that runs only inside a sign-in, so
 * without this a reader holding a live session would keep a group the directory
 * had taken away for as long as the session lived — up to
 * {@see ReaderSessions::ABSOLUTE_SECONDS}.
 *
 * A directory, unlike an OIDC or SAML provider, can be asked again without the
 * reader. So this class does two things, and keeps them apart on purpose:
 *
 * - **The write side**, {@see self::refresh()}: on the serving path, once a
 *   reader's groups are older than {@see self::RECHECK_AFTER_SECONDS}, the
 *   directory is read again through {@see LdapAuthenticator::reconfirm()} and
 *   the groups reconciled — a removal moves `identity_epoch`, so every grant
 *   minted before it is refused on its next request.
 * - **The read side**, {@see self::stillConfirmed()}: groups the directory has
 *   not confirmed for {@see self::LAPSE_AFTER_SECONDS} stop counting towards
 *   §12.3's `members` rung, whatever the column still says.
 *
 * 🛑 The read side is what makes the bound a bound. Without it the bound would
 * hold only while the directory answers, and a directory that stopped
 * answering — an outage, a revoked service account, an erased entry — would
 * leave every stored group standing until the session ended, which is the
 * finding over again by another route. It is a read, so
 * {@see PolicySimulator}, which may not write, applies it too and
 * still agrees with the serving path.
 *
 * ## The bound
 *
 * While the directory answers, a removal reaches the decision within
 * `RECHECK_AFTER_SECONDS + GrantMinter::MAX_TTL_SECONDS`: the re-read is due one
 * interval after the last, and runs on the reader's next session-path request,
 * which an active reader makes at the latest when their grant expires. If the
 * directory does not answer, the groups lapse at `LAPSE_AFTER_SECONDS`, and a
 * grant minted just before that carries them for one grant lifetime more. Both
 * are built from §8.12.11's grant lifetime and restate no number, which is
 * §8.12.15's rule for every revocation bound.
 */
final readonly class DirectoryGroups
{
    /**
     * How old a confirmation may be before the serving path asks again.
     *
     * 🛑 One grant lifetime, and not less: a grant carries the reader's level
     * for its whole life, so an answer fresher than the grant would sit behind
     * it unused while costing the directory a search. Not more either, or the
     * directory would be asked less often than the decision it feeds is made.
     */
    public const int RECHECK_AFTER_SECONDS = GrantMinter::MAX_TTL_SECONDS;

    /**
     * How old a confirmation may be before the groups stop counting.
     *
     * 🛑 One re-check interval plus one grant lifetime of grace, so a single
     * failed re-read — a directory restarting, a dropped connection — does not
     * strip readers of a page they are in the middle of. And no more grace than
     * that: past it, an unconfirmed group is an unverified claim, and §8.12.19
     * answers a provider that cannot currently vouch for anyone by refusing,
     * never by falling back.
     */
    public const int LAPSE_AFTER_SECONDS = self::RECHECK_AFTER_SECONDS + GrantMinter::MAX_TTL_SECONDS;

    /**
     * How long one attempt holds off the next, per reader and per directory.
     *
     * 🛑 Two jobs. A page is sixty requests that all find the grant expired at
     * once, and without a latch each would open its own connection to the
     * operator's directory. And a directory that is down must not cost every
     * request a {@see LdapConnection::TIMEOUT_SECONDS} wait: after a failure
     * nobody asks that directory again for this long, which is short beside
     * the grace above, so a recovered directory is still asked well before
     * anything lapses.
     */
    public const int RETRY_AFTER_SECONDS = 60;

    /**
     * @param  Bindings  $bindings  the directory a reader's groups come from
     * @param  LdapAuthenticator  $authenticator  reconfirms the groups with the directory
     * @param  OrganisationContext  $context  identities are read across organisations
     */
    public function __construct(
        private Bindings $bindings,
        private LdapAuthenticator $authenticator,
        private OrganisationContext $context,
    ) {}

    /**
     * 🛑 The read side: whether groups the directory confirmed at `$checkedAt`
     * still count at `$now`.
     *
     * @param  int|null  $checkedAt  unix seconds of the last confirmation, or
     *                               null for groups a provider asserted at
     *                               sign-in — OIDC and SAML hand facts over
     *                               only at a login, so §8.13.7's every-login
     *                               reconciliation is all there is for them,
     *                               and their groups are left exactly as
     *                               before
     * @param  int  $now  unix seconds
     */
    public static function stillConfirmed(?int $checkedAt, int $now): bool
    {
        if ($checkedAt === null) {
            return true;
        }

        return $now - $checkedAt <= self::LAPSE_AFTER_SECONDS;
    }

    /**
     * {@see self::stillConfirmed()}, from `reader_identities.directory_checked_at`
     * as stored.
     *
     * One reading of the column for serving and for §8.12.25's simulator, so
     * the two cannot disagree about a lapse (RM-217). A timestamp that will not
     * parse is treated as the oldest there is, so a malformed value lapses the
     * groups rather than keeping them.
     *
     * @param  string|null  $checkedAt  the column's value; null for groups a
     *                                  provider asserted at sign-in
     * @param  int  $now  unix seconds
     */
    public static function stillConfirmedAt(?string $checkedAt, int $now): bool
    {
        if ($checkedAt === null) {
            return self::stillConfirmed(null, $now);
        }

        $parsed = strtotime($checkedAt);

        return self::stillConfirmed($parsed === false ? 0 : $parsed, $now);
    }

    /**
     * 🛑 The write side: read this reader's entry again if their groups are due
     * for it.
     *
     * Called from the serving path's own call site — `ReaderResolver`'s
     * session step — and never from `ReaderResolver::establishAs()`, whose
     * contract is that it performs no writes: §8.12.25's simulator drives it,
     * and a simulation that re-read a directory and reconciled what it found
     * would be a write.
     *
     * Never throws. A directory that cannot be asked confirms nothing, and the
     * read side turns "nothing confirmed" into "no group" on its own; there is
     * no failure here for a caller to handle, which is what lets this run in
     * front of every decision without becoming a way to fail one.
     *
     * @param  string  $readerIdentityId  raw 16 bytes
     * @param  int|null  $now  unix seconds; null reads the clock
     */
    public function refresh(string $readerIdentityId, ?int $now = null): void
    {
        $now ??= time();

        /*
         * 🛑 One narrow primary-key read first, because this runs on every
         * session-path request for a reader identity and is almost always not
         * due. The whole model is loaded only when it is. Across every
         * organisation, for the reason `ReaderSessions::identityFor()` spans:
         * a reader is not a tenant, and the key came from the session row.
         */
        $row = $this->context->acrossAllOrganisations(
            static fn (): ?object => DB::table('reader_identities')
                ->where('id', $readerIdentityId)
                ->first(['binding_id', 'directory_checked_at', 'deprovisioned_at']),
        );

        if ($row === null || $row->deprovisioned_at !== null || ! is_string($row->binding_id)) {
            return;
        }

        /*
         * Null: groups a provider asserted at a sign-in, or an identity from
         * before C-15 that has not signed in since. Either way there is no
         * entry on record to read, and the next sign-in records one.
         */
        if (! is_string($row->directory_checked_at)) {
            return;
        }

        $checkedAt = strtotime($row->directory_checked_at);

        if ($checkedAt !== false && $now - $checkedAt < self::RECHECK_AFTER_SECONDS) {
            return;
        }

        $bindingId = $row->binding_id;

        if (Cache::has(self::unansweredKey($bindingId))) {
            return;
        }

        /*
         * 🛑 `Cache::add` is the latch: it writes only if the key is absent,
         * atomically, so of the requests that find the same reader due at the
         * same moment exactly one asks the directory. The same latch
         * `JwksStore` uses for its refresh floor, for the same race.
         */
        if (! Cache::add(self::attemptKey($readerIdentityId), 1, self::RETRY_AFTER_SECONDS)) {
            return;
        }

        $binding = $this->bindings->byId($bindingId);

        /*
         * 🛑 Only an active `ldap` binding is asked. Any other state confirms
         * nothing, so the groups lapse — §8.12.19's degraded and disabled
         * bindings authenticate nobody, and they vouch for no group either.
         */
        if ($binding === null || $binding->type !== 'ldap' || ! $binding->isUsable()) {
            return;
        }

        $identity = $this->context->acrossAllOrganisations(
            static fn (): ?ReaderIdentity => ReaderIdentity::query()->whereKey($readerIdentityId)->first(),
        );

        if (! $identity instanceof ReaderIdentity) {
            return;
        }

        try {
            $this->authenticator->reconfirm($binding, $identity, $now);
        } catch (LdapRefused $refused) {
            /*
             * 🛑 Not rethrown: see the method note. But an operator's fault is
             * recorded, once per directory per retry window rather than once
             * per reader, because an outage seen by a thousand readers is one
             * fact and the audit chain takes one writer per organisation.
             *
             * A reader's own refusal — no entry on record, after an erasure —
             * is not an incident and records nothing.
             */
            if ($refused->rejection->isOperatorFault()
                && Cache::add(self::unansweredKey($bindingId), 1, self::RETRY_AFTER_SECONDS)) {
                LdapAudit::refused($refused, $binding);
            }
        }
    }

    /** @param string $readerIdentityId raw 16 bytes */
    private static function attemptKey(string $readerIdentityId): string
    {
        return 'ldap:groups:attempt:'.Uuid::toText($readerIdentityId);
    }

    /** @param string $bindingId raw 16 bytes */
    private static function unansweredKey(string $bindingId): string
    {
        return 'ldap:groups:unanswered:'.Uuid::toText($bindingId);
    }
}
