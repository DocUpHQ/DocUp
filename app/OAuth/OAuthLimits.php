<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\OAuth;

/**
 * §8.24.15's `oauth_authorize` and `oauth_token` limiters (§9.3.5).
 *
 * Per address, because both endpoints are reached before anyone is
 * authenticated; the token endpoint also per client, from the unverified
 * `client_id`, so a flood across addresses at one client still trips.
 * Generous next to any honest client: an agent authorises once and
 * refreshes at most once an hour.
 */
final class OAuthLimits
{
    public const int AUTHORIZE_PER_ADDRESS_PER_MINUTE = 30;

    public const int TOKEN_PER_ADDRESS_PER_MINUTE = 60;

    public const int TOKEN_PER_CLIENT_PER_MINUTE = 120;

    /**
     * §8.24.15's `mcp_anonymous`: an agent with no sign-in, per address. An
     * agent's search-then-fetch is a handful of calls; sixty a minute is a
     * busy one, and a crawler that wants more has to sign in.
     */
    public const int MCP_ANONYMOUS_PER_ADDRESS_PER_MINUTE = 60;
}
