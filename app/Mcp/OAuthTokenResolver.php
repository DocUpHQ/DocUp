<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Mcp;

use App\Auth\Providers\Bindings;
use App\Enums\McpPrincipalKind;
use App\Models\Organisation;
use App\OAuth\ClientDirectory;
use App\OAuth\Grants;
use App\OAuth\OAuthIssuer;
use Illuminate\Http\Request;

/**
 * §8.24.8's first principal: a reader identity, presented as an access token
 * DocUp's own authorization server issued (§8.24.10).
 *
 * 🛑 The token must be bound to **this** endpoint. A token for another
 * organisation's endpoint is `invalid_token` here, as any unknown token is,
 * so a client cannot carry a grant from one organisation into another.
 */
final readonly class OAuthTokenResolver implements BearerResolver
{
    /**
     * @param  Grants  $grants  the one place an access token is validated
     * @param  OAuthIssuer  $issuer  this endpoint's resource identifier
     * @param  ClientDirectory  $clients  blocked clients
     * @param  Bindings  $bindings  whether the reader's binding is still active
     * @param  Request  $request  the MCP request, whose issuer the resource is under
     */
    public function __construct(
        private Grants $grants,
        private OAuthIssuer $issuer,
        private ClientDirectory $clients,
        private Bindings $bindings,
        private Request $request,
    ) {}

    public function resolve(string $token, Organisation $organisation): ?McpPrincipal
    {
        $access = $this->grants->access($token, $organisation, $this->issuer->resourceFor($this->request, $organisation), $this->clients, $this->bindings);

        if ($access === null) {
            return null;
        }

        return new McpPrincipal(
            kind: McpPrincipalKind::ReaderIdentity,
            organisationId: $organisation->id,
            subject: 'oauth_grant:'.bin2hex($access->grantId),
            userId: $access->userId,
            readerIdentityId: $access->readerIdentityId,
            client: $access->clientId,
            groupsVouched: $access->groupsVouched,
        );
    }
}
