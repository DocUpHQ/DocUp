<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\OAuth;

/**
 * A validated authorization request waiting for its reader (§8.24.8), as
 * {@see PendingAuthorizations} read it.
 */
final readonly class PendingAuthorization
{
    /**
     * @param  string  $id  raw 16 bytes
     * @param  string  $organisationId  raw 16 bytes
     * @param  string  $clientId  the client's `client_id`
     * @param  string  $redirectUri  the registered redirect, exactly
     * @param  string|null  $state  VSCHAR only, echoed unchanged
     * @param  string  $codeChallenge  RFC 7636 S256
     * @param  string  $resource  RFC 8707: the endpoint
     * @param  string  $issuer  RFC 9207 `iss`, as at the request
     * @param  AuthorizingReader|null  $reader  set once a binding vouched for the reader and this browser claimed it
     */
    public function __construct(
        public string $id,
        public string $organisationId,
        public string $clientId,
        public string $redirectUri,
        public ?string $state,
        public string $codeChallenge,
        public string $resource,
        public string $issuer,
        public ?AuthorizingReader $reader,
    ) {}

    /**
     * The client's redirect with an answer, `state` and `iss`, as
     * {@see AuthorizationRequest::redirectTo()} builds every one.
     *
     * @param  array<string, string>  $answer
     */
    public function redirect(array $answer): string
    {
        return AuthorizationRequest::redirectTo($this->redirectUri, $answer, $this->state, $this->issuer);
    }
}
