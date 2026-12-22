<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Api\Presenter;
use App\Http\Controllers\Api\Concerns\ResolvesAgentOrganisation;
use App\Models\Organisation;
use App\OAuth\EnterpriseAuthorization;
use App\Support\Uuid;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** §8.24.12's setting, over API v3 (§8.19.1). */
final class AgentIdentityProviderController
{
    use ResolvesAgentOrganisation;

    /** @param  EnterpriseAuthorization  $settings  the one writer of it */
    public function __construct(private readonly EnterpriseAuthorization $settings) {}

    /** The provider in force, and those that could be. */
    public function index(Request $request): JsonResponse
    {
        return $this->answer($this->organisationOf($request));
    }

    /**
     * Choose a provider, or none with a null.
     *
     * @throws ValidationException for one that is not among the choices
     */
    public function update(Request $request): JsonResponse
    {
        $validated = $request->validate(['binding_id' => ['present', 'nullable', 'uuid']]);
        $organisation = $this->organisationOf($request);
        $binding = $validated['binding_id'];

        try {
            $this->settings->configure($organisation, is_string($binding) ? Uuid::toBytes($binding) : null, $this->actor($request));
        } catch (\InvalidArgumentException $refused) {
            throw ValidationException::withMessages(['binding_id' => $refused->getMessage()]);
        }

        return $this->answer($organisation);
    }

    private function answer(Organisation $organisation): JsonResponse
    {
        return new JsonResponse(['data' => Presenter::agentIdentityProvider($this->settings->view($organisation))]);
    }
}
