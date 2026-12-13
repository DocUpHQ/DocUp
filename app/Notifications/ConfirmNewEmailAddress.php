<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Notifications;

use App\Auth\EmailChanges;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * The link that proves a new e-mail address answers (RM-66). See
 * {@see EmailChanges}.
 */
final class ConfirmNewEmailAddress extends Notification
{
    /** @param  string  $url  the signed link that confirms the new address */
    public function __construct(private readonly string $url) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    /** The mail carrying the confirmation link. */
    public function toMail(object $notifiable): MailMessage
    {
        $installation = config('app.name');

        return (new MailMessage)
            ->subject((string) __('auth.email_change.subject', ['installation' => is_string($installation) ? $installation : 'DocUp']))
            ->line((string) __('auth.email_change.line'))
            ->action((string) __('auth.email_change.action'), $this->url)
            ->line((string) __('auth.email_change.expires', ['minutes' => EmailChanges::MINUTES]));
    }

    /** For the tests, which follow the link as the person would. */
    public function url(): string
    {
        return $this->url;
    }
}
