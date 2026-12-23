<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Mcp;

use App\Models\Organisation;

/**
 * One kind of bearer credential the MCP endpoint accepts (§8.24.8).
 *
 * A resolver answers for the tokens it recognises and null for any other, so
 * a token is offered to each in turn and the first to recognise it decides.
 * 🛑 A resolver MUST refuse a token issued for another organisation's
 * endpoint (§8.24.10: "bound to one endpoint"), and does so by returning null:
 * the caller answers every unrecognised token alike.
 */
interface BearerResolver
{
    /**
     * The principal a token establishes at this organisation's endpoint, or
     * null when this resolver does not recognise it or it is not valid here.
     */
    public function resolve(string $token, Organisation $organisation): ?McpPrincipal;
}
