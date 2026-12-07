<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Notifications;

use App\Webhooks\Outgoing\WebhookShape;

/**
 * The body a Slack or Teams incoming webhook expects (§8.18.3).
 *
 * 🛑 Two shapes and one sender. The difference between the providers is the
 * JSON they accept and nothing else — same client, same retry, same
 * dead-letter — so the shape lives here and the delivery stays in §8.19.4's
 * machinery. A provider added later adds a case here and no egress path.
 */
final class ChatHookPayload
{
    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function forShape(WebhookShape $shape, NotificationEvent $event, array $data): array
    {
        $text = self::text($event, $data);

        return match ($shape) {
            WebhookShape::Slack => ['text' => $text],
            /*
             * Teams' `MessageCard` rather than an Adaptive Card: the legacy
             * card is what an Office 365 connector URL accepts, and an
             * Adaptive Card posted to one is a 400 that reads like a network
             * fault. The `@` keys are the schema's, not a typo.
             */
            WebhookShape::Teams => [
                '@type' => 'MessageCard',
                '@context' => 'https://schema.org/extensions',
                'summary' => $event->describe(),
                'text' => $text,
            ],
            /*
             * 🛑 Reached only if an endpoint's shape says `docup` and the
             * caller asked for a card anyway, which {@see
             * \App\Webhooks\Outgoing\OutgoingWebhooks} does not. Kept as a
             * body rather than an exception because a notification that
             * throws on the delivery path is a notification nobody gets, and
             * §8.18.5's complaint is silent failure.
             */
            WebhookShape::Docup => ['text' => $text],
        };
    }

    /**
     * One line, built from identifiers.
     *
     * 🛑 §8.22.5's rule holds here too even though a chat room is not an audit
     * log: the operator chose the destination, but a failure message carrying
     * a commit subject or a path would publish repository content into a chat
     * workspace with its own retention and its own membership.
     *
     * @param  array<string, mixed>  $data
     */
    private static function text(NotificationEvent $event, array $data): string
    {
        $parts = [];

        foreach (['project', 'version', 'domain', 'failure_identifier'] as $key) {
            $value = $data[$key] ?? null;

            if (is_string($value) && $value !== '') {
                $parts[] = $key.': '.$value;
            }
        }

        return $parts === []
            ? $event->describe()
            : $event->describe().' — '.implode(', ', $parts);
    }
}
