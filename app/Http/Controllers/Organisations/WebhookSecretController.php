<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Organisations;

use App\Http\Controllers\Organisations\Concerns\ManagesWebhooks;
use App\Webhooks\Outgoing\Endpoints;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Rotates an endpoint's signing secret from the dashboard (§8.19.4; RM-320).
 *
 * {@see Endpoints::rotate()} keeps the old secret valid for its overlap, so a
 * receiver can be moved to the new one without missing a delivery.
 */
final class WebhookSecretController
{
    use ManagesWebhooks;

    /** @param  Endpoints  $endpoints  rotates the signing secret (§8.19.4) */
    public function __construct(private readonly Endpoints $endpoints) {}

    /**
     * Issues a new secret and shows it once.
     *
     * @throws HttpException 404 without `organisation.webhook.manage`, or for an endpoint not here
     */
    public function __invoke(Request $request, string $organisationSlug, string $endpoint): RedirectResponse
    {
        [$user, $organisation] = $this->webhooksHolder($request);
        $found = $this->endpoint($endpoint);

        $secret = $this->endpoints->rotate($found, $user->id);

        return $this->issued((string) $organisation->slug, $found, $secret->reveal(), 'rotated');
    }
}
