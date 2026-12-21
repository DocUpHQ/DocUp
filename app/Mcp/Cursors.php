<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Mcp;

use App\Exceptions\McpError;

/**
 * §8.24.5: "Cursors are opaque, bound to the principal and the query, and
 * refused from anybody else."
 *
 * A cursor is a position and an HMAC over the position, the organisation, the
 * principal, the purpose and a digest of the query, keyed from the
 * application key. Nothing in it names a page or a total, so a cursor tells
 * its holder nothing it did not already have; replayed by another principal,
 * with another query or for another purpose, it fails verification and is
 * answered like any invalid argument.
 */
final readonly class Cursors
{
    /** Issue a cursor for an offset. */
    public static function issue(McpCall $call, string $purpose, string $query, int $offset): string
    {
        $payload = (string) $offset;

        return self::encode($payload).'.'.self::encode(self::mac($call, $purpose, $query, $payload));
    }

    /**
     * The offset a cursor carries, or 0 for no cursor.
     *
     * @throws McpError for a cursor this principal did not receive for this query
     */
    public static function offset(?string $cursor, McpCall $call, string $purpose, string $query): int
    {
        if ($cursor === null) {
            return 0;
        }

        [$payload, $mac] = array_pad(explode('.', $cursor, 2), 2, '');
        $payload = self::decode($payload);
        $mac = self::decode($mac);

        if ($payload === null || $mac === null || ! hash_equals(self::mac($call, $purpose, $query, $payload), $mac) || ! ctype_digit($payload)) {
            throw McpError::invalidParams('Invalid cursor.');
        }

        return (int) $payload;
    }

    private static function mac(McpCall $call, string $purpose, string $query, string $payload): string
    {
        $key = hash_hmac('sha256', 'docup.mcp.cursor', (string) config('app.key'), true);

        return hash_hmac('sha256', implode("\0", [
            bin2hex($call->organisation->id),
            $call->principal->subject,
            $purpose,
            hash('sha256', $query),
            $payload,
        ]), $key, true);
    }

    private static function encode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private static function decode(string $text): ?string
    {
        if ($text === '' || preg_match('/^[A-Za-z0-9_-]+$/', $text) !== 1) {
            return null;
        }

        $decoded = base64_decode(strtr($text, '-_', '+/'), true);

        return $decoded === false ? null : $decoded;
    }
}
