<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Api\Presenter;
use App\Http\Controllers\Api\Concerns\ResolvesApiSubjects;
use App\Http\Controllers\Api\Concerns\ResolvesTokenActor;
use App\Models\WebhookEndpoint;
use App\Webhooks\Outgoing\Endpoints;
use App\Webhooks\Outgoing\EndpointSecrets;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * `POST /api/v3/webhook-endpoints/{endpoint}/rotate` — §8.19.4's rotating
 * secret.
 *
 * 🛑 A route of its own rather than a field on the update endpoint, for the
 * reason §8.8.5's pointer controls are their own routes: rotating a secret is
 * not a property of the endpoint that happens to be settable, it is an action
 * with a consequence at the far end. A `PATCH` carrying `rotate: true` would
 * make it reachable by a client that meant to change the label.
 *
 * The response carries the new secret once, and
 * `secret_overlap_until` says how long the previous one keeps verifying —
 * which is the whole operational point of the overlap and useless if the
 * operator cannot see the deadline.
 */
final class WebhookEndpointRotationController
{
    use ResolvesApiSubjects;
    use ResolvesTokenActor;

    /** @param  Endpoints  $endpoints  the one write path for outgoing webhook endpoints */
    public function __construct(private readonly Endpoints $endpoints) {}

    /** Rotate an outgoing endpoint's signing secret (§8.19.4). */
    public function __invoke(Request $request, string $endpoint): JsonResponse
    {
        $resolved = $this->locate(WebhookEndpoint::class, $endpoint);

        $secret = $this->endpoints->rotate($resolved, $this->actor($request));

        return new JsonResponse([
            'data' => Presenter::webhookEndpoint($resolved->refresh(), true),
            'secret' => $secret->reveal(),
            'secret_note' => sprintf(
                'Shown once. The previous secret keeps verifying for %d hours.',
                EndpointSecrets::OVERLAP_HOURS,
            ),
        ]);
    }
}
