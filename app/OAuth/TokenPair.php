<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\OAuth;

/** What the token endpoint returns: the only time either secret exists in clear (§9.1.4). */
final readonly class TokenPair
{
    /**
     * @param  string  $accessToken  opaque, 256 CSPRNG bits
     * @param  string|null  $refreshToken  opaque, rotated on every use; null where
     *                                     the client asks its identity provider again (§8.24.12)
     * @param  int  $expiresIn  seconds until the access token expires
     * @param  string  $grantId  raw 16 bytes; never in the response
     */
    public function __construct(
        #[\SensitiveParameter]
        public string $accessToken,
        #[\SensitiveParameter]
        public ?string $refreshToken,
        public int $expiresIn,
        public string $grantId,
    ) {}

    /**
     * RFC 6749 §5.1's response body.
     *
     * @return array{access_token: string, token_type: string, expires_in: int, refresh_token?: string, scope: string}
     */
    public function toResponse(): array
    {
        return [
            'access_token' => $this->accessToken,
            'token_type' => 'Bearer',
            'expires_in' => $this->expiresIn,
            'scope' => AuthorizationRequests::SCOPE,
        ] + ($this->refreshToken === null ? [] : ['refresh_token' => $this->refreshToken]);
    }
}
