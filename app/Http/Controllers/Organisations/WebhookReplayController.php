<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Organisations;

use App\Http\Controllers\Organisations\Concerns\ManagesWebhooks;
use App\Models\WebhookDelivery;
use App\Projects\RefusalWording;
use App\Webhooks\Outgoing\EndpointRefused;
use App\Webhooks\Outgoing\OutgoingWebhooks;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Sends a delivery that gave up again, from the dashboard (§8.19.4; RM-320).
 *
 * 🛑 A manager's act, not a reader's: a replay sends a body to a third
 * party, which is the same act as registering the destination.
 */
final class WebhookReplayController
{
    use ManagesWebhooks;

    /** @param  OutgoingWebhooks  $webhooks  queues the replay (§8.19.4) */
    public function __construct(private readonly OutgoingWebhooks $webhooks) {}

    /**
     * Queues the replay; only a delivery that gave up may be replayed.
     *
     * @throws HttpException 404 without `organisation.webhook.manage`, or for a delivery not of this endpoint
     */
    public function __invoke(Request $request, string $organisationSlug, string $endpoint, string $delivery): RedirectResponse
    {
        [$user] = $this->webhooksHolder($request);
        $found = $this->endpoint($endpoint);

        $replayed = $delivery === '' ? null : (new WebhookDelivery)->resolveRouteBinding($delivery);
        abort_unless($replayed instanceof WebhookDelivery && $replayed->endpoint_id === $found->id, 404);

        try {
            $this->webhooks->replay($replayed, $user->id);
        } catch (EndpointRefused $refused) {
            return back()->withErrors(['webhook' => RefusalWording::webhook($refused->identifier())]);
        }

        return back()->with('status', 'replayed');
    }
}
