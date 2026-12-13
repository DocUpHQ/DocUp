<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Listeners;

use App\Auth\SessionStamps;
use Illuminate\Support\Facades\Session;
use Laravel\Fortify\Events\TwoFactorAuthenticationConfirmed;
use Laravel\Fortify\Events\ValidTwoFactorAuthenticationCodeProvided;

/**
 * Records that this session presented a second factor (§8.12.20, C-17).
 *
 * Two events, because there are two moments a person proves possession of
 * the authenticator inside a session: answering Fortify's challenge at
 * sign-in (a TOTP or a recovery code), and typing the code that confirms
 * enrolment. Both put {@see SessionStamps::SECOND_FACTOR_AT} in the session.
 *
 * 🛑 Not on `Login`, deliberately. A password sign-in fires `Login` without a
 * second factor, and so does a session restored from a remember-me cookie.
 * Stamping there would make every session look as if it had used the factor,
 * which is the defect this stamp exists to end. Fortify fires the challenge
 * event before it logs the user in, and the `Login` listener only migrates
 * the session ({@see StampAuthenticatedSession}), so the stamp survives the
 * session regeneration that follows.
 */
final class StampSecondFactor
{
    /** Stamp the session with the moment its holder proved the second factor. */
    public function handle(ValidTwoFactorAuthenticationCodeProvided|TwoFactorAuthenticationConfirmed $event): void
    {
        Session::put(SessionStamps::SECOND_FACTOR_AT, now()->getTimestamp());
    }
}
