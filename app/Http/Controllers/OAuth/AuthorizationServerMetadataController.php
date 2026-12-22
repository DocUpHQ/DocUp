<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\OAuth;

use App\Mcp\AgentAccess;
use App\OAuth\AuthorizationRequests;
use App\OAuth\IdentityAssertions;
use App\OAuth\OAuthIssuer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** §8.24.10's RFC 8414 metadata for the authorization server. */
final readonly class AuthorizationServerMetadataController
{
    /** @param  OAuthIssuer  $issuer  the issuer and the endpoints */
    public function __construct(private OAuthIssuer $issuer) {}

    /**
     * `/.well-known/oauth-authorization-server`.
     *
     * 🛑 Advertises exactly what is enforced: `code` only, `S256` only, one
     * scope and no `offline_access`, `iss` on responses, and no registration
     * endpoint, because dynamic client registration is not offered
     * (§8.24.11).
     *
     * @throws NotFoundHttpException while MCP is off, as for every other MCP door
     */
    public function __invoke(Request $request): JsonResponse
    {
        abort_unless(AgentAccess::installationEnabled(), 404);

        $issuer = $this->issuer->issuer($request);

        return new JsonResponse([
            'issuer' => $issuer,
            'authorization_endpoint' => $issuer.'/oauth/authorize',
            'token_endpoint' => $issuer.'/oauth/token',
            'revocation_endpoint' => $issuer.'/oauth/revoke',
            'response_types_supported' => ['code'],
            'grant_types_supported' => ['authorization_code', 'refresh_token', IdentityAssertions::GRANT_TYPE],
            // §8.24.12: implemented here, which is all this says. Whether an organisation allows it is not published.
            'authorization_grant_profiles_supported' => [IdentityAssertions::PROFILE],
            'code_challenge_methods_supported' => ['S256'],
            'token_endpoint_auth_methods_supported' => ['none', 'client_secret_basic'],
            'revocation_endpoint_auth_methods_supported' => ['none', 'client_secret_basic'],
            'scopes_supported' => [AuthorizationRequests::SCOPE],
            'authorization_response_iss_parameter_supported' => true,
            'client_id_metadata_document_supported' => true,
        ], 200, [], JSON_UNESCAPED_SLASHES);
    }
}
