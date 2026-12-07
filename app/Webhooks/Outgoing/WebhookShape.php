<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Webhooks\Outgoing;

use App\Egress\HardenedEgressClient;

/**
 * The body an endpoint receives (§8.18.3, §8.19.4).
 *
 * 🛑 **A property of the destination, not a channel of its own.** §8.18.3 names
 * "signed outgoing webhook" and "incoming-webhook integrations (Slack, Teams)"
 * as separate channels, and they read that way to an operator. They are one
 * thing here: a URL that needs {@see HardenedEgressClient}, a
 * retry schedule, a dead-letter queue, a delivery log and a replay — all of
 * which `webhook_endpoints` and `webhook_deliveries` already carry. A second
 * channel with its own URL column would have been a second egress path with
 * none of it, and a user-supplied chat URL is §14's SSRF surface, so the
 * forgotten path is the dangerous one.
 *
 * 🛑 The shape changes the **bytes**, never the transport: the signature header
 * is emitted for all three. A chat host ignores it, and an endpoint that
 * silently stopped being signed because somebody changed its shape is the
 * failure this note exists to prevent.
 */
enum WebhookShape: string
{
    /** §8.19.4's own signed envelope — {@see NotificationPayload}. */
    case Docup = 'docup';

    /** Slack's incoming webhook: `{"text": "..."}`. */
    case Slack = 'slack';

    /** Teams' Office 365 connector: a legacy `MessageCard`. */
    case Teams = 'teams';

    /**
     * Whether this shape is a third party's rather than ours.
     *
     * Used to decide the body, and to refuse the §8.19.4 replay-of-a-chat-card
     * claim that the envelope's `delivery_id` is inside the signed bytes:
     * it is not, because a chat card has nowhere to put it.
     */
    public function isChatHook(): bool
    {
        return $this !== self::Docup;
    }

    /** @return list<string> */
    public static function identifiers(): array
    {
        return array_map(static fn (self $shape): string => $shape->value, self::cases());
    }
}
