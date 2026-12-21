<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\OAuth;

use App\Models\Organisation;

/**
 * Where the authorization server learns who a client is (§8.24.11).
 *
 * The clients ticket (RM-362) implements it: Client ID Metadata Documents
 * through the hardened egress client, pre-registered clients, approvals and
 * blocks. Until then {@see UnknownClients} knows no client, so no
 * authorization can start and no token can be issued.
 */
interface ClientDirectory
{
    /** The client, as this organisation may use it, or null when it is unknown or not usable here. */
    public function find(string $clientId, Organisation $organisation): ?OAuthClient;

    /**
     * 🛑 Whether an installation owner has blocked the client everywhere. Read
     * on every MCP request (§10.8: "a client blocked … 1 request").
     */
    public function isBlocked(string $clientId): bool;
}
