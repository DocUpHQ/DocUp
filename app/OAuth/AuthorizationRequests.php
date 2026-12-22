<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\OAuth;

use App\Exceptions\OAuthError;
use Illuminate\Http\Request;

/**
 * §8.24.10's checks on `/oauth/authorize`, in the order RFC 6749 §4.1.2.1
 * makes safe.
 *
 * 🛑 The order is the defence. Until the resource, the client and its exact
 * redirect are proven, no error may go to the redirect: an unverified
 * `redirect_uri` that received errors would be an open redirector, and one
 * that received a code would be a stolen grant. So those three fail
 * non-redirectable, and only what follows goes back to the client.
 */
final readonly class AuthorizationRequests
{
    /** The only scope (§8.24.10). `offline_access` is not advertised. */
    public const string SCOPE = 'docs:read';

    /** A signed assertion (§8.24.12) can list many groups, so it may be longer than any other parameter. */
    public const int MAX_ASSERTION_BYTES = 16_384;

    /**
     * @param  OAuthIssuer  $issuer  the issuer and the endpoints
     * @param  ClientDirectory  $clients  who a client is
     */
    public function __construct(
        private OAuthIssuer $issuer,
        private ClientDirectory $clients,
    ) {}

    /**
     * Validate an authorization request.
     *
     * @throws OAuthError with `redirectable` false for the resource, the client
     *                    and the redirect, and true for everything after them
     */
    public function validate(Request $request): AuthorizationRequest
    {
        $parameters = self::parameters($request);
        $issuer = $this->issuer->issuer($request);

        // 1. RFC 8707: the endpoint first, because the client is looked up within its organisation.
        $organisation = $this->issuer->organisationFor($request, $parameters['resource'] ?? '');

        if ($organisation === null) {
            throw OAuthError::invalidTarget();
        }

        // 2. The client, known to this organisation and not blocked.
        $clientId = $parameters['client_id'] ?? '';
        $client = $clientId === '' || $this->clients->isBlocked($clientId) ? null : $this->clients->find($clientId, $organisation);

        if ($client === null) {
            throw OAuthError::invalidClient();
        }

        // 3. 🛑 The redirect, exactly as registered: no prefix, no normalisation.
        $redirect = $client->redirect($parameters['redirect_uri'] ?? '');

        if ($redirect === null) {
            throw OAuthError::invalidRequest('The redirect_uri is not registered for this client.');
        }

        $authorization = new AuthorizationRequest(
            organisation: $organisation,
            client: $client,
            // The registered value, not the request's copy of it: equal, but only one came from the client's registration.
            redirectUri: $redirect,
            state: isset($parameters['state']) ? self::state($parameters['state']) : null,
            codeChallenge: $parameters['code_challenge'] ?? '',
            resource: (string) $parameters['resource'],
            issuer: $issuer,
        );

        // From here an error is the client's to read, at its own verified redirect.
        try {
            self::check($parameters, $authorization);
        } catch (OAuthError $error) {
            throw $error->at($authorization->redirect(['error' => $error->error, 'error_description' => $error->description]));
        }

        return $authorization;
    }

    /**
     * The request a pending authorization was validated as, checked again
     * after its reader signed in, which may have taken minutes: the endpoint
     * still enabled for the organisation, the client still known and not
     * blocked, and its redirect still registered.
     *
     * 🛑 Null rather than an error at the client's redirect: a client that is
     * no longer known has no redirect this server may still trust.
     */
    public function resume(Request $request, PendingAuthorization $pending): ?AuthorizationRequest
    {
        $organisation = $this->issuer->organisationFor($request, $pending->resource);

        if ($organisation === null || ! hash_equals($organisation->id, $pending->organisationId)
            || $this->clients->isBlocked($pending->clientId)) {
            return null;
        }

        $client = $this->clients->find($pending->clientId, $organisation);
        $redirect = $client?->redirect($pending->redirectUri);

        if ($client === null || $redirect === null) {
            return null;
        }

        return new AuthorizationRequest(
            organisation: $organisation,
            client: $client,
            redirectUri: $redirect,
            state: $pending->state,
            codeChallenge: $pending->codeChallenge,
            resource: $pending->resource,
            issuer: $pending->issuer,
        );
    }

    /**
     * The checks that come after the redirect is proven.
     *
     * @param  array<string, string>  $parameters
     *
     * @throws OAuthError
     */
    private static function check(array $parameters, AuthorizationRequest $authorization): void
    {
        if (($parameters['response_type'] ?? '') !== 'code') {
            throw OAuthError::unsupported('unsupported_response_type');
        }

        /*
         * 🛑 S256 only. RFC 7636 makes `plain` the default when no method is
         * sent, so a missing method is `plain` and is refused with it.
         */
        if (($parameters['code_challenge_method'] ?? '') !== 'S256') {
            throw OAuthError::invalidRequest('PKCE with code_challenge_method S256 is required.', true);
        }

        if (preg_match('/^[A-Za-z0-9_-]{43}$/', $authorization->codeChallenge) !== 1) {
            throw OAuthError::invalidRequest('The code_challenge is not an S256 challenge.', true);
        }

        $scope = $parameters['scope'] ?? self::SCOPE;

        if (array_unique(preg_split('/ +/', trim($scope)) ?: []) !== [self::SCOPE]) {
            throw OAuthError::invalidScope();
        }
    }

    /**
     * 🛑 `state`, confined to RFC 6749 Appendix A's `1*VSCHAR` (%x20–7E)
     * before it is echoed into the client's redirect.
     *
     * Rebuilt character by character from an allowlist the server holds,
     * so what goes back is drawn only from that alphabet. It is then
     * percent-encoded into the query of the registered redirect
     * ({@see AuthorizationRequest::redirectTo()}). Together these mean
     * nothing in `state` can change where the browser goes, which
     * `OAuthAuthorizationCodeTest::test_a_hostile_state_cannot_move_the_redirect`
     * proves. A `state` outside VSCHAR is malformed by the RFC, and is
     * refused here rather than repaired.
     *
     * @throws OAuthError `invalid_request`, shown rather than redirected
     */
    private static function state(string $value): string
    {
        static $alphabet = null;
        $alphabet ??= array_combine(array_map(chr(...), range(0x20, 0x7E)), array_map(chr(...), range(0x20, 0x7E)));

        if ($value === '' || strlen($value) > 512) {
            throw OAuthError::invalidRequest('The state is not 1 to 512 visible ASCII characters.');
        }

        $state = '';

        foreach (str_split($value) as $character) {
            $state .= $alphabet[$character] ?? throw OAuthError::invalidRequest('The state is not 1 to 512 visible ASCII characters.');
        }

        return $state;
    }

    /**
     * The request's parameters, each a single string.
     *
     * 🛑 A parameter sent twice, or as an array, is refused rather than one
     * copy being chosen (RFC 6749 §3.1: "Request and response parameters
     * MUST NOT be included more than once"). A server that picked one would
     * read a different request from the one a proxy or log saw.
     *
     * @return array<string, string>
     *
     * @throws OAuthError for a repeated or malformed parameter
     */
    public static function parameters(Request $request): array
    {
        $query = $request->server->get('QUERY_STRING');
        $raw = $request->isMethod('POST') ? $request->getContent() : (is_string($query) ? $query : '');
        $seen = [];

        foreach (explode('&', $raw) as $pair) {
            if ($pair === '') {
                continue;
            }

            $name = rawurldecode(str_replace('+', ' ', explode('=', $pair, 2)[0]));

            if (isset($seen[$name])) {
                throw OAuthError::invalidRequest('A parameter was sent more than once.');
            }

            $seen[$name] = true;
        }

        $parameters = [];

        foreach ($request->isMethod('POST') ? $request->request->all() : $request->query->all() as $name => $value) {
            if (! is_string($value) || strlen($value) > ($name === 'assertion' ? self::MAX_ASSERTION_BYTES : 4096)) {
                throw OAuthError::invalidRequest('A parameter is malformed.');
            }

            $parameters[(string) $name] = $value;
        }

        return $parameters;
    }
}
