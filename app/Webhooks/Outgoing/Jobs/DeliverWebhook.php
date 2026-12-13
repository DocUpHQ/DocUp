<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Webhooks\Outgoing\Jobs;

use App\Auth\OrganisationContext;
use App\Builds\Jobs\RunBuild;
use App\Models\WebhookDelivery;
use App\Support\Uuid;
use App\Webhooks\Outgoing\OutgoingWebhooks;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * One attempt at one §8.19.4 delivery, handed to a worker.
 *
 * 🛑 **The id, not the model**, for the reason {@see RunBuild}
 * gives: a serialised model would carry a snapshot of the row as it was when
 * the event fired, and the gap between enqueue and execution is exactly where
 * the state matters — the delivery may have been claimed by the sweeper, the
 * endpoint may have been disabled, the whole destination may have been
 * deleted. Laravel's `SerializesModels` would re-fetch, but it would re-fetch
 * THROUGH the tenancy scope with no tenant set, which throws, in a worker,
 * where nobody is watching.
 *
 * 🛑 **`tries = 1`.** §8.19.4 asks for "retries, exponential backoff, a
 * dead-letter queue, a delivery log and replay", and all five of those are
 * properties of the delivery row. A queue-level retry would re-run the
 * attempt with no record that it happened — so `attempts` would undercount,
 * the backoff would be the queue's rather than the one §8.19.4 specifies, and
 * a delivery that exhausted the queue's tries would vanish into
 * `failed_jobs` instead of the dead-letter queue an operator can replay from.
 * The same division of labour §8.5.16 asks of the build pipeline.
 */
final class DeliverWebhook implements ShouldQueue
{
    use Queueable;

    /** §8.19.4: the delivery row owns retry, not the queue. */
    public int $tries = 1;

    /**
     * 🛑 **The canonical UUID text, not the raw 16 bytes.** A `BINARY(16)`
     * key is not valid UTF-8, and Laravel `json_encode`s the serialised job
     * payload — so a job carrying one throws `InvalidPayloadException` at
     * dispatch on every driver except `sync`. {@see RunBuild}
     * carries the same note and the same fix; `api-010` in the abuse corpus
     * is the case.
     */
    private readonly string $deliveryId;

    /** @param  string  $deliveryId  the delivery, raw 16 bytes; queued as text */
    public function __construct(string $deliveryId)
    {
        $this->deliveryId = Uuid::toText($deliveryId);
    }

    /** The delivery's raw key. */
    public function deliveryId(): string
    {
        return Uuid::toBytes($this->deliveryId);
    }

    /** Attempt the delivery, unless it has gone or is already settled. */
    public function handle(OutgoingWebhooks $webhooks, OrganisationContext $context): void
    {
        /*
         * The worker has no tenant, so the delivery is found across all
         * organisations — the shape `App\Auth\ApiTokens`,
         * `App\Webhooks\WebhookIngestor` and `RunBuild` all use, because the
         * tenant is a property of the thing being looked up.
         */
        /** @var WebhookDelivery|null $delivery */
        $delivery = $context->acrossAllOrganisations(
            fn (): ?WebhookDelivery => WebhookDelivery::query()->find($this->deliveryId()),
        );

        if (! $delivery instanceof WebhookDelivery) {
            // The endpoint was deleted and took its log with it. Nothing to
            // do, and nothing worth failing a job over.
            return;
        }

        if ($delivery->isTerminal()) {
            // Delivered by a racing worker, or dead-lettered while it waited.
            return;
        }

        $webhooks->attempt($delivery);
    }
}
