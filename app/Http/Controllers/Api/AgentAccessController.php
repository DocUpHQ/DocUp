<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Api\Presenter;
use App\Http\Controllers\Api\Concerns\ResolvesTokenActor;
use App\Mcp\AgentAccess;
use App\Mcp\AgentAccessView;
use App\Models\Organisation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * §8.24.1's organisation level through API v3, beside the dashboard's
 * (§8.19.1's parity): the same service, the same audit row.
 */
final class AgentAccessController
{
    use ResolvesTokenActor;

    /**
     * @param  AgentAccess  $access  the one writer of the setting
     * @param  AgentAccessView  $view  the shape all three surfaces answer with
     */
    public function __construct(
        private readonly AgentAccess $access,
        private readonly AgentAccessView $view,
    ) {}

    /** The token's organisation's agent access, the installation's switches and the endpoint. */
    public function index(Request $request): JsonResponse
    {
        $organisation = $this->organisationOf($request);

        return new JsonResponse(['data' => Presenter::agentAccess($this->view->organisation($organisation, $request->getSchemeAndHttpHost()))]);
    }

    /** Set the organisation's agent access: `off`, `opt_in` or `opt_out`. */
    public function update(Request $request): JsonResponse
    {
        $organisation = $this->organisationOf($request);

        $validated = $request->validate([
            'agent_access' => ['required', 'string', Rule::in(AgentAccess::ORGANISATION)],
        ]);

        $this->access->setOrganisation($organisation, (string) $validated['agent_access'], $this->actor($request));

        return new JsonResponse(['data' => Presenter::agentAccess($this->view->organisation($organisation, $request->getSchemeAndHttpHost()))]);
    }

    private function organisationOf(Request $request): Organisation
    {
        $organisation = Organisation::query()->whereKey($this->organisationFromToken($request))->first();

        abort_unless($organisation instanceof Organisation, 404);

        return $organisation;
    }
}
