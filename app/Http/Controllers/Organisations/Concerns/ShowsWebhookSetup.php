<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Organisations\Concerns;

use App\Models\Repository;
use App\Source\Hosting\HostingRefused;
use App\Webhooks\WebhookSetup;
use Illuminate\Http\RedirectResponse;

/**
 * Carry the outcome of a webhook set-up to the page (§8.3.6).
 *
 * 🛑 The secret is flashed: it is there for the one page view that follows and
 * then gone, as a share link's is.
 */
trait ShowsWebhookSetup
{
    /** Back to the page, with the steps to take when there are any. */
    private function showing(Repository $repository, ?WebhookSetup $setup, string $status): RedirectResponse
    {
        if ($setup === null || $setup->refusal === null) {
            return back()->with('status', $status);
        }

        return back()->with('repositories.webhook', [
            'repository' => $repository->normalised_url,
            // RM-822: which repository the steps are for, and whether they offer GitLab's signing token.
            'id' => $repository->uuid,
            'provider' => $repository->provider->value,
            'state' => $setup->state,
            'reason' => (new HostingRefused($setup->refusal))->userMessage(),
            'url' => $setup->address,
            'events' => $setup->events,
            'content_type' => WebhookSetup::CONTENT_TYPE,
            'secret' => $setup->secret?->reveal(),
        ]);
    }
}
