<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Api\Presenter;
use App\Http\Controllers\Api\Concerns\ResolvesAgentOrganisation;
use App\OAuth\ConnectedAgents;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** §8.24.13's connected agents, over API v3 (§8.19.1). */
final class AgentConnectionsController
{
    use ResolvesAgentOrganisation;

    /** @param  ConnectedAgents  $agents  the organisation's connections */
    public function __construct(private readonly ConnectedAgents $agents) {}

    /** Every connection that can still be used. */
    public function index(Request $request): JsonResponse
    {
        return new JsonResponse(['data' => array_map(Presenter::agentConnection(...), $this->agents->ofOrganisation($this->organisationOf($request)))]);
    }

    /** End one. */
    public function destroy(Request $request, string $connection): Response
    {
        abort_unless($this->agents->revokeIn($this->organisationOf($request), $this->key($connection), $this->actor($request)), 404);

        return new Response('', 204);
    }
}
