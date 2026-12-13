<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells the OLD address that an account's e-mail address changed.
 *
 * 🛑 RM-66 (S1-04). The address is the account's recovery channel: whoever
 * holds it can reset the password. A change the owner did not make must
 * reach the owner at the address they still read, or the first they hear of
 * it is a locked account.
 */
final class EmailAddressChanged extends Notification
{
    /** @param  string  $newAddress  where the account's mail goes now, told to the address it no longer goes to */
    public function __construct(private readonly string $newAddress) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    /** The mail to the old address, naming the new one. */
    public function toMail(object $notifiable): MailMessage
    {
        $installation = config('app.name');

        return (new MailMessage)
            ->subject((string) __('auth.email_changed.subject', ['installation' => is_string($installation) ? $installation : 'DocUp']))
            ->line((string) __('auth.email_changed.line', ['address' => $this->newAddress]))
            ->line((string) __('auth.email_changed.not_you'));
    }
}
