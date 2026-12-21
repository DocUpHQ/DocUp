<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\OAuth;

/**
 * What a `client_id` is (§8.24.11): a Client ID Metadata Document's `https`
 * URL, or an identifier an administrator's registration was given.
 */
final class ClientIdentifier
{
    public const int MAX_LENGTH = 2048;

    /**
     * Whether this is a URL a metadata document may live at.
     *
     * The draft's rules for a client identifier URL: `https`, a host and a
     * path, and no fragment, credentials or dot segments, any of which would
     * give one document several names to approve or block.
     */
    public static function isMetadataUrl(string $clientId): bool
    {
        if (strlen($clientId) > self::MAX_LENGTH || ! str_starts_with($clientId, 'https://')
            || preg_match('/[\x00-\x20\x7f-\xff\\\\]/', $clientId) === 1) {
            return false;
        }

        $parts = parse_url($clientId);

        if (! is_array($parts) || ($parts['host'] ?? '') === '' || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['fragment']) || str_ends_with($clientId, '#') || $parts['host'] !== strtolower($parts['host'])) {
            return false;
        }

        $path = $parts['path'] ?? '';

        return $path !== '' && $path !== '/' && array_intersect(explode('/', rawurldecode($path)), ['.', '..']) === [];
    }

    /** The host a reader should recognise, or null for a pre-registered client. */
    public static function host(string $clientId): ?string
    {
        $host = str_starts_with($clientId, 'https://') ? parse_url($clientId, PHP_URL_HOST) : null;

        return is_string($host) && $host !== '' ? strtolower($host) : null;
    }
}
