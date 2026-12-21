<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Exceptions;

use App\Mcp\Protocol;

/**
 * A JSON-RPC error the MCP server answers with, and the HTTP status it goes
 * out under in revision 2026-07-28. A 2025-11-25 client reads an error from a
 * 200, as that revision's clients do; the controller decides which.
 *
 * 🛑 One constructor for "not found", {@see self::notFound()}, and every
 * refusal that must not say whether something exists goes through it
 * (§8.24.7): a denied, hidden and nonexistent item answer with the same code,
 * the same message and no data, so no test can tell them apart.
 */
final class McpError extends \RuntimeException
{
    /**
     * @param  int  $rpcCode  the JSON-RPC error code
     * @param  int  $httpStatus  the status the response goes out under
     * @param  array<string, mixed>|null  $data  the error's `data`, when it has any
     */
    public function __construct(
        public readonly int $rpcCode,
        string $message,
        public readonly int $httpStatus = 400,
        public readonly ?array $data = null,
    ) {
        parent::__construct($message);
    }

    /** §8.24.7's one "not found", for denied, hidden and nonexistent alike. */
    public static function notFound(): self
    {
        return new self(Protocol::INVALID_PARAMS, 'Not found.', 400);
    }

    /** Arguments the method does not accept. */
    public static function invalidParams(string $message): self
    {
        return new self(Protocol::INVALID_PARAMS, $message, 400);
    }

    /** A transport header that disagrees with the body. */
    public static function headerMismatch(string $message): self
    {
        return new self(Protocol::HEADER_MISMATCH, $message, 400);
    }

    /** A revision DocUp does not speak, naming the ones it does. */
    public static function unsupportedVersion(string $offered): self
    {
        return new self(
            Protocol::UNSUPPORTED_PROTOCOL_VERSION,
            'Unsupported protocol version.',
            400,
            ['supported' => Protocol::REVISIONS, 'requested' => $offered],
        );
    }

    /** A method DocUp does not offer. */
    public static function methodNotFound(string $method): self
    {
        return new self(Protocol::METHOD_NOT_FOUND, 'Method not found: '.substr($method, 0, 80), 404);
    }

    /** A message that is not a JSON-RPC request this server answers. */
    public static function invalidRequest(string $message): self
    {
        return new self(Protocol::INVALID_REQUEST, $message, 400);
    }
}
