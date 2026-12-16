<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Api\Presenter;
use App\Http\Controllers\Api\Concerns\ResolvesApiSubjects;
use App\Http\Controllers\Api\Concerns\ResolvesTokenActor;
use App\Models\Repository;
use App\Webhooks\WebhookProvisioner;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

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

    /** @param  WebhookProvisioner  $provisioner  installs it, or says how */
    public function __construct(private readonly WebhookProvisioner $provisioner) {}

    /**
     * Set up a repository's webhook.
     *
     * 🛑 `secret` is null unless it was made by this request and somebody has
     * to paste it. There is no second way to read it: `new_secret` makes
     * another.
     */
    public function store(Request $request, string $repository): JsonResponse
    {
        $validated = $request->validate(['new_secret' => ['sometimes', 'boolean']]);

        $resolved = $this->locate(Repository::class, $repository);
        $setup = $this->provisioner->provision($resolved, $this->actor($request), (bool) ($validated['new_secret'] ?? false));

        return new JsonResponse([
            'data' => Presenter::webhookSetup($resolved, $setup),
            'secret' => $setup->secret?->reveal(),
        ]);
    }
}
