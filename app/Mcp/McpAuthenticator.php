<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Mcp;

use App\Exceptions\McpUnauthorised;
use App\Models\Organisation;
use Illuminate\Http\Request;

/**
 * 🛑 §8.24.2 and §8.24.8: who an MCP request is made as, from its
 * `Authorization: Bearer` header and from nothing else.
 *
 * > "Credentials MUST arrive only as `Authorization: Bearer`, never in a
 * > cookie or the query string, so a browser cannot be made to call the
 * > endpoint with anybody's session."
 *
 * So no cookie is read here, and the routes carry no session or cookie
 * middleware that could read one (an architecture test holds that). A request
 * with no bearer token is anonymous only where the operator allows anonymous
 * agents; otherwise it is refused with the 401 that tells a client where to
 * get a token (§8.24.10).
 */
final readonly class McpAuthenticator
{
    /** @param  list<BearerResolver>  $resolvers  each kind of bearer token, asked in turn */
    public function __construct(private array $resolvers = []) {}

    /**
     * The principal a request is made as.
     *
     * @throws McpUnauthorised when there is no usable credential
     */
    public function authenticate(Request $request, Organisation $organisation): McpPrincipal
    {
        $header = (string) $request->headers->get('Authorization', '');

        if ($header === '') {
            if (AgentAccess::anonymousAllowed()) {
                return McpPrincipal::anonymous($organisation->id);
            }

            throw McpUnauthorised::missing();
        }

        if (preg_match('/^Bearer ([A-Za-z0-9._~+\/-]+=*)$/', $header, $match) !== 1) {
            throw McpUnauthorised::invalid();
        }

        foreach ($this->resolvers as $resolver) {
            $principal = $resolver->resolve($match[1], $organisation);

            if ($principal instanceof McpPrincipal) {
                // A resolver's answer is for this endpoint or it is no answer.
                if (! hash_equals($organisation->id, $principal->organisationId)) {
                    throw McpUnauthorised::invalid();
                }

                return $principal;
            }
        }

        throw McpUnauthorised::invalid();
    }
}
