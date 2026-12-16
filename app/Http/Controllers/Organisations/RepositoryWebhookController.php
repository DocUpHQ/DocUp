<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Organisations;

use App\Http\Controllers\Organisations\Concerns\AuthorisesRepositories;
use App\Http\Controllers\Organisations\Concerns\ShowsWebhookSetup;
use App\Models\Repository;
use App\Source\Hosting\HostingRefused;
use App\Webhooks\WebhookProvisioner;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Set up a repository's webhook from the dashboard (§8.3.6). */
final class RepositoryWebhookController
{
    use AuthorisesRepositories;
    use ShowsWebhookSetup;

    /** @param  WebhookProvisioner  $provisioner  installs it, or says how */
    public function __construct(private readonly WebhookProvisioner $provisioner) {}

    /** Install the webhook, or show the steps to add it by hand. */
    public function store(Request $request, string $organisationSlug, Repository $repository): RedirectResponse
    {
        [$actor] = $this->authoriseRepositories($request);
        $validated = $request->validate(['new_secret' => ['boolean']]);

        try {
            $setup = $this->provisioner->provision($repository, $actor->id, (bool) ($validated['new_secret'] ?? false));
        } catch (HostingRefused $refused) {
            return back()->withErrors(['webhook' => $refused->userMessage()]);
        }

        return $this->showing($repository, $setup, 'webhook_provisioned');
    }
}
