<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Webhooks;

use App\Models\WebhookIntegration;

/**
 * What {@see WebhookIngestor} produces: either a rejection or an
 * authenticated delivery, carrying its pushes **or** its one pull-request
 * event.
 *
 * 🛑 Never both, and the asymmetry is the provider's, not ours: a delivery
 * describes one push payload or one pull-request payload, never a mixture.
 * Modelling it as two lists would invite a caller to loop over the empty one
 * and conclude nothing happened.
 *
 * 🛑 One type with a nullable rejection rather than an exception, because
 * every outcome here is ordinary. A `ping` is not exceptional, a replay is
 * not exceptional, and a forged signature is the thing the endpoint exists
 * to handle — throwing for any of them would put the normal flow of an
 * unauthenticated endpoint through a catch block, which is how a `finally`
 * ends up auditing the wrong thing.
 */
final readonly class VerifiedDelivery
{
    /** @param list<PushEvent> $events */
    private function __construct(
        public ?WebhookRejection $rejection,
        public ?WebhookIntegration $integration,
        public array $events,
        public ?string $deliveryId,
        public ?string $event,
        public ?PullRequestEvent $pullRequest = null,
        /** The key the delivery ledger recorded it under, to forget it by if acting on it fails (RM-586). */
        public ?string $replayKey = null,
    ) {}

    /**
     * A delivery refused, with what was learned before the refusal.
     *
     * @param  WebhookIntegration|null  $integration  the integration it named; null when none was found
     * @param  string|null  $deliveryId  the provider's delivery identifier; null when absent
     * @param  string|null  $event  the event's name; null when absent
     */
    public static function refused(
        WebhookRejection $rejection,
        ?WebhookIntegration $integration = null,
        ?string $deliveryId = null,
        ?string $event = null,
    ): self {
        return new self($rejection, $integration, [], $deliveryId, $event);
    }

    /** @param list<PushEvent> $events */
    public static function accepted(
        WebhookIntegration $integration,
        array $events,
        ?string $deliveryId,
        ?string $event,
        ?string $replayKey = null,
    ): self {
        return new self(null, $integration, $events, $deliveryId, $event, null, $replayKey);
    }

    /**
     * An accepted pull-request delivery (§8.20.5).
     *
     * Separate from {@see self::accepted()} rather than an extra argument,
     * so that `$events` cannot be populated at the same time by accident.
     */
    public static function acceptedPullRequest(
        WebhookIntegration $integration,
        PullRequestEvent $pullRequest,
        ?string $deliveryId,
        ?string $event,
        ?string $replayKey = null,
    ): self {
        return new self(null, $integration, [], $deliveryId, $event, $pullRequest, $replayKey);
    }

    /** Whether the delivery was accepted. */
    public function wasAccepted(): bool
    {
        return $this->rejection === null;
    }

    /** The HTTP status to answer with; see {@see WebhookRejection::status()}. */
    public function status(): int
    {
        return $this->rejection?->status() ?? 202;
    }
}
