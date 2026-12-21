<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Api\Presenter;
use App\Http\Controllers\Api\Concerns\ResolvesAgentOrganisation;
use App\Mcp\AgentUsageReport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** §8.24.14's agent usage, as the dashboard's Usage page has it (§8.19.1). */
final class AgentUsageController
{
    use ResolvesAgentOrganisation;

    /** @param  AgentUsageReport  $usage  what the page reads too */
    public function __construct(private readonly AgentUsageReport $usage) {}

    /** The last 7, 28 or 90 days; `days` picks one, and the default is 7. */
    public function show(Request $request): JsonResponse
    {
        return new JsonResponse(['data' => Presenter::agentUsage($this->usage->forOrganisation($this->organisationOf($request), $request->integer('days')))]);
    }
}
