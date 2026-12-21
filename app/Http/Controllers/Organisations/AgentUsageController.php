<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Organisations;

use App\Http\Controllers\Organisations\Concerns\ManagesAgentClients;
use App\Mcp\AgentUsageReport;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * §8.24.14's Usage page: how much AI agents read here, through what and for
 * whom. For the administrators who may end a connection, since it names people.
 */
final class AgentUsageController
{
    use ManagesAgentClients;

    /** @param  AgentUsageReport  $usage  the same report API v3 answers with */
    public function __construct(private readonly AgentUsageReport $usage) {}

    /** The last 7, 28 or 90 days. */
    public function index(Request $request): Response
    {
        [$organisation] = $this->administrator($request);

        return Inertia::render('Organisations/AgentUsage', [
            'organisation' => ['slug' => $organisation->slug, 'name' => $organisation->name],
            'usage' => $this->usage->forOrganisation($organisation, $request->integer('days')),
            't' => __('dashboard.agent_usage'),
        ]);
    }
}
