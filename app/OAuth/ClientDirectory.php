<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\OAuth;

use App\Exceptions\OAuthError;
use App\Models\Organisation;

/**
 * Where the authorization server learns who a client is, and whether an
 * organisation lets its readers connect it (§8.24.11). {@see Clients} is the
 * product's; tests stand in their own.
 */
interface ClientDirectory
{
    /**
     * The client's identity, or null when it is unknown here. Says nothing
     * about approval: {@see self::isAllowed()} does.
     *
     * @throws OAuthError `temporarily_unavailable` when a known client cannot be checked just now
     */
    public function find(string $clientId, Organisation $organisation): ?OAuthClient;

    /**
     * 🛑 Whether an installation owner has blocked the client everywhere. Read
     * on every MCP request (§10.8: "a client blocked … 1 request").
     */
    public function isBlocked(string $clientId): bool;

    /**
     * 🛑 Whether the client may hold a connection to this organisation: not
     * blocked, and admitted by the organisation's policy and its
     * administrators' decision. Read when a token is issued and on every MCP
     * request, so a refusal takes effect at the next one.
     */
    public function isAllowed(string $clientId, Organisation $organisation): bool;
}
