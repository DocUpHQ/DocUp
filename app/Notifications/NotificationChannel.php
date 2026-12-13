<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Notifications;

use App\Models\WebhookEndpoint;

/**
 * §8.18.3's channels, as the one list the application agrees on.
 *
 * > "Channels MUST include email, signed outgoing webhook, incoming-webhook
 * > integrations (Slack, Teams) and a `log` driver when no SMTP is configured."
 *
 * 🛑 An enum rather than a set of strings, and an `enum` column rather than a
 * varchar, because a stored channel with no transport is a notification that
 * goes nowhere silently — which is §8.18.5's complaint one layer in. The
 * subscription table cannot hold a channel this enum does not define, and
 * every case has a transport because {@see Notifications}' `send()` matches on
 * it with no `default` arm: Larastan, which CI runs over `app/` at level 8,
 * fails on a case that match does not handle (checked by planting one,
 * RM-264).
 */
enum NotificationChannel: string
{
    /** §8.18.2's build-failure email, and everything else by default. */
    case Mail = 'mail';

    /**
     * §8.19.4's outgoing webhook — and §8.18.3's "incoming-webhook
     * integrations (Slack, Teams)", which are the same channel with a
     * different body.
     *
     * 🛑 **One channel and not three, and the shape lives on the endpoint.**
     * §8.18.3 lists the signed webhook and the chat integrations separately
     * because they read differently to an operator, but they are one thing to
     * this application: a destination URL that needs the hardened egress
     * client, a retry schedule, a dead-letter queue, a delivery log and a
     * replay. A second channel with its own URL column would be a second
     * egress path, and a user-supplied chat URL is §14's SSRF surface — so
     * the forgotten path is the dangerous one. The body shape is
     * {@see WebhookEndpoint}'s `shape` column; see
     * {@see ChatHookPayload}.
     *
     * The endpoint row **is** the subscription for this channel, which is why
     * {@see Notifications::dispatch()} queues it unconditionally: an
     * integration has no mailbox to bounce and no preference centre to visit.
     */
    case Webhook = 'webhook';

    /**
     * §8.18.3's `log` driver, "when no SMTP is configured".
     *
     * 🛑 A real channel, not a placeholder. An installation with no mail still
     * has to be able to see that a build failed, and a notification dropped
     * because nothing was configured is the silent failure §8.18.5 exists to
     * prevent.
     */
    case Log = 'log';

    /** @return list<string> */
    public static function identifiers(): array
    {
        return array_map(static fn (self $channel): string => $channel->value, self::cases());
    }
}
