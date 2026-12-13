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
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Auth\Events\PasswordResetLinkSent;
use Laravel\Fortify\Events\RecoveryCodesGenerated;
use Laravel\Fortify\Events\TwoFactorAuthenticationConfirmed;
use Laravel\Fortify\Events\TwoFactorAuthenticationDisabled;
use Laravel\Fortify\Events\TwoFactorAuthenticationEnabled;

/**
 * Records the account changes that Laravel and Fortify make, not DocUp (§8.22.4).
 *
 * Signing in and out, sending a reset link and the two-factor lifecycle all
 * run in vendor code. That code fires an event after it makes the change,
 * and only if it made one, so listening for the event is how DocUp hears
 * about each change.
 *
 * The two-factor events fire inside the transaction that the
 * `App\Auth\TwoFactor` actions open, so each audit row commits with its
 * change, as §8.22.4 requires. The other three events have no DocUp row to
 * share a transaction with:
 * - a session lives in the session store;
 * - Laravel's password broker writes the reset token before it fires its event.
 * Their audit row comes after the change, and cannot roll it back.
 *
 * A sign-out names no actor. The person, the session-lifetime policy
 * (`App\Http\Middleware\EnforceSessionLifetime`) and an expired remember-me
 * cookie all end a session the same way, and the event does not say which.
 *
 * 🛑 This listener is synchronous on purpose. A queued listener would run
 * after the request, outside every transaction, and a failure would lose the
 * event without telling anyone.
 */
final class RecordAccountEvent
{
    /**
     * Record the event against the account it concerns.
     *
     * @throws AuditKeyMissing when DOCUP_AUDIT_KEY is not configured
     * @throws ChainLockUnavailable when the chain lock cannot be taken
     */
    public function handle(
        Login|Logout|PasswordResetLinkSent|TwoFactorAuthenticationEnabled|TwoFactorAuthenticationConfirmed|TwoFactorAuthenticationDisabled|RecoveryCodesGenerated $event,
    ): void {
        $user = $event->user;

        // Only a dashboard account has a users row to name as the subject.
        if (! $user instanceof User) {
            return;
        }

        // A reset link is asked for by someone who is not signed in, so the
        // event names no actor; the account is the subject.
        [$action, $actorType] = match (true) {
            $event instanceof Login => ['user.signed_in', ActorType::User],
            $event instanceof Logout => ['user.signed_out', ActorType::System],
            $event instanceof PasswordResetLinkSent => ['user.password.reset_link_sent', ActorType::System],
            $event instanceof TwoFactorAuthenticationEnabled => ['user.two_factor.enabled', ActorType::User],
            $event instanceof TwoFactorAuthenticationConfirmed => ['user.two_factor.confirmed', ActorType::User],
            $event instanceof TwoFactorAuthenticationDisabled => ['user.two_factor.disabled', ActorType::User],
            default => ['user.two_factor.recovery_codes_regenerated', ActorType::User],
        };

        Audit::record(
            action: $action,
            actorType: $actorType,
            actorId: $actorType === ActorType::User ? $user->id : null,
            subjectType: 'user',
            subjectId: $user->id,
        );
    }
}
