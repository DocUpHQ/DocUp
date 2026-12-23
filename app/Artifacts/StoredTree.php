<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Artifacts;

use App\Artifacts\OpenApi\OpenApiIngest;

/**
 * A stored build's tree as an archive to ingest again: chrome re-ingest
 * (§8.15.4) and a fragment-cache hit (§8.5.19).
 *
 * 🛑 One rule for both (RM-552). The cache hit copied `html/` alone, so the
 * new build lost its PDF, EPUB, zip, navigation and API references while
 * reporting success, and a build with API references failed on the pages
 * DocUp had written under `html/openapi/`. Re-ingest already knew what to
 * leave out; this is that knowledge, in one place.
 *
 * Read one file at a time (RM-551): the whole tree as strings, up to 5 GB,
 * ended the process with an error nothing could catch.
 */
final class StoredTree
{
    /**
     * DocUp's own records under a build's prefix, and the pages ingest writes
     * itself from the OpenAPI sources it copies. Everything else is the
     * build's output, of every format, and is copied.
     */
    private const array EXCLUDED_PREFIXES = ['manifest/', 'provenance/', OpenApiIngest::RESERVED];

    /**
     * The keys to copy, by archive path, in archive order.
     *
     * @param  string  $prefix  the build's storage prefix
     * @param  bool  $indexGenerated  §8.23.3: `html/index.html` was written by
     *                                DocUp from the references, so it is
     *                                written again rather than copied
     * @return array<string, string> archive path => storage key
     */
    public static function keys(ArtifactStore $store, string $prefix, bool $indexGenerated): array
    {
        $keys = [];

        foreach ($store->list($prefix) as $key) {
            $relative = ltrim(substr($key, strlen($prefix)), '/');

            // `provenance.json` is the old build's record, at the prefix's root (§8.5.24).
            if ($relative === '' || $relative === 'provenance.json' || self::isExcluded($relative)) {
                continue;
            }

            if ($relative === 'html/index.html' && $indexGenerated) {
                continue;
            }

            $keys[$relative] = $key;
        }

        ksort($keys);

        return $keys;
    }

    /**
     * Each file's bytes, read when the archive writer asks for it.
     *
     * @param  array<string, string>  $keys  from {@see self::keys()}
     * @return \Generator<string, string>
     */
    public static function contents(ArtifactStore $store, array $keys): \Generator
    {
        foreach ($keys as $relative => $key) {
            $contents = $store->get($key);

            if ($contents !== null) {
                yield $relative => $contents;
            }
        }
    }

    private static function isExcluded(string $relative): bool
    {
        foreach (self::EXCLUDED_PREFIXES as $excluded) {
            if (str_starts_with($relative, $excluded)) {
                return true;
            }
        }

        return false;
    }
}
