<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Listeners;

use App\Models\User;
use App\Notifications\NotificationEvent;
use App\Notifications\Notifications;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Support\Facades\DB;
use Laravel\Fortify\Events\TwoFactorAuthenticationConfirmed;

/**
 * Tells a person that their password was reset or their two-step sign-in was
 * turned on (§8.18.1, RM-192).
 *
 * 🛑 Both are how an account is taken over as well as how it is recovered. The
 * holder of the mailbox is the one who can tell which it was, so the notice
 * goes to them and to nobody else.
 *
 * The reset notice follows the link that Fortify mailed; it says that the link
 * was used.
 */
final class TellAccountHolder
{
    /** @param  Notifications  $notifications  the one sender of catalogue events */
    public function __construct(private readonly Notifications $notifications) {}

    /**
     * Send the notice once the change has committed: the two-factor event
     * fires inside the transaction that records it, and a notice of a change
     * that then rolled back would be a false alarm.
     */
    public function handle(PasswordReset|TwoFactorAuthenticationConfirmed $event): void
    {
        $user = $event->user;

        if (! $user instanceof User) {
            return;
        }

        $notice = $event instanceof PasswordReset
            ? NotificationEvent::PasswordReset
            : NotificationEvent::MfaEnrolled;

        DB::afterCommit(fn () => $this->notifications->tellSubject($notice, $user->email));
    }
}
