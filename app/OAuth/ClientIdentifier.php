<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\OAuth;

use App\Egress\HardenedEgressClient;
use App\Support\Alphabet;

/**
 * What a `client_id` is (§8.24.11): a Client ID Metadata Document's `https`
 * URL, or an identifier an administrator's registration was given.
 */
final class ClientIdentifier
{
    public const int MAX_LENGTH = 2048;

    /**
     * The URL a metadata document may live at, or null.
     *
     * The draft's rules for a client identifier URL: `https`, a host and a
     * path, and no fragment, credentials or dot segments, any of which would
     * give one document several names to approve or block.
     *
     * 🛑 Rebuilt and compared, never passed through: a stranger wrote it and
     * DocUp fetches it. The scheme is this literal, so no other can reach
     * the wire, and a character no URL has makes it no URL. Which addresses
     * may be fetched is {@see HardenedEgressClient}'s to decide.
     */
    public static function metadataUrl(string $clientId): ?string
    {
        $parts = strlen($clientId) <= self::MAX_LENGTH && str_starts_with($clientId, 'https://') ? parse_url($clientId) : false;
        $host = is_array($parts) ? Alphabet::only($parts['host'] ?? '', Alphabet::HOST) : null;

        if (! is_array($parts) || $host === null || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
            return null;
        }

        $path = Alphabet::only($parts['path'] ?? '', Alphabet::URL);
        $query = isset($parts['query']) ? Alphabet::only($parts['query'], Alphabet::URL) : '';

        if ($path === null || $query === null || $path === '/' || array_intersect(explode('/', rawurldecode($path)), ['.', '..']) !== []) {
            return null;
        }

        $url = 'https://'.$host.(isset($parts['port']) ? ':'.(int) $parts['port'] : '').$path.($query === '' ? '' : '?'.$query);

        return hash_equals($url, $clientId) ? $url : null;
    }

    /** Whether this is a URL a metadata document may live at. */
    public static function isMetadataUrl(string $clientId): bool
    {
        return self::metadataUrl($clientId) !== null;
    }

    /**
     * The host a reader should recognise, or null for a pre-registered client.
     *
     * 🛑 Rebuilt from a hostname's own alphabet and never copied: a stranger
     * wrote the URL, and its host is put on the consent screen, in the
     * administrators' mail and in a webhook. A character no hostname has
     * makes it no host at all.
     */
    public static function host(string $clientId): ?string
    {
        $given = str_starts_with($clientId, 'https://') ? parse_url($clientId, PHP_URL_HOST) : null;

        return is_string($given) && strlen($given) <= 253 ? Alphabet::only(strtolower($given), Alphabet::HOST) : null;
    }
}
