<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Artifacts\OpenApi;

/**
 * One API reference an artifact carries (§8.23.1), as ingest found it: the
 * `api_references` row's contents (§10.10) and the bundle to store.
 */
final readonly class BundledReference
{
    /** The leaf the bundle is stored and served at, beside the reference's page (§8.23.3). */
    public const string BUNDLE_LEAF = 'openapi.json';

    /**
     * @param  string  $name  `<name>` from `openapi/<name>.<ext>` (§8.23.1)
     * @param  string  $source  the document's path in the artifact, `openapi/` included
     * @param  string  $version  the `openapi` or `swagger` value, as a string
     * @param  string  $title  `info.title`, on one line, or the name when there is none
     * @param  int  $operations  operations under `paths`
     * @param  string  $bundle  the bundled document's JSON bytes
     * @param  list<string>  $findings  the advisory check's findings (§8.23.2)
     * @param  list<array<string, mixed>>  $nav  §8.23.10's nav fragment, in
     *                                           `NavFragment::normalise()`'s loose shape
     */
    public function __construct(
        public string $name,
        public string $source,
        public string $version,
        public string $title,
        public int $operations,
        public string $bundle,
        public array $findings = [],
        public array $nav = [],
        /**
         * The https origins the document's `servers` name (§8.23.7): offered
         * as "Try it out" suggestions, never allowed by themselves.
         *
         * @var list<string>
         */
        public array $servers = [],
    ) {}

    /** The reference's page, relative to the build: `html/openapi/<name>/index.html` (§8.23.3). */
    public function pagePath(): string
    {
        return 'html/openapi/'.$this->name.'/index.html';
    }

    /** The bundle's stored path, relative to the build: `html/openapi/<name>/openapi.json`. */
    public function bundlePath(): string
    {
        return 'html/openapi/'.$this->name.'/'.self::BUNDLE_LEAF;
    }

    /** The bundle's SHA-256, lowercase hex. */
    public function digest(): string
    {
        return hash('sha256', $this->bundle);
    }

    /** The bundle's size in bytes. */
    public function bytes(): int
    {
        return strlen($this->bundle);
    }
}
