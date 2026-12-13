<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Notifications;

use App\Models\NotificationDigestItem;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * §8.18.4's digest: one email for everything held since the last one.
 *
 * 🛑 **Rendered from the stored facts, not from stored prose.** A digest table
 * holding rendered sentences would be a table of text written by whichever
 * release was deployed when each event happened, and a wording fix would then
 * only apply to events that had not happened yet. The items carry identifiers
 * and codes (§8.22.5) and the sentence comes from
 * {@see NotificationEvent::describe()} at send time, so the digest and the
 * immediate mail say the same thing about the same event.
 */
final class DigestNotification extends Notification
{
    /**
     * @param  list<NotificationDigestItem>  $items  already filtered to one recipient
     */
    public function __construct(
        private readonly DigestCadence $cadence,
        private readonly array $items,
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    /** The digest, rendered from the stored facts. */
    public function toMail(object $notifiable): MailMessage
    {
        $counts = [];

        /*
         * Counted by the catalogue's own sentence, which is why the row stores
         * the identifier and not the sentence: §8.18.1's identifiers are a
         * published contract and the wording is not, so a wording fix reaches
         * the digest of an event that already happened.
         */
        foreach ($this->items as $item) {
            $key = $item->event->describe();

            $counts[$key] = ($counts[$key] ?? 0) + 1;
        }

        $message = (new MailMessage)
            ->subject(sprintf(
                '[DocUp] Your %s summary — %d event%s',
                $this->cadence->value,
                count($this->items),
                count($this->items) === 1 ? '' : 's',
            ))
            ->greeting(sprintf(
                'Since the last %s summary, %d thing%s happened.',
                $this->cadence->value,
                count($this->items),
                count($this->items) === 1 ? '' : 's',
            ));

        foreach ($counts as $description => $count) {
            $message->line($count.' × '.$description);
        }

        return $message->line('Each of these is in the dashboard, under the project it names.');
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return ['cadence' => $this->cadence->value, 'items' => count($this->items)];
    }
}
