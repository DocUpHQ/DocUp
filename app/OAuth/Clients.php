<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\OAuth;

use App\Models\Organisation;

/**
 * §8.24.11's client directory: a metadata document's URL, or an identifier
 * this organisation registered. There is no third way in, and no
 * registration endpoint (§18.31).
 */
final readonly class Clients implements ClientDirectory
{
    /**
     * @param  MetadataDocuments  $documents  clients that publish who they are
     * @param  RegisteredClients  $registered  clients an administrator registered
     * @param  ClientBlocks  $blocks  the installation's refusals
     * @param  ClientApprovals  $approvals  the organisation's policy and decisions
     */
    public function __construct(
        private MetadataDocuments $documents,
        private RegisteredClients $registered,
        private ClientBlocks $blocks,
        private ClientApprovals $approvals,
    ) {}

    public function find(string $clientId, Organisation $organisation): ?OAuthClient
    {
        return str_starts_with($clientId, 'https://')
            ? $this->documents->find($clientId)
            : $this->registered->find($clientId, $organisation);
    }

    public function isBlocked(string $clientId): bool
    {
        return $this->blocks->covers($clientId);
    }

    public function isAllowed(string $clientId, Organisation $organisation): bool
    {
        if ($this->blocks->covers($clientId)) {
            return false;
        }

        // An administrator created a registered client, which is the approval.
        return str_starts_with($clientId, 'https://')
            ? $this->approvals->admits($clientId, $organisation)
            : $this->registered->find($clientId, $organisation) !== null;
    }
}
