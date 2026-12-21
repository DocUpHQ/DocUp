<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Mcp;

use App\Access\SimulatedIdentityKind;
use App\Access\SimulationAnswer;
use App\Models\Organisation;
use App\Models\Project;

/**
 * 🛑 §8.12.25's "as an agent": the simulator's answer passed through the
 * same composition every MCP item passes through, {@see AgentAccess::admits()}.
 *
 * No second decision is made. The reader's decision is the simulator's own,
 * from the one `EffectiveAccess` call site; this class only reads §8.24.1's
 * two settings and says which of them stands in front of that decision.
 * Without it, an operator who exposed a project to agents could not see what
 * an agent would get without connecting one.
 */
final readonly class AgentSimulation
{
    /** @param  AgentAccess  $access  §8.24.1's settings */
    public function __construct(private AgentAccess $access) {}

    /**
     * The agent's view of a simulation, or null when the URL reached no
     * version and so there is nothing to expose.
     */
    public function view(SimulationAnswer $answer): ?AgentSimulationView
    {
        $decision = $answer->decision;

        if ($decision === null || $answer->projectId === null) {
            return null;
        }

        $project = Project::withoutGlobalScopes()->find($answer->projectId);

        if (! $project instanceof Project) {
            return null;
        }

        $organisation = Organisation::query()->find($project->organisation_id);
        $organisationAccess = $organisation instanceof Organisation ? $this->access->organisationAccess($organisation) : 'off';
        $projectExposure = $this->access->projectExposure($project);
        $exposed = AgentAccess::exposed($organisationAccess, $projectExposure);
        $allowed = AgentAccess::admits($organisationAccess, $projectExposure, $decision->allowed);

        $state = match (true) {
            ! AgentAccess::installationEnabled() => 'off',
            ! $this->isPrincipal($answer->identity->kind) => 'not_a_principal',
            ! $exposed => 'unexposed',
            $allowed => 'allowed',
            default => 'denied',
        };

        return new AgentSimulationView(
            state: $state,
            organisationAccess: $organisationAccess,
            projectExposure: $projectExposure,
            exposed: $exposed,
            allowed: $state === 'allowed',
        );
    }

    /**
     * Whether an agent can act as this kind of identity at all.
     *
     * 🛑 §19/60: an MCP principal is a reader identity, a reader token or
     * anonymous, never a dashboard user's roles, so a member is never one.
     * Anonymous is one only where §8.24.8's installation switch allows it.
     */
    private function isPrincipal(SimulatedIdentityKind $kind): bool
    {
        return match ($kind) {
            SimulatedIdentityKind::Anonymous => AgentAccess::anonymousAllowed(),
            SimulatedIdentityKind::Reader => true,
            SimulatedIdentityKind::Member => false,
        };
    }
}
