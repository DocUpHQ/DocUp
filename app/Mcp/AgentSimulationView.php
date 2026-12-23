<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Mcp;

/**
 * §8.12.25's simulator answer, as an agent acting for the simulated identity
 * would receive it (§8.24.7): exposure first, then the decision.
 *
 * `state` is the first thing that decides, in the order the MCP endpoint
 * meets them: `off` (the installation serves no MCP), `not_a_principal` (no
 * agent can act as this identity), `unexposed` (§8.24.1), then `allowed` or
 * `denied`, which is the reader's own decision unchanged.
 */
final readonly class AgentSimulationView
{
    /**
     * @param  'off'|'not_a_principal'|'unexposed'|'allowed'|'denied'  $state
     * @param  string  $organisationAccess  §8.24.1's organisation setting
     * @param  string  $projectExposure  §8.24.1's project setting
     * @param  bool  $exposed  whether the two settings expose the project
     * @param  bool  $allowed  whether an agent acting as this identity reads the URL
     */
    public function __construct(
        public string $state,
        public string $organisationAccess,
        public string $projectExposure,
        public bool $exposed,
        public bool $allowed,
    ) {}
}
