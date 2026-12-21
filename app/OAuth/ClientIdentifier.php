<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\OAuth;

use App\Egress\HardenedEgressClient;

/**
 * What a `client_id` is (§8.24.11): a Client ID Metadata Document's `https`
 * URL, or an identifier an administrator's registration was given.
 */
final class ClientIdentifier
{
    public const int MAX_LENGTH = 2048;

    /** RFC 3986's characters for a path and a query, and `%` for the escapes. */
    private const string URL_CHARACTERS = "abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789-._~!$&'()*+,;=:@%/?";

    private const string HOST_CHARACTERS = 'abcdefghijklmnopqrstuvwxyz0123456789.-';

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
        $host = is_array($parts) ? self::only($parts['host'] ?? '', self::HOST_CHARACTERS) : null;

        if (! is_array($parts) || $host === null || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
            return null;
        }

        $path = self::only($parts['path'] ?? '', self::URL_CHARACTERS);
        $query = isset($parts['query']) ? self::only($parts['query'], self::URL_CHARACTERS) : '';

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

        return is_string($given) && strlen($given) <= 253 ? self::only(strtolower($given), self::HOST_CHARACTERS) : null;
    }

    /** The value, character by character from an alphabet, or null when it is empty or has any other. */
    private static function only(string $value, string $characters): ?string
    {
        $alphabet = str_split($characters);
        $alphabet = array_combine($alphabet, $alphabet);
        $built = '';

        foreach (str_split($value) as $character) {
            if (! isset($alphabet[$character])) {
                return null;
            }

            $built .= $alphabet[$character];
        }

        return $built === '' ? null : $built;
    }
}
