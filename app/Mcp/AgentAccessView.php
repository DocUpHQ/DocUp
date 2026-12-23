<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Mcp;

use App\Models\Organisation;
use App\Models\Project;

/**
 * §8.24.1's levels as the dashboard, API v3 and the CLI show them: the same
 * shape from all three (§8.19.1's parity), built in one place.
 */
final readonly class AgentAccessView
{
    /** @param  AgentAccess  $access  the levels and the gate */
    public function __construct(private AgentAccess $access) {}

    /**
     * An organisation's setting, with the installation's beside it and the
     * endpoint's address.
     *
     * @param  string  $dashboardOrigin  the dashboard's scheme and host
     * @return array{agent_access: string, installation: array{enabled: bool, anonymous: bool}, endpoint: string}
     */
    public function organisation(Organisation $organisation, string $dashboardOrigin): array
    {
        return [
            'agent_access' => $this->access->organisationAccess($organisation),
            'installation' => [
                'enabled' => AgentAccess::installationEnabled(),
                'anonymous' => AgentAccess::anonymousAllowed(),
            ],
            'endpoint' => rtrim($dashboardOrigin, '/').'/mcp/'.rawurlencode((string) $organisation->slug),
        ];
    }

    /**
     * A project's exposure, and whether agents can reach it at all once the
     * organisation's and the installation's are applied.
     *
     * @return array{agent_exposure: string, organisation_access: string, exposed: bool}
     */
    public function project(Project $project, Organisation $organisation): array
    {
        $organisationAccess = $this->access->organisationAccess($organisation);
        $exposure = $this->access->projectExposure($project);

        return [
            'agent_exposure' => $exposure,
            'organisation_access' => $organisationAccess,
            'exposed' => AgentAccess::installationEnabled() && AgentAccess::exposed($organisationAccess, $exposure),
        ];
    }
}
