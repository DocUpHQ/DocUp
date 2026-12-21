<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Mcp;

use App\Models\Organisation;

/**
 * One MCP request, after the transport has checked it: who asks, at which
 * organisation's endpoint, in which revision. Stateless by construction
 * (§8.24.3): everything a method needs arrives here, per request.
 */
final readonly class McpCall
{
    /**
     * @param  Organisation  $organisation  the endpoint's, the only one this call reaches
     * @param  McpPrincipal  $principal  who is asking (§8.24.8)
     * @param  string  $revision  {@see Protocol::LATEST} or {@see Protocol::COMPATIBLE}
     * @param  CallTally  $tally  what the call touched, noted as it is answered (§8.24.14)
     */
    public function __construct(
        public Organisation $organisation,
        public McpPrincipal $principal,
        public string $revision,
        public CallTally $tally = new CallTally,
    ) {}

    /** Whether the client speaks the stateless revision. */
    public function isLatest(): bool
    {
        return $this->revision === Protocol::LATEST;
    }
}
