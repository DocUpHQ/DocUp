<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Api\Presenter;
use App\Auth\Capability;
use App\Http\Controllers\Api\Concerns\ResolvesApiSubjects;
use App\Http\Controllers\Api\Concerns\ResolvesTokenActor;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * §8.19.4's delivery log: `GET /api/v3/webhook-endpoints/{endpoint}/deliveries`.
 *
 * 🛑 **Scoped to one endpoint, with the ownership check in
 * {@see ResolvesApiSubjects::locateWithin()}**, not in a `where` clause
 * written here. A delivery belonging to another endpoint is still in the
 * caller's tenant, so §8.2.1's global scope does not refuse it — which makes
 * the endpoint identifier the authorisation unless something compares the
 * two. That comparison is in one place for every resource in this API.
 */
final class WebhookDeliveryController
{
    use ResolvesApiSubjects;
    use ResolvesTokenActor;

    /**
     * 🛑 Newest first, and capped. A busy endpoint's log is unbounded until
     * §20.3's retention sweep reaches it, so an uncapped collection endpoint
     * would be an operator's debugging session turning into a thirty-day
     * JSON document — with the event bodies in it.
     */
    private const PAGE = 50;

    /** An outgoing endpoint's deliveries (§8.19.4). */
    public function index(Request $request, string $endpoint): JsonResponse
    {
        $resolved = $this->locate(WebhookEndpoint::class, $endpoint);

        $query = WebhookDelivery::query()
            ->where('endpoint_id', $resolved->id)
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        $state = $request->query('state');

        /*
         * The one filter worth having: §8.19.4's dead-letter queue is a state
         * on this table, so `?state=dead` IS "show me the dead-letter queue"
         * and an operator should not have to page through the delivered ones
         * to find it.
         */
        if (is_string($state) && in_array($state, ['pending', 'delivering', 'delivered', 'dead'], true)) {
            $query->where('state', $state);
        }

        $withBody = $this->tokenMay($request, Capability::OrganisationWebhookManage);

        /** @var list<WebhookDelivery> $deliveries */
        $deliveries = array_values($query->limit(self::PAGE)->get()->all());

        return new JsonResponse([
            'data' => array_map(
                fn (WebhookDelivery $delivery): array => Presenter::webhookDelivery($delivery, $withBody),
                $deliveries,
            ),
            'limit' => self::PAGE,
        ]);
    }

    /** One of an outgoing endpoint's deliveries (§8.19.4). */
    public function show(Request $request, string $endpoint, string $delivery): JsonResponse
    {
        $resolved = $this->locate(WebhookEndpoint::class, $endpoint);

        return new JsonResponse([
            'data' => Presenter::webhookDelivery(
                $this->locateWithin(WebhookDelivery::class, $delivery, 'endpoint_id', $resolved->id),
                $this->tokenMay($request, Capability::OrganisationWebhookManage),
            ),
        ]);
    }
}
