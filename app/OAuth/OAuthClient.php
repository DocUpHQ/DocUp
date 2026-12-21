<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\OAuth;

/**
 * A client the authorization server knows (§8.24.11): by its Client ID
 * Metadata Document, or pre-registered by an organisation administrator.
 */
final readonly class OAuthClient
{
    /**
     * @param  string  $id  the `client_id`; a metadata document's URL, or a pre-registered id
     * @param  string  $name  what the consent screen calls it
     * @param  list<string>  $redirectUris  matched exactly (RFC 8252's loopback rule is the directory's)
     * @param  string|null  $secretHash  a pre-registered confidential client's secret, hashed; null for a public client
     */
    public function __construct(
        public string $id,
        public string $name,
        public array $redirectUris,
        public ?string $secretHash = null,
    ) {}

    /** Whether the client authenticates at the token endpoint. */
    public function isConfidential(): bool
    {
        return $this->secretHash !== null;
    }
}
