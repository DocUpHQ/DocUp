<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Enums;

/**
 * §9.3.5's named limiters, as far as §8.24.15 adds them.
 *
 * An enum, so a limiter's name, its default, its environment variable and its
 * meaning are one declaration: `docup:limits`, the configuration reference and
 * the code that refuses a request cannot each have their own.
 */
enum LimiterName: string
{
    /** One person, access token or grant, in one organisation. */
    case McpPrincipal = 'mcp_principal';

    /** One AI application, across everybody who connected it in one organisation. */
    case McpClient = 'mcp_client';

    /** An agent with no sign-in, per address. */
    case McpAnonymous = 'mcp_anonymous';

    /** The authorization, continue and consent pages, per address. */
    case OAuthAuthorize = 'oauth_authorize';

    /** The token and revocation endpoints, per address. */
    case OAuthToken = 'oauth_token';

    /** The token and revocation endpoints, per unverified `client_id`. */
    case OAuthTokenClient = 'oauth_token_client';

    /**
     * §9.3.5 (RM-511): a reader's sign-in pages and callbacks on the
     * dashboard host, per address. Every refused callback wrote a permanent
     * audit row and took its chain's lock, and an LDAP page took one guess
     * per username without end.
     */
    case ReaderSignIn = 'reader_sign_in';

    /**
     * Requests a minute when neither the operator nor an override says.
     *
     * Generous next to any honest client. An agent's search-then-fetch is a
     * handful of calls, and it authorises once and refreshes at most hourly.
     */
    public function default(): int
    {
        return match ($this) {
            self::McpPrincipal, self::OAuthTokenClient => 120,
            // Everybody in an organisation may use the same application.
            self::McpClient => 1_200,
            self::McpAnonymous, self::OAuthToken, self::ReaderSignIn => 60,
            self::OAuthAuthorize => 30,
        };
    }

    /** The environment variable that changes the default for the installation. */
    public function variable(): string
    {
        return 'DOCUP_LIMIT_'.strtoupper($this->value);
    }

    /** What is counted, for `docup:limits`. */
    public function describe(): string
    {
        return match ($this) {
            self::McpPrincipal => 'agent requests by one person or access token',
            self::McpClient => 'agent requests through one application',
            self::McpAnonymous => 'agent requests without a sign-in, from one address',
            self::OAuthAuthorize => 'sign-in and consent pages, from one address',
            self::OAuthToken => 'token requests, from one address',
            self::OAuthTokenClient => 'token requests naming one application',
            self::ReaderSignIn => 'reader sign-in pages and callbacks, from one address',
        };
    }
}
