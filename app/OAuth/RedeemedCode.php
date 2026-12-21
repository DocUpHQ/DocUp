<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\OAuth;

/** An authorization code that was spent, and what it was bound to (§8.24.10). */
final readonly class RedeemedCode
{
    /**
     * @param  string  $id  raw 16 bytes
     * @param  string  $organisationId  raw 16 bytes
     * @param  string|null  $bindingId  raw 16 bytes (§8.12.1); null for a DocUp user
     * @param  string|null  $subjectHash  raw 32 bytes (§8.12.1); null for a DocUp user
     * @param  string|null  $readerIdentityId  raw 16 bytes
     * @param  string|null  $userId  raw 16 bytes
     * @param  int|null  $sessionSeconds  an external binding's reader-session lifetime
     */
    public function __construct(
        public string $id,
        public string $organisationId,
        public string $clientId,
        public string $resource,
        public ?string $bindingId,
        public ?string $subjectHash,
        public ?string $readerIdentityId,
        public ?string $userId,
        public ?int $sessionSeconds,
    ) {}

    /** From an `oauth_authorization_codes` row. */
    public static function fromRow(\stdClass $row): self
    {
        return new self(
            id: (string) $row->id,
            organisationId: (string) $row->organisation_id,
            clientId: (string) $row->client,
            resource: (string) $row->resource,
            bindingId: is_string($row->binding_id) ? $row->binding_id : null,
            subjectHash: is_string($row->subject_hash) ? $row->subject_hash : null,
            readerIdentityId: is_string($row->reader_identity_id) ? $row->reader_identity_id : null,
            userId: is_string($row->user_id) ? $row->user_id : null,
            sessionSeconds: is_numeric($row->session_seconds) ? (int) $row->session_seconds : null,
        );
    }
}
