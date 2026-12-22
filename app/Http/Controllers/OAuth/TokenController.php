<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\OAuth;

use App\Auth\Providers\Oidc\IdentityAssertionVerifier;
use App\Exceptions\OAuthCodeReplayed;
use App\Exceptions\OAuthError;
use App\Models\Organisation;
use App\OAuth\AuthorizationCodes;
use App\OAuth\AuthorizationRequests;
use App\OAuth\ClientAuthentication;
use App\OAuth\ClientDirectory;
use App\OAuth\Grants;
use App\OAuth\IdentityAssertions;
use App\OAuth\OAuthClient;
use App\OAuth\OAuthIssuer;
use App\OAuth\TokenMetrics;
use App\OAuth\TokenPair;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * `POST /oauth/token` (§8.24.10): the authorization-code and refresh-token
 * grants, §8.24.12's identity assertion, and nothing else.
 *
 * 🛑 `resource` is required here too and must be the endpoint the code or
 * grant is bound to (RFC 8707), so a token can never be minted for a second
 * endpoint from a grant for the first. An assertion names its own, which its
 * provider signed, so there the parameter may be left out.
 */
final readonly class TokenController
{
    /**
     * @param  AuthorizationCodes  $codes  single-use codes
     * @param  Grants  $grants  grants and their tokens
     * @param  ClientDirectory  $clients  who a client is
     * @param  OAuthIssuer  $issuer  which endpoint a resource names
     * @param  IdentityAssertions  $assertions  an identity provider's word for a reader
     * @param  TokenMetrics  $metrics  §8.24.18's count of tokens issued and refused
     */
    public function __construct(
        private AuthorizationCodes $codes,
        private Grants $grants,
        private ClientDirectory $clients,
        private OAuthIssuer $issuer,
        private IdentityAssertions $assertions,
        private TokenMetrics $metrics,
    ) {}

    /** Answer a token request. */
    public function __invoke(Request $request): JsonResponse
    {
        $parameters = [];

        try {
            $parameters = ClientAuthentication::formParameters($request);
            $asserted = ($parameters['grant_type'] ?? '') === IdentityAssertions::GRANT_TYPE && ! isset($parameters['resource']);
            $resource = $asserted
                ? (string) IdentityAssertionVerifier::claimedResource($parameters['assertion'] ?? '')
                : ($parameters['resource'] ?? '');
            $organisation = $this->issuer->organisationFor($request, $resource);

            if ($organisation === null) {
                throw $asserted ? OAuthError::invalidGrant() : OAuthError::invalidTarget();
            }

            $client = ClientAuthentication::authenticate(
                $request, $parameters, $organisation, $this->clients,
                evenUnapproved: ($parameters['grant_type'] ?? '') === IdentityAssertions::GRANT_TYPE && $this->assertions->allowedIn($organisation),
            );

            $pair = match ($parameters['grant_type'] ?? '') {
                'authorization_code' => $this->exchange($parameters, $client, $resource, $organisation),
                'refresh_token' => $this->grants->refresh($parameters['refresh_token'] ?? '', $client->id, $resource),
                IdentityAssertions::GRANT_TYPE => $this->assertion($parameters, $client, $organisation, $this->issuer->issuer($request), $resource),
                default => throw OAuthError::unsupported('unsupported_grant_type'),
            };

            $this->metrics->issued($parameters['grant_type']);

            return self::json($pair->toResponse(), 200);
        } catch (OAuthError $error) {
            $this->metrics->refused($parameters['grant_type'] ?? '');
            $headers = $error->httpStatus === 401 ? ['WWW-Authenticate' => 'Basic realm="oauth"'] : [];

            return self::json(['error' => $error->error, 'error_description' => $error->description], $error->httpStatus, $headers);
        }
    }

    /**
     * @param  array<string, string>  $parameters
     *
     * @throws OAuthError
     */
    private function exchange(array $parameters, OAuthClient $client, string $resource, Organisation $organisation): TokenPair
    {
        try {
            $code = $this->codes->redeem(
                $parameters['code'] ?? '',
                $client->id,
                $parameters['redirect_uri'] ?? '',
                $parameters['code_verifier'] ?? '',
                $resource,
            );
        } catch (OAuthCodeReplayed $replayed) {
            if ($replayed->grantId !== null) {
                $this->grants->revoke($replayed->grantId, $organisation->id, 'code_replay');
            }

            throw OAuthError::invalidGrant();
        }

        $pair = $this->grants->grantFromCode($code, $organisation);
        $this->codes->bindGrant((string) $code->id, $pair->grantId);

        return $pair;
    }

    /**
     * @param  array<string, string>  $parameters
     *
     * @throws OAuthError
     */
    private function assertion(array $parameters, OAuthClient $client, Organisation $organisation, string $issuer, string $resource): TokenPair
    {
        // RFC 7521 §4.1 lets a client ask for a scope beside its assertion, and there is only the one.
        if (($parameters['scope'] ?? AuthorizationRequests::SCOPE) !== AuthorizationRequests::SCOPE) {
            throw OAuthError::invalidScope();
        }

        return $this->assertions->exchange($parameters['assertion'] ?? '', $client, $organisation, $issuer, $resource);
    }

    /**
     * RFC 6749 §5.1: token responses are never cached.
     *
     * @param  array<string, mixed>  $body
     * @param  array<string, string>  $headers
     */
    private static function json(array $body, int $status, array $headers = []): JsonResponse
    {
        return new JsonResponse($body, $status, $headers + ['Cache-Control' => 'no-store', 'Pragma' => 'no-cache'], JSON_UNESCAPED_SLASHES);
    }
}
