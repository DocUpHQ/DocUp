<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Api\Presenter;
use App\Http\Controllers\Api\Concerns\ResolvesApiSubjects;
use App\Http\Controllers\Api\Concerns\ResolvesTokenActor;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use App\Webhooks\Outgoing\OutgoingWebhooks;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * §8.19.4's replay:
 * `POST /api/v3/webhook-endpoints/{endpoint}/deliveries/{delivery}/replay`.
 *
 * 🛑 The refusal for a delivery that has not dead-lettered comes from
 * {@see OutgoingWebhooks::replay()}, not from a check written here, so the
 * CLI and the dashboard cannot replay something the API would refuse. It
 * surfaces as §8.19.1's 422 naming `webhook.delivery_not_replayable`.
 *
 * The 202 is deliberate: the replay is a **new** delivery, queued, and the
 * body returns it so a caller can poll the one it created rather than
 * guessing which row in the log is theirs.
 */
final class WebhookDeliveryReplayController
{
    use ResolvesApiSubjects;
    use ResolvesTokenActor;

    /** @param  OutgoingWebhooks  $webhooks  signs, sends and retries outgoing webhooks (§8.19.4) */
    public function __construct(private readonly OutgoingWebhooks $webhooks) {}

    /** Send a dead-lettered delivery again (§8.19.4). */
    public function __invoke(Request $request, string $endpoint, string $delivery): JsonResponse
    {
        $resolvedEndpoint = $this->locate(WebhookEndpoint::class, $endpoint);

        $resolvedDelivery = $this->locateWithin(
            WebhookDelivery::class,
            $delivery,
            'endpoint_id',
            $resolvedEndpoint->id,
        );

        $replay = $this->webhooks->replay($resolvedDelivery, $this->actor($request));

        // Only a manager reaches this route (`organisation.webhook.manage`).
        return new JsonResponse(['data' => Presenter::webhookDelivery($replay, true)], 202);
    }
}
