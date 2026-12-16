<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Source\Hosting;

use App\Source\Provider;
use App\Source\RepositoryUrl;
use App\Source\SourceRefused;

/**
 * One repository a credential can reach, as the provider describes it
 * (§8.3.7).
 *
 * 🛑 Everything here came from somebody else's server. {@see read()} is the
 * one way to make one, and what does not fit is refused there rather than
 * passed on for a template to escape. The clone URL is not taken from the
 * answer at all: it is built from the host the credential belongs to and a
 * path that has been checked, so a provider that has been taken over cannot
 * point an installation, and the credential that goes with it, at another
 * server.
 */
final readonly class ListedRepository
{
    /** Longer than any provider's limit for a repository's path. */
    private const int MAX_PATH = 400;

    private const int MAX_DESCRIPTION = 300;

    private function __construct(
        public string $id,
        public string $fullName,
        public string $cloneUrl,
        public bool $private,
        public bool $archived,
        public ?string $defaultBranch,
        public ?string $description,
    ) {}

    /**
     * Read one entry of a provider's answer, or null when it is not one.
     *
     * @param  string  $host  the credential's host
     * @param  mixed  $id  the provider's stable identifier (§8.3.8)
     * @param  mixed  $fullName  `owner/name`, shown to the operator
     * @param  string|null  $clonePath  the path git clones, when it is not the name
     */
    public static function read(
        Provider $provider,
        string $host,
        mixed $id,
        mixed $fullName,
        bool $private,
        bool $archived = false,
        mixed $defaultBranch = null,
        mixed $description = null,
        ?string $clonePath = null,
    ): ?self {
        $canonicalId = is_int($id) || is_string($id) ? $provider->canonicaliseIdentifier((string) $id) : null;

        if ($canonicalId === null || ! is_string($fullName) || ! self::isPath($fullName)) {
            return null;
        }

        try {
            // §8.3.4's own rules, so nothing is listed that connecting refuses.
            $url = RepositoryUrl::parse('https://'.$host.'/'.($clonePath ?? $fullName).'.git');
        } catch (SourceRefused) {
            return null;
        }

        return new self(
            id: $canonicalId,
            fullName: $fullName,
            cloneUrl: $url->canonical,
            private: $private,
            archived: $archived,
            defaultBranch: self::text($defaultBranch, 255),
            description: self::text($description, self::MAX_DESCRIPTION),
        );
    }

    /** Whether this is `segment/segment…`, with nothing in it a URL or a shell would read. */
    public static function isPath(string $path): bool
    {
        if (strlen($path) > self::MAX_PATH || preg_match('#^[A-Za-z0-9_.~-]+(?:/[A-Za-z0-9_.~-]+)+$#D', $path) !== 1) {
            return false;
        }

        return array_intersect(explode('/', $path), ['.', '..']) === [];
    }

    /**
     * A line of text for a person to read: one line, bounded, and without the
     * characters that reorder or hide the text around them.
     */
    private static function text(mixed $value, int $limit): ?string
    {
        if (! is_string($value) || ! mb_check_encoding($value, 'UTF-8')) {
            return null;
        }

        $line = trim((string) preg_replace('/[\p{C}\p{Z}]+/u', ' ', $value));

        return $line === '' ? null : mb_substr($line, 0, $limit);
    }
}
