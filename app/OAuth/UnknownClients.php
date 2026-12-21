<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\OAuth;

use App\Models\Organisation;

/**
 * The directory before any client can be registered: it knows none.
 *
 * Fails closed. Every authorization request answers `invalid_client`
 * until the clients ticket (RM-362) binds a directory that knows some.
 */
final readonly class UnknownClients implements ClientDirectory
{
    public function find(string $clientId, Organisation $organisation): ?OAuthClient
    {
        return null;
    }

    public function isBlocked(string $clientId): bool
    {
        return false;
    }
}
