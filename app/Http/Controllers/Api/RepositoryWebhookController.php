<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Api\Presenter;
use App\Http\Controllers\Api\Concerns\ResolvesApiSubjects;
use App\Http\Controllers\Api\Concerns\ResolvesTokenActor;
use App\Models\Repository;
use App\Source\Provider;
use App\Webhooks\IntegrationSecrets;
use App\Webhooks\SignatureScheme;
use App\Webhooks\WebhookProvisioner;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * `POST /api/v3/repositories/{repository}/webhook`: set up the webhook a push
 * arrives through (§8.3.6).
 *
 * Safe to repeat. It answers 200 whether or not the provider let DocUp install
 * the webhook, because both are outcomes a script has to read: `state` says
 * which, and `manual_required` comes with everything needed to add it by hand.
 */
final class RepositoryWebhookController
{
    use ResolvesApiSubjects;
    use ResolvesTokenActor;

    /**
     * @param  WebhookProvisioner  $provisioner  installs it, or says how
     * @param  IntegrationSecrets  $secrets  stores a signing token the provider issued
     */
    public function __construct(
        private readonly WebhookProvisioner $provisioner,
        private readonly IntegrationSecrets $secrets,
    ) {}

    /**
     * Set up a repository's webhook.
     *
     * 🛑 `secret` is null unless it was made by this request and somebody has
     * to paste it. There is no second way to read it: `new_secret` makes
     * another.
     *
     * @throws ValidationException when a signing token is given for a repository that is not GitLab's, or is not one
     */
    public function store(Request $request, string $repository): JsonResponse
    {
        $validated = $request->validate([
            'new_secret' => ['sometimes', 'boolean'],
            'signing_token' => ['sometimes', 'string', 'max:256'],
        ]);

        $resolved = $this->locate(Repository::class, $repository);

        /*
         * 🛑 GitLab's signed webhooks (RM-590, §13.1). Nothing could switch
         * them on, so every GitLab hook used the legacy token, which signs
         * neither the body nor the delivery id: one captured delivery let its
         * holder forge any push. The token GitLab issues is stored as the
         * integration's secret, under the Standard Webhooks scheme.
         */
        if (isset($validated['signing_token'])) {
            $token = (string) $validated['signing_token'];

            if ($resolved->provider !== Provider::GitLab || SignatureScheme::standardWebhooksKey($token) === null) {
                throw ValidationException::withMessages(['signing_token' => 'A GitLab signing token, `whsec_` and base64, for a GitLab repository.']);
            }

            $this->secrets->provision($resolved, SignatureScheme::StandardWebhooks, $this->actor($request), $token);
        }

        $setup = $this->provisioner->provision($resolved, $this->actor($request), (bool) ($validated['new_secret'] ?? false));

        return new JsonResponse([
            'data' => Presenter::webhookSetup($resolved, $setup),
            'secret' => $setup->secret?->reveal(),
        ]);
    }
}
