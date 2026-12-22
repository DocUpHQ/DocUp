<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\OAuth;

/** An access token that passed §8.24.10's checks on this request. */
final readonly class ValidatedAccess
{
    /**
     * @param  string  $grantId  raw 16 bytes
     * @param  string|null  $bindingId  raw 16 bytes (§8.12.1); null for a DocUp user
     * @param  string|null  $subjectHash  raw 32 bytes (§8.12.1); null for a DocUp user
     * @param  string|null  $readerIdentityId  raw 16 bytes
     * @param  string|null  $userId  raw 16 bytes, the DocUp user where there is one
     * @param  bool  $groupsVouched  whether the reader's groups count for this grant (§8.24.12)
     */
    public function __construct(
        public string $grantId,
        public string $clientId,
        public ?string $bindingId,
        public ?string $subjectHash,
        public ?string $readerIdentityId,
        public ?string $userId = null,
        public bool $groupsVouched = true,
    ) {}
}
