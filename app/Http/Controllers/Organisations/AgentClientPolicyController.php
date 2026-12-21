<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Organisations;

use App\Http\Controllers\Organisations\Concerns\ManagesAgentClients;
use App\OAuth\ClientApprovals;
use App\OAuth\Grants;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** §8.24.11's client policy and §8.24.10's grant lifetime, for the dashboard. */
final class AgentClientPolicyController
{
    use ManagesAgentClients;

    /** @param  ClientApprovals  $approvals  the one writer of the policy */
    public function __construct(private readonly ClientApprovals $approvals) {}

    /** Set the policy and how long a connection lasts. */
    public function update(Request $request): RedirectResponse
    {
        [$organisation, $user] = $this->administrator($request);
        $validated = $request->validate([
            'client_policy' => ['required', 'string', Rule::in(ClientApprovals::POLICIES)],
            'grant_days' => ['required', 'integer', 'min:1', 'max:'.Grants::GRANT_DAYS_MAX],
        ]);
        $this->approvals->configure($organisation, (string) $validated['client_policy'], (int) $validated['grant_days'], $user->id);

        return $this->done('policy');
    }
}
