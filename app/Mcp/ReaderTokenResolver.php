<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Mcp;

use App\Auth\Providers\ReaderCredentials;
use App\Enums\McpPrincipalKind;
use App\Models\Organisation;

/**
 * §8.24.8's second principal: "A reader token (§8.12.16), which reaches its
 * own project only, whose audience includes `mcp`, satisfying `{bearer}`."
 *
 * Found and verified by {@see ReaderCredentials::resolveForAudience()}, the
 * table's sole reader, with the same checks a documentation origin makes
 * (expiry, revocation, the binding still active). A token of another
 * organisation is never a candidate, so it is answered as any unknown token.
 */
final readonly class ReaderTokenResolver implements BearerResolver
{
    /** @param  ReaderCredentials  $credentials  the one verifier of a presented token */
    public function __construct(private ReaderCredentials $credentials) {}

    public function resolve(string $token, Organisation $organisation): ?McpPrincipal
    {
        $credential = $this->credentials->resolveForAudience($token, $organisation->id, 'mcp');

        /*
         * 🛑 §8.24.8 (RM-361): "`max_uses` counts MCP requests". Unlike a
         * documentation origin, where a bearer token is presented with every
         * asset and counting would exhaust it on its first page, one MCP
         * request is one deliberate read. Counted by the same atomic UPDATE,
         * so a token at its limit is refused rather than over-spent.
         */
        if ($credential === null || ! $this->credentials->countUse($credential['id'])) {
            return null;
        }

        return new McpPrincipal(
            kind: McpPrincipalKind::ReaderToken,
            organisationId: $organisation->id,
            subject: 'reader_token:'.bin2hex($credential['id']),
            projectId: $credential['projectId'],
            bearer: $token,
        );
    }
}
