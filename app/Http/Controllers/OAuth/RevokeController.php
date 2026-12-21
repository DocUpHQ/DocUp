<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\OAuth;

use App\Exceptions\OAuthError;
use App\Models\Organisation;
use App\OAuth\ClientAuthentication;
use App\OAuth\ClientDirectory;
use App\OAuth\Grants;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * `POST /oauth/revoke` (RFC 7009, §8.24.10). Revoking either token ends the
 * whole grant, so a client that signs out leaves nothing behind.
 *
 * 🛑 RFC 7009 §2.2: 200 whether or not the token existed, so the endpoint
 * cannot be used to test which tokens are live.
 */
final readonly class RevokeController
{
    /**
     * @param  Grants  $grants  grants and their tokens
     * @param  ClientDirectory  $clients  who a client is
     */
    public function __construct(
        private Grants $grants,
        private ClientDirectory $clients,
    ) {}

    /** Revoke a token's grant. */
    public function __invoke(Request $request): Response
    {
        try {
            $parameters = ClientAuthentication::formParameters($request);
            $owner = $this->grants->ownerOf($parameters['token'] ?? '');

            /*
             * RFC 7009 sends no `resource`, so the organisation whose clients
             * are asked is the grant's own. An unknown token has nothing to
             * revoke, and gets the same 200 a revoked one does.
             */
            $organisation = $owner === null ? null : Organisation::query()->find($owner['organisationId']);

            if ($owner === null || ! $organisation instanceof Organisation) {
                return new Response('', 200, ['Cache-Control' => 'no-store']);
            }

            $client = ClientAuthentication::authenticate($request, $parameters, $organisation, $this->clients);

            // 🛑 Only the client the grant was issued to may end it.
            if (hash_equals($owner['clientId'], $client->id)) {
                $this->grants->revoke($owner['grantId'], $owner['organisationId'], 'revoked_by_client');
            }

            return new Response('', 200, ['Cache-Control' => 'no-store']);
        } catch (OAuthError $error) {
            return new JsonResponse(['error' => $error->error, 'error_description' => $error->description], $error->httpStatus, ['Cache-Control' => 'no-store']);
        }
    }
}
