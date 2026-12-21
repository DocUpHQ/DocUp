<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Api\Presenter;
use App\Http\Controllers\Api\Concerns\ResolvesAgentOrganisation;
use App\Models\Organisation;
use App\OAuth\ClientApprovals;
use App\OAuth\Grants;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** §8.24.11's client policy and §8.24.10's grant lifetime, over API v3 (§8.19.1). */
final class AgentClientPolicyController
{
    use ResolvesAgentOrganisation;

    /** @param  ClientApprovals  $approvals  the one writer of the policy */
    public function __construct(private readonly ClientApprovals $approvals) {}

    /** The policy in force. */
    public function index(Request $request): JsonResponse
    {
        return self::answer($this->organisationOf($request));
    }

    /** Set it. */
    public function update(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'client_policy' => ['required', 'string', Rule::in(ClientApprovals::POLICIES)],
            'grant_days' => ['sometimes', 'integer', 'min:1', 'max:'.Grants::GRANT_DAYS_MAX],
        ]);
        $organisation = $this->organisationOf($request);
        $this->approvals->configure($organisation, (string) $validated['client_policy'], (int) ($validated['grant_days'] ?? Grants::days($organisation)), $this->actor($request));

        return self::answer($organisation);
    }

    private static function answer(Organisation $organisation): JsonResponse
    {
        return new JsonResponse(['data' => Presenter::agentClientPolicy(['client_policy' => ClientApprovals::policy($organisation), 'grant_days' => Grants::days($organisation)])]);
    }
}
