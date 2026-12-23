<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Api\Presenter;
use App\Http\Controllers\Api\Concerns\ResolvesAgentOrganisation;
use App\OAuth\ClientApprovals;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** §8.24.11's approvals, over API v3 (§8.19.1). */
final class AgentApprovalsController
{
    use ResolvesAgentOrganisation;

    /** @param  ClientApprovals  $approvals  the one writer of a decision */
    public function __construct(private readonly ClientApprovals $approvals) {}

    /** Every request and decision, those waiting first. */
    public function index(Request $request): JsonResponse
    {
        return new JsonResponse(['data' => array_map(Presenter::agentClientApproval(...), $this->approvals->all($this->organisationOf($request)))]);
    }

    /** Approve or refuse one. */
    public function update(Request $request, string $approval): JsonResponse
    {
        $validated = $request->validate(['decision' => ['required', 'string', Rule::in(['approve', 'refuse'])]]);
        $organisation = $this->organisationOf($request);
        abort_unless($this->approvals->decide($organisation, $this->key($approval), $validated['decision'] === 'approve', $this->actor($request)), 404);

        foreach ($this->approvals->all($organisation) as $decided) {
            if ($decided['id'] === strtolower($approval)) {
                return new JsonResponse(['data' => Presenter::agentClientApproval($decided)]);
            }
        }

        abort(404);
    }
}
