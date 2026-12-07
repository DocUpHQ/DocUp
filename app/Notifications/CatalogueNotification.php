<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Notifications;

use App\Builds\FailureCatalogue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * The message a §8.18.1 event gets when nothing bespoke exists for it.
 *
 * 🛑 **A floor, not a replacement.** Five events have their own notification
 * class because their prose matters — {@see BuildFailed} quotes
 * {@see FailureCatalogue} so the email and the dashboard say the
 * same sentence (§8.5.15), {@see DomainFailing} carries the TXT record and the
 * deadline. The other twelve had nothing, and an event in a catalogue with no
 * message is a subscription an operator can tick that then delivers silence.
 * So this exists to make "subscribed" mean "told", and
 * {@see Notifications::send()} reaches for it only when the producer passed no
 * message of its own.
 *
 * 🛑 **Identifiers and codes, never prose from the subject's data** (§8.22.5).
 * The body is the event's own sentence plus the identifiers the producer
 * passed. A generic message that interpolated whatever it was handed would be
 * the one place repository content, a commit subject or a path could reach a
 * mailbox nobody audits — and it would do it for every event at once.
 */
final class CatalogueNotification extends Notification
{
    /**
     * Keys worth naming in a body, in the order a reader wants them.
     *
     * A declared list rather than everything in `$data`, because a producer
     * adding a key for a webhook receiver must not thereby change what an
     * email says — and §8.22.5's rule is easier to hold to when the set is
     * written down than when it is "whatever was passed".
     *
     * @var list<string>
     */
    private const array NAMED = [
        'project', 'version', 'domain', 'host', 'identifier',
        'failure_identifier', 'quota', 'limit', 'count', 'actor',
    ];

    /** @param array<string, mixed> $data */
    public function __construct(
        private readonly NotificationEvent $event,
        private readonly array $data = [],
        private readonly ?string $projectId = null,
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $message = (new MailMessage)
            ->subject('['.$this->event->value.'] '.$this->event->describe())
            ->greeting($this->event->describe());

        foreach (self::NAMED as $key) {
            $value = $this->data[$key] ?? null;

            if (is_string($value) && $value !== '') {
                $message->line($key.': '.$value);

                continue;
            }

            if (is_int($value)) {
                $message->line($key.': '.$value);
            }
        }

        return $message->line('Event: '.$this->event->value);
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return [
            'event' => $this->event->value,
            'project' => $this->projectId === null ? null : bin2hex($this->projectId),
        ];
    }
}
