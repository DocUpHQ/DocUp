<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Commands;

use App\Auth\Providers\Oidc\OidcExchange;
use App\Auth\Providers\ReaderCredentials;
use App\Auth\Providers\Saml\SamlExchange;
use App\Auth\Providers\TestLogins\PendingTestLogins;
use App\OAuth\AssertionReplays;
use App\OAuth\AuthorizationCodes;
use App\OAuth\MetadataDocuments;
use App\OAuth\PendingAuthorizations;
use App\Readers\Grants\GrantKeys;
use App\Readers\PasswordReaders;
use App\Readers\ReaderHandoff;
use App\Readers\ReaderSessions;
use App\Retention\Retention;
use App\Retention\RetentionClass;
use Illuminate\Console\Command;

/**
 * `docup:readers:maintain` — the three housekeeping jobs §12.4 and §8.12.11
 * imply but no request can do.
 *
 * 🛑 One command rather than three, because they are one operational fact:
 * nothing about the reader session machinery stays correct without something
 * running on a clock, and three schedule entries are three things to forget to
 * configure. The §8.5.3 scheduler already runs, so this costs one line in
 * `routes/console.php`.
 *
 * What it does and why each one has to be scheduled:
 *
 * - **Expired sessions**, deleted. §12.4's absolute ceiling is enforced on
 *   every use, so an expired row authorises nothing — but `docs_sessions` holds
 *   one row per reader per project per domain, and §8.12.15's session inventory
 *   is a security surface an operator has to be able to read.
 * - **Spent handoff codes**, deleted. One row per sign-in, dead after thirty
 *   seconds, and no fact §8.22's chain does not already hold.
 * - **Long-expired reader credentials**, deleted. §8.12.16's share
 *   links and reader tokens are refused the moment they expire — the check is
 *   on the request that presents them — so this is retention, not
 *   authorisation. The thirty-day delay before deletion is deliberate: an
 *   operator asked "who had access to this and when did it lapse" needs the row
 *   to answer, and §8.22's chain holds the issue and the revoke but not the
 *   scope.
 * - 🛑 **Abandoned provider exchanges**, deleted. An `oidc` or
 *   `saml` login writes one row before the reader leaves for the identity
 *   provider, and a reader who closes the tab leaves it behind — so the two
 *   tables grow by one row per *abandoned* login and never shrink.
 *
 *   🛑 This is retention and **not** authorisation: both `consume()` methods
 *   check the expiry inside the latch, so an unswept row authorises nothing.
 *   A sweep nobody schedules goes unnoticed for that very reason — the kind
 *   of omission that surfaces as a table an operator finds two years later.
 * - **Abandoned agent sign-ins** (§8.24.8), deleted, for the same reason: a
 *   reader who closes the tab on an agent's sign-in page leaves its request
 *   behind. Its ten-minute expiry is enforced on every use.
 * - 🛑 **The key rotation advanced.** This is the one that matters: {@see KeyState}
 *   has four states and three of the transitions are time-based, so a key sits
 *   in `retiring` forever on an installation where nobody runs a command. The
 *   state machine's final state is only reachable from a clock.
 */
final class ReaderMaintenanceCommand extends Command
{
    protected $signature = 'docup:readers:maintain
        {--no-rotate : Sweep expired rows but leave the signing keys alone}';

    protected $description = 'Sweep expired reader sessions and handoff codes, and advance the grant key rotation';

    /** Sweep expired reader sessions and handoff codes, and advance the grant key rotation. */
    public function handle(
        ReaderSessions $sessions,
        ReaderHandoff $handoff,
        GrantKeys $keys,
        ReaderCredentials $credentials,
        OidcExchange $oidc,
        SamlExchange $saml,
        PendingAuthorizations $agents,
        AuthorizationCodes $codes,
        MetadataDocuments $applications,
        AssertionReplays $assertions,
        Retention $retention,
    ): int {
        $this->line('sessions_swept='.$sessions->sweep());
        $this->line('handoff_codes_swept='.$handoff->sweep());
        // RM-494: the identities shared-password sign-ins leave, once nothing names them.
        $this->line('password_identities_swept='.app(PasswordReaders::class)->sweep());

        /*
         * 🛑 Here rather than in its own scheduled job, for the reason this
         * command exists at all: the housekeeping the reader machinery needs is
         * one operational fact, and a second schedule entry is a second thing
         * to forget to configure. §8.12.16's expiry is enforced on the request
         * that presents a credential, so nothing here authorises or refuses.
         */
        $this->line('credentials_swept='.$credentials->sweep());

        /*
         * 🛑 One row per abandoned login, in each of two tables. Both sweeps
         * keep rows for an hour past expiry rather than deleting on the stroke:
         * a refusal an operator is investigating should still have the row it
         * was judged against, and §8.22's chain names the binding but not the
         * domain or the project the exchange carried.
         */
        $this->line('oidc_requests_swept='.$oidc->sweep());
        $this->line('saml_requests_swept='.$saml->sweep());
        $this->line('test_logins_swept='.app(PendingTestLogins::class)->sweep());

        /*
         * §8.24.8: an agent's sign-in abandoned before consent, for the same
         * reason and on the same hour's delay. Spent and expired rows alike:
         * the audit chain already holds each code that was issued.
         */
        $this->line('agent_sign_ins_swept='.$agents->sweep((int) $retention->figure(RetentionClass::OAuthPending)));
        $this->line('agent_codes_swept='.$codes->sweep((int) $retention->figure(RetentionClass::OAuthCodes)));
        $this->line('agent_assertions_swept='.$assertions->sweep());
        $this->line('agent_applications_swept='.$applications->sweep());

        if ($this->option('no-rotate')) {
            return self::SUCCESS;
        }

        /*
         * 🛑 **Retirement only, not promotion.** `rotate()` advances the state
         * machine by one step, and a scheduled call would therefore promote a
         * pending key — turning key rotation into something that happens on its
         * own, nightly, whether or not an operator meant it.
         *
         * That is the wrong default for the installation's most important
         * keypair: §8.12.11's grant mints read access to every private project,
         * and a rotation is a moment when a stale JWKS cache at the edge
         * becomes an outage. So the schedule retires what has served its window
         * — the half that is pure housekeeping and that nothing else can do —
         * and promotion stays an operator's `docup:readers:rotate`.
         */
        $retired = $keys->retireExpired();

        $this->line('keys_retired='.$retired);

        return self::SUCCESS;
    }
}
