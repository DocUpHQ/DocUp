<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\OAuth;

use App\Exceptions\OAuthError;
use App\Models\Organisation;
use App\Support\SecretToken;
use Illuminate\Http\Request;

/**
 * Who is calling the token and revocation endpoints (§8.24.10):
 * `client_secret_basic` for a pre-registered confidential client, `none`
 * with `client_id` for a public one.
 */
final class ClientAuthentication
{
    /**
     * The form body's parameters, each once (RFC 6749 §3.2: form-encoded POST).
     *
     * @return array<string, string>
     *
     * @throws OAuthError `invalid_request` for another content type or a repeated parameter
     */
    public static function formParameters(Request $request): array
    {
        if (! str_starts_with(strtolower((string) $request->headers->get('Content-Type')), 'application/x-www-form-urlencoded')) {
            throw OAuthError::invalidRequest('The body must be application/x-www-form-urlencoded.');
        }

        return AuthorizationRequests::parameters($request);
    }

    /**
     * The authenticated client.
     *
     * 🛑 A confidential client must authenticate, and a public client cannot
     * pretend to be a confidential one by leaving its secret out. Every
     * failure is the same `invalid_client`, whether the client is unknown,
     * blocked or presented the wrong secret.
     *
     * @param  array<string, string>  $parameters
     * @param  bool  $evenUnapproved  authenticate a client the organisation has not
     *                                approved, for a caller that checks that itself
     *                                (§8.24.12). A blocked one is refused either way
     *
     * @throws OAuthError `invalid_client`
     */
    public static function authenticate(Request $request, array $parameters, Organisation $organisation, ClientDirectory $clients, bool $evenUnapproved = false): OAuthClient
    {
        $basic = self::basic($request);
        $clientId = $basic[0] ?? ($parameters['client_id'] ?? '');

        if ($clientId === ''
            || (isset($parameters['client_id']) && $parameters['client_id'] !== $clientId)
            || ($evenUnapproved ? $clients->isBlocked($clientId) : ! $clients->isAllowed($clientId, $organisation))) {
            throw OAuthError::invalidClient();
        }

        $client = $clients->find($clientId, $organisation);

        if ($client === null) {
            throw OAuthError::invalidClient();
        }

        if ($client->isConfidential()) {
            if ($basic === null || ! hash_equals((string) $client->secretHash, SecretToken::hash($basic[1]))) {
                throw OAuthError::invalidClient();
            }
        } elseif ($basic !== null) {
            throw OAuthError::invalidClient();
        }

        return $client;
    }

    /**
     * RFC 6749 §2.3.1's `client_secret_basic`: both halves form-urlencoded.
     *
     * @return array{0: string, 1: string}|null
     */
    private static function basic(Request $request): ?array
    {
        $header = (string) $request->headers->get('Authorization');

        if (! str_starts_with($header, 'Basic ')) {
            return null;
        }

        $decoded = base64_decode(substr($header, 6), true);

        if ($decoded === false || ! str_contains($decoded, ':')) {
            throw OAuthError::invalidClient();
        }

        [$id, $secret] = explode(':', $decoded, 2);

        return [urldecode($id), urldecode($secret)];
    }
}
