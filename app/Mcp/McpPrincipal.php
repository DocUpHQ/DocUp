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
     * @param  string|null  $client  a grant's application, by its `client_id`
     * @param  bool  $groupsVouched  whether the reader's groups count (§8.24.12)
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
        public ?string $client = null,
        public bool $groupsVouched = true,
    ) {}

    /** The anonymous principal of one organisation's endpoint. */
    public static function anonymous(string $organisationId): self
    {
        return new self(McpPrincipalKind::Anonymous, $organisationId, 'anonymous');
    }

    /**
     * Who is behind the request, for limits and rollups (§8.24.14, §8.24.15).
     *
     * 🛑 The person and not the grant: somebody who connects five agents, or
     * connects one five times, is one principal. Counting grants would give
     * them five allowances, and would let one person's searches pass
     * §8.17.5's k-anonymity threshold alone.
     *
     * @return array{0: string, 1: string|null} `agent_usage_hourly`'s
     *                                          `principal_kind`, and raw 16 bytes; null for an anonymous agent
     */
    public function person(): array
    {
        if ($this->userId !== null) {
            return ['user', $this->userId];
        }

        if ($this->readerIdentityId !== null) {
            return ['reader_identity', $this->readerIdentityId];
        }

        if ($this->kind === McpPrincipalKind::Anonymous) {
            return ['anonymous', null];
        }

        $id = hex2bin(substr($this->subject, (int) strpos($this->subject, ':') + 1));

        return [$this->kind === McpPrincipalKind::ReaderToken ? 'reader_token' : 'grant', $id === false ? null : $id];
    }

    /** {@see person()} as one string: stable, and never a credential or an e-mail address. */
    public function key(): string
    {
        [$kind, $id] = $this->person();

        return $kind.':'.bin2hex((string) $id);
    }
}
