<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\OAuth;

use App\Models\Organisation;

/**
 * An authorization request that passed every check (§8.24.10): a known
 * client, its exact redirect, PKCE S256, `docs:read` and an enabled endpoint
 * as `resource`. Sign-in and consent (RM-361, RM-362) start from this.
 */
final readonly class AuthorizationRequest
{
    /**
     * @param  string  $issuer  RFC 9207's `iss`, returned on every response
     * @param  string|null  $state  echoed unchanged
     * @param  string  $codeChallenge  RFC 7636 S256
     * @param  string  $resource  RFC 8707: the endpoint the grant will reach
     */
    public function __construct(
        public Organisation $organisation,
        public OAuthClient $client,
        public string $redirectUri,
        public ?string $state,
        public string $codeChallenge,
        public string $resource,
        public string $issuer,
    ) {}

    /**
     * The client's redirect with an answer appended, plus `state` and `iss`.
     *
     * @param  array<string, string>  $answer  `code`, or `error` and `error_description`
     */
    public function redirect(array $answer): string
    {
        return self::redirectTo($this->redirectUri, $answer, $this->state, $this->issuer);
    }

    /**
     * 🛑 RFC 9207: `iss` on success and on error alike, so a client that
     * talks to several servers can refuse an answer from the wrong one.
     *
     * 🛑 Every caller passes a redirect taken from the client's
     * registration after an exact match ({@see AuthorizationRequests}),
     * never the request's copy. What the request supplies (`state`) is
     * appended only as an RFC 3986 percent-encoded query parameter, which
     * cannot change the scheme, host or path the browser goes to.
     * `OAuthAuthorizationCodeTest::test_a_hostile_state_cannot_move_the_redirect`
     * is the evidence.
     *
     * @param  array<string, string>  $answer
     */
    public static function redirectTo(string $redirectUri, array $answer, ?string $state, string $issuer): string
    {
        if ($state !== null) {
            $answer['state'] = $state;
        }

        $answer['iss'] = $issuer;

        $query = [];

        foreach ($answer as $name => $value) {
            $query[] = rawurlencode($name).'='.rawurlencode($value);
        }

        return $redirectUri.(str_contains($redirectUri, '?') ? '&' : '?').implode('&', $query);
    }
}
