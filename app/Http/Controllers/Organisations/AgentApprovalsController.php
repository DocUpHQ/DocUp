<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Organisations;

use App\Http\Controllers\Organisations\Concerns\ManagesAgentClients;
use App\OAuth\ClientApprovals;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** §8.24.11: an administrator approves or refuses an AI application. */
final class AgentApprovalsController
{
    use ManagesAgentClients;

    /** @param  ClientApprovals  $approvals  the one writer of a decision */
    public function __construct(private readonly ClientApprovals $approvals) {}

    /** Decide one. Refusing an approved application ends its connections. */
    public function update(Request $request, string $organisationSlug, string $approval): RedirectResponse
    {
        [$organisation, $user] = $this->administrator($request);
        $validated = $request->validate(['decision' => ['required', 'string', Rule::in(['approve', 'refuse'])]]);
        abort_unless($this->approvals->decide($organisation, $this->key($approval), $validated['decision'] === 'approve', $user->id), 404);

        return $this->done($validated['decision'] === 'approve' ? 'approved' : 'refused');
    }
}
