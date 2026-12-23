<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\OAuth;

use App\Mcp\AgentAccess;
use App\OAuth\AuthorizationRequests;
use App\OAuth\OAuthIssuer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** §8.24.10's RFC 9728 protected-resource metadata, one document per MCP endpoint. */
final readonly class ProtectedResourceMetadataController
{
    /**
     * @param  OAuthIssuer  $issuer  the issuer and the endpoints
     * @param  AgentAccess  $access  which endpoints exist
     */
    public function __construct(
        private OAuthIssuer $issuer,
        private AgentAccess $access,
    ) {}

    /**
     * `/.well-known/oauth-protected-resource/mcp/{organisation}`. An endpoint
     * that does not exist or is switched off has no metadata, answered as
     * the endpoint itself answers (§8.24.2).
     *
     * @throws NotFoundHttpException for an unknown or disabled endpoint
     */
    public function __invoke(Request $request, string $organisation): JsonResponse
    {
        $found = $this->access->endpointOrganisation($organisation);

        abort_if($found === null, 404);

        return new JsonResponse([
            'resource' => $this->issuer->resourceFor($request, $found),
            'authorization_servers' => [$this->issuer->issuer($request)],
            'scopes_supported' => [AuthorizationRequests::SCOPE],
            'bearer_methods_supported' => ['header'],
        ], 200, [], JSON_UNESCAPED_SLASHES);
    }
}
