<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\OAuth;

/**
 * The reader on whose behalf a client is being authorised (§8.24.8): a
 * reader identity, `(binding_id, subject_hash)`, never a dashboard user's
 * roles (§19/60).
 */
final readonly class AuthorizingReader
{
    /**
     * @param  string  $bindingId  raw 16 bytes
     * @param  string  $subjectHash  raw 32 bytes (§8.12.1)
     * @param  string|null  $readerIdentityId  raw 16 bytes, once provisioned
     * @param  string|null  $userId  raw 16 bytes, the DocUp user where there is one
     * @param  int|null  $sessionSeconds  🛑 an external binding's reader-session
     *                                    lifetime, which caps the grant (§8.24.10)
     */
    public function __construct(
        public string $bindingId,
        public string $subjectHash,
        public ?string $readerIdentityId = null,
        public ?string $userId = null,
        public ?int $sessionSeconds = null,
    ) {}
}
