<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Api\Presenter;
use App\Http\Controllers\Api\Concerns\ResolvesApiSubjects;
use App\Http\Controllers\Api\Concerns\ResolvesTokenActor;
use App\Mcp\AgentAccess;
use App\Mcp\AgentAccessView;
use App\Models\Organisation;
use App\Models\Project;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * §8.24.1's project level through API v3, beside the dashboard's (§8.19.1's
 * parity): the same service, the same audit row.
 */
final class AgentExposureController
{
    use ResolvesApiSubjects;
    use ResolvesTokenActor;

    /**
     * @param  AgentAccess  $access  the one writer of the setting
     * @param  AgentAccessView  $view  the shape all three surfaces answer with
     */
    public function __construct(
        private readonly AgentAccess $access,
        private readonly AgentAccessView $view,
    ) {}

    /** The project's exposure, its organisation's access, and whether agents can reach it. */
    public function index(string $project): JsonResponse
    {
        $resolved = $this->locate(Project::class, $project);

        return new JsonResponse(['data' => Presenter::agentExposure($this->view->project($resolved, $this->organisationOf($resolved)))]);
    }

    /** Set the project's exposure: `inherit`, `exposed` or `hidden`. */
    public function update(Request $request, string $project): JsonResponse
    {
        $resolved = $this->locate(Project::class, $project);

        $validated = $request->validate([
            'agent_exposure' => ['required', 'string', Rule::in(AgentAccess::PROJECT)],
        ]);

        $this->access->setProject($resolved, (string) $validated['agent_exposure'], $this->actor($request));

        return new JsonResponse(['data' => Presenter::agentExposure($this->view->project($resolved, $this->organisationOf($resolved)))]);
    }

    private function organisationOf(Project $project): Organisation
    {
        $organisation = Organisation::query()->whereKey($project->organisation_id)->first();

        abort_unless($organisation instanceof Organisation, 404);

        return $organisation;
    }
}
