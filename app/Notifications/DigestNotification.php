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
    /** How many subjects one line names before it counts the rest. */
    private const int NAMED_LIMIT = 5;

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
        $subjects = [];

        foreach ($this->items as $item) {
            $key = $item->event->describe();

            $counts[$key] = ($counts[$key] ?? 0) + 1;

            $subject = self::subjectOf($item);

            if ($subject !== null) {
                $subjects[$key][$subject] = true;
            }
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
            $named = self::named(array_keys($subjects[$description] ?? []));
            $message->line($count.' × '.($named === '' ? $description : rtrim($description, '.').$named.'.'));
        }

        return $message->line('Each of these is in the dashboard, under the project it names.');
    }

    /**
     * What one item is about, from the identifiers it stored: the project,
     * with its version, or the domain. §8.22.5: slugs and hostnames, which the
     * immediate mail names too, never content.
     *
     * 🛑 The digest said "3 × A build failed" and named nothing, while its last
     * line sent the reader to "the project it names" (RM-800, B33-20).
     */
    private static function subjectOf(NotificationDigestItem $item): ?string
    {
        $payload = $item->payload;
        $project = is_string($payload['project'] ?? null) && $payload['project'] !== '' ? $payload['project'] : null;
        $version = is_string($payload['version'] ?? null) && $payload['version'] !== '' ? $payload['version'] : null;

        if ($project !== null) {
            return $version === null ? $project : $project.' '.$version;
        }

        foreach (['domain', 'host'] as $key) {
            if (is_string($payload[$key] ?? null) && $payload[$key] !== '') {
                return $payload[$key];
            }
        }

        return null;
    }

    /**
     * `: a, b and c`, at most five, then `and N more`.
     *
     * @param  list<string>  $subjects
     */
    private static function named(array $subjects): string
    {
        if ($subjects === []) {
            return '';
        }

        sort($subjects);
        $shown = array_slice($subjects, 0, self::NAMED_LIMIT);
        $more = count($subjects) - count($shown);

        return ': '.implode(', ', $shown).($more > 0 ? sprintf(' and %d more', $more) : '');
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return ['cadence' => $this->cadence->value, 'items' => count($this->items)];
    }
}
