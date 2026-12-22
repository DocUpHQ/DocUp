<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Organisations;

use App\Http\Controllers\Organisations\Concerns\ManagesAgentClients;
use App\OAuth\EnterpriseAuthorization;
use App\Support\Uuid;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** §8.24.12's setting, for the dashboard: which identity provider may connect AI applications. */
final class AgentIdentityProviderController
{
    use ManagesAgentClients;

    /** @param  EnterpriseAuthorization  $settings  the one writer of it */
    public function __construct(private readonly EnterpriseAuthorization $settings) {}

    /**
     * Choose a provider, or none.
     *
     * @throws ValidationException for one that is not among the choices
     */
    public function update(Request $request): RedirectResponse
    {
        [$organisation, $user] = $this->administrator($request);
        $validated = $request->validate(['binding_id' => ['present', 'nullable', 'uuid']]);
        $binding = $validated['binding_id'];

        try {
            $this->settings->configure($organisation, is_string($binding) ? Uuid::toBytes($binding) : null, $user->id);
        } catch (\InvalidArgumentException) {
            throw ValidationException::withMessages(['binding_id' => __('dashboard.organisation_agents.idp_refused')]);
        }

        return $this->done('identity_provider');
    }
}
