<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Listeners;

use App\Audit\ActorType;
use App\Audit\Audit;
use App\Audit\Exceptions\AuditKeyMissing;
use App\Audit\Exceptions\ChainLockUnavailable;
use App\Models\User;
use App\Support\LimiterAddress;
use Illuminate\Auth\Events\Failed;
use Illuminate\Support\Facades\Cache;
use Laravel\Fortify\Events\TwoFactorAuthenticationFailed;

/**
 * 🛑 A failed dashboard sign-in, recorded (RM-708, §8.22.4, ASVS V16.3.1).
 *
 * The ASVS matrix said both outcomes of a sign-in are audited, and only
 * success was: a password tried against an account, or a wrong code at the
 * second step, left no record an owner could find.
 *
 * Recorded against the account, with the factor that failed. An address no
 * account has is not recorded: there is no subject to name, and the per-address
 * limiter and its log already cover a sweep of guesses.
 *
 * 🛑 At most one row per account, address and factor a minute. The writer is
 * unauthenticated by definition, and an unbounded row per attempt would let
 * anyone lengthen the audit chain as fast as they could post a form.
 */
final class RecordFailedSignIn
{
    /** How long one recorded failure covers the next ones from the same place. */
    public const int WINDOW_SECONDS = 60;

    /**
     * Record the failure against the account it was aimed at.
     *
     * @throws AuditKeyMissing when DOCUP_AUDIT_KEY is not configured
     * @throws ChainLockUnavailable when the chain lock cannot be taken
     */
    public function handle(Failed|TwoFactorAuthenticationFailed $event): void
    {
        $user = $event->user;

        if (! $user instanceof User) {
            return;
        }

        $factor = $event instanceof Failed ? 'password' : 'second_factor';
        $address = LimiterAddress::of(request()->ip());
        $key = 'audit-sign-in-failed|'.hash('sha256', $user->id.'|'.$address.'|'.$factor);

        // `add` is set-if-absent: the first failure in the window writes, the rest do not.
        if (! Cache::add($key, true, self::WINDOW_SECONDS)) {
            return;
        }

        Audit::record(
            action: 'user.sign_in_failed',
            actorType: ActorType::System,
            subjectType: 'user',
            subjectId: $user->id,
            payload: ['factor' => $factor],
        );
    }
}
