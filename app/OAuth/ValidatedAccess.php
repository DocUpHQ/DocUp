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
     * @param  string  $bindingId  raw 16 bytes (§8.12.1)
     * @param  string  $subjectHash  raw 32 bytes (§8.12.1)
     * @param  string|null  $readerIdentityId  raw 16 bytes
     */
    public function __construct(
        public string $grantId,
        public string $clientId,
        public string $bindingId,
        public string $subjectHash,
        public ?string $readerIdentityId,
    ) {}
}
