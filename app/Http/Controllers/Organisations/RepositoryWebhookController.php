<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Organisations;

use App\Http\Controllers\Organisations\Concerns\AuthorisesRepositories;
use App\Http\Controllers\Organisations\Concerns\ShowsWebhookSetup;
use App\Models\Repository;
use App\Source\Hosting\HostingRefused;
use App\Source\Provider;
use App\Webhooks\IntegrationSecrets;
use App\Webhooks\SignatureScheme;
use App\Webhooks\WebhookProvisioner;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Set up a repository's webhook from the dashboard (§8.3.6). */
final class RepositoryWebhookController
{
    use AuthorisesRepositories;
    use ShowsWebhookSetup;

    /**
     * @param  WebhookProvisioner  $provisioner  installs it, or says how
     * @param  IntegrationSecrets  $secrets  where GitLab's signing token is kept, as the API keeps it
     */
    public function __construct(
        private readonly WebhookProvisioner $provisioner,
        private readonly IntegrationSecrets $secrets,
    ) {}

    /**
     * Install the webhook, or show the steps to add it by hand; or, for
     * GitLab, take the signing token its webhook was given.
     */
    public function store(Request $request, string $organisationSlug, Repository $repository): RedirectResponse
    {
        [$actor] = $this->authoriseRepositories($request);
        $validated = $request->validate([
            'new_secret' => ['boolean'],
            'signing_token' => ['sometimes', 'string', 'max:256'],
        ]);

        /*
         * 🛑 GitLab's signed webhooks (RM-822, §13.1), as the API takes them
         * (RM-590): GitLab's legacy secret token signs neither the body nor
         * the delivery id, so one captured delivery let its holder forge any
         * push. The token is stored as the integration's secret under the
         * Standard Webhooks scheme, by the API's own writer.
         */
        $signing = isset($validated['signing_token']) ? trim((string) $validated['signing_token']) : null;

        if ($signing !== null) {
            if ($repository->provider !== Provider::GitLab || SignatureScheme::standardWebhooksKey($signing) === null) {
                return back()->withErrors(['signing_token' => (string) __('dashboard.repositories.signing_token_refused')]);
            }

            $this->secrets->provision($repository, SignatureScheme::StandardWebhooks, $actor->id, $signing);
        }

        try {
            $setup = $this->provisioner->provision($repository, $actor->id, (bool) ($validated['new_secret'] ?? false));
        } catch (HostingRefused $refused) {
            return back()->withErrors(['webhook' => $refused->userMessage()]);
        }

        // With a signing token, the steps are done: showing them again would offer the old secret.
        return $signing !== null
            ? back()->with('status', 'signing_token_saved')
            : $this->showing($repository, $setup, 'webhook_provisioned');
    }
}
