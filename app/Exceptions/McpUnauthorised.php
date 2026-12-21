<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Exceptions;

/**
 * No usable credential on an MCP request: the 401 that names, in
 * `WWW-Authenticate`, where a client finds out how to get one (§8.24.10).
 *
 * Two cases and no more. A missing token gets no `error`, as RFC 6750 §3.1
 * asks; anything presented that is not a valid token for this endpoint is
 * `invalid_token`, whatever was wrong with it, so the answer says nothing
 * about which tokens exist elsewhere.
 */
final class McpUnauthorised extends \RuntimeException
{
    /** @param  string|null  $error  RFC 6750's error code, or null when nothing was presented */
    private function __construct(public readonly ?string $error)
    {
        parent::__construct($error ?? 'missing');
    }

    /** No `Authorization` header, and anonymous agents are not allowed. */
    public static function missing(): self
    {
        return new self(null);
    }

    /** A header that holds no valid token for this endpoint. */
    public static function invalid(): self
    {
        return new self('invalid_token');
    }
}
