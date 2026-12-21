<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Mcp;

use App\Enums\McpPrincipalKind;

/**
 * Who an MCP request is made as (§8.24.8), within one organisation.
 *
 * Carries no decision. What the principal may read is `EffectiveAccess`'s
 * question, asked per item (§8.24.7); this only says who is asking, and where
 * the asking is bounded before any rule is read.
 */
final readonly class McpPrincipal
{
    /**
     * @param  McpPrincipalKind  $kind  which of §8.24.8's three
     * @param  string  $organisationId  raw 16 bytes: the endpoint's organisation, never another
     * @param  string  $subject  a stable, non-secret identifier for this
     *                           principal, for cursor binding and logs; never
     *                           an e-mail address (§8.12.1)
     * @param  string|null  $projectId  raw 16 bytes: a reader token's own
     *                                  project, the only one it reaches
     * @param  string|null  $bearer  🛑 the presented token, held for this
     *                               request only so the reader can be
     *                               established through the same drivers a
     *                               documentation origin uses. Never logged,
     *                               never stored, never in a cursor
     * @param  string|null  $userId  raw 16 bytes: a grant's DocUp user (§8.24.8)
     * @param  string|null  $readerIdentityId  raw 16 bytes: a grant's reader identity (§8.24.8)
     */
    public function __construct(
        public McpPrincipalKind $kind,
        public string $organisationId,
        public string $subject,
        public ?string $projectId = null,
        #[\SensitiveParameter]
        public ?string $bearer = null,
        public ?string $userId = null,
        public ?string $readerIdentityId = null,
    ) {}

    /** The anonymous principal of one organisation's endpoint. */
    public static function anonymous(string $organisationId): self
    {
        return new self(McpPrincipalKind::Anonymous, $organisationId, 'anonymous');
    }
}
