<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Webhooks\Outgoing;

use App\Notifications\NotificationEvent;
use App\Support\Uuid;

/**
 * The body an outgoing webhook signs, built once and never rebuilt.
 *
 * 🛑 **`occurred_at`, not `sent_at`, and the difference is the whole
 * replay-protection story for this direction.** §8.19.3 gives incoming
 * deliveries a five-minute timestamp window because a provider sends once;
 * §8.19.4 gives outgoing deliveries retries on exponential backoff, so a
 * perfectly legitimate attempt arrives hours after the event. A receiver
 * enforcing a freshness window would therefore reject exactly the retries the
 * requirement exists to make possible.
 *
 * The contract, which the operator documentation states and this comment
 * exists so nobody quietly changes: **a receiver deduplicates on `id` and
 * does not reject on age.** The delivery id is stable across every attempt of
 * one delivery — that is what makes it an idempotency key — and it is inside
 * the signed bytes, so neither it nor the timestamp can be edited in flight.
 *
 * 🛑 **Identifiers, never prose and never a secret.** The body carries UUIDs,
 * slugs and stable failure identifiers (§8.1.11), because it leaves the
 * installation for a URL an operator typed and may be logged at the far end
 * for ever. §8.5.21's scrubber is a safety net for the application's own
 * logs, not a licence to put interesting things in here.
 */
final readonly class NotificationPayload
{
    /**
     * @param  array<string, mixed>  $data  event-specific identifiers
     * @return string the exact bytes that will be signed and stored
     */
    public static function encode(
        NotificationEvent $event,
        string $deliveryId,
        string $organisationId,
        ?string $projectId,
        array $data,
    ): string {
        /*
         * `JSON_UNESCAPED_SLASHES` because a URL in the payload is read by
         * humans in a delivery log, and `JSON_THROW_ON_ERROR` because a body
         * that silently encoded to `false` would be signed, stored and sent
         * as the four bytes of the word "false".
         */
        return json_encode([
            /*
             * Canonical UUID text, not `bin2hex`, because this is the same
             * identifier §8.19.1's API publishes: an operator correlating a
             * delivery body with `GET /api/v3/webhook-endpoints/.../deliveries`
             * must not have to reformat it to match.
             */
            'id' => Uuid::toText($deliveryId),
            'event' => $event->value,
            'occurred_at' => now()->toJSON(),
            'organisation' => Uuid::toText($organisationId),
            'project' => $projectId === null ? null : Uuid::toText($projectId),
            'data' => $data,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }
}
