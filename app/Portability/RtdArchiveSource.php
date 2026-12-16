<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Portability;

/**
 * A Read the Docs import read from captured JSON on disk.
 *
 * The layout is one file per resource per project, named for the slug:
 *
 * ```
 * <dir>/pip.project.json
 * <dir>/pip.versions.json
 * <dir>/pip.redirects.json
 * <dir>/pip.subprojects.json
 * <dir>/pip.translations.json
 * ```
 *
 * Flat and slug-prefixed rather than nested, because subprojects and
 * translations are *projects* whose own resources have to be addressable, and
 * a directory per project would make the capture of a four-subproject estate
 * twenty directories deep in the operator's downloads folder for no gain.
 *
 * 🛑 **A capture directory is untrusted data and is treated as such.**
 * The operator saved it, and may have edited it, copied it between machines,
 * or been handed it — so:
 *
 *  - the slug is checked against {@see RtdSlug} **before** it reaches a path,
 *    so no filename can be `../../.env`;
 *  - the content is `json_decode`d and nothing else — there is no PHP
 *    deserialisation anywhere on this path;
 *  - a file that is absent, unreadable or not an array is a refusal naming the
 *    file, not a silently empty import. An import that quietly found no
 *    redirects is worse than one that stopped: the operator points their DNS
 *    at it and finds out from readers.
 */
final readonly class RtdArchiveSource implements RtdSource
{
    /** @param  string  $directory  where the captured JSON lies, one file per resource per project */
    public function __construct(private string $directory) {}

    public function describe(): string
    {
        return 'capture at '.$this->directory;
    }

    public function project(string $slug): RtdProject
    {
        $payload = $this->read($slug, 'project');

        return RtdProject::fromApi($payload);
    }

    public function versions(string $slug): array
    {
        $out = [];

        foreach ($this->rows($slug, 'versions') as $row) {
            $out[] = RtdVersion::fromApi($row);
        }

        return $out;
    }

    public function redirects(string $slug): ?array
    {
        // Read the Docs' own refusal, saved as it was given.
        if (array_keys($this->read($slug, 'redirects')) === ['detail']) {
            return null;
        }

        return array_map(RtdRedirect::fromApi(...), $this->rows($slug, 'redirects'));
    }

    public function subprojects(string $slug): array
    {
        $out = [];

        foreach ($this->rows($slug, 'subprojects') as $row) {
            $out[] = RtdSubproject::fromApi($row);
        }

        return $out;
    }

    public function translations(string $slug): array
    {
        $out = [];

        foreach ($this->rows($slug, 'translations') as $row) {
            $out[] = RtdProject::fromApi($row);
        }

        return $out;
    }

    /**
     * The rows of a captured collection.
     *
     * 🛑 Accepts both the paginated envelope and a bare list, because the two
     * are what an operator will have: a saved `curl` response is the
     * envelope with its `results` key, and several pages joined by hand are a
     * list.
     *
     * Anything else is refused. A saved error page is an object too, and read
     * as a list it would be a project with no versions.
     *
     * @return list<array<string, mixed>>
     *
     * @throws PortabilityRefused
     */
    private function rows(string $slug, string $resource): array
    {
        $payload = $this->read($slug, $resource);

        $list = array_key_exists('results', $payload) && is_array($payload['results'])
            ? $payload['results']
            : $payload;

        if (! array_is_list($list)) {
            throw PortabilityRefused::of(
                PortabilityRejection::SourceMalformed,
                $this->pathFor($slug, $resource).' holds no list of '.$resource,
            );
        }

        $rows = [];

        foreach ($list as $row) {
            if (is_array($row)) {
                /** @var array<string, mixed> $row */
                $rows[] = $row;
            }
        }

        return $rows;
    }

    /**
     * One captured file, decoded.
     *
     * @return array<string, mixed>
     *
     * @throws PortabilityRefused
     */
    private function read(string $slug, string $resource): array
    {
        $path = $this->pathFor($slug, $resource);

        if (! is_file($path) || ! is_readable($path)) {
            throw PortabilityRefused::of(
                PortabilityRejection::CaptureIncomplete,
                'no readable '.$resource.' capture for "'.$slug.'" at '.$path,
            );
        }

        $raw = file_get_contents($path);

        if ($raw === false) {
            throw PortabilityRefused::of(PortabilityRejection::CaptureIncomplete, 'could not read '.$path);
        }

        $decoded = json_decode($raw, true);

        if (! is_array($decoded)) {
            throw PortabilityRefused::of(
                PortabilityRejection::SourceMalformed,
                $path.' is not a JSON array or object',
            );
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    /**
     * 🛑 The slug is asserted before it is concatenated into a path.
     *
     * The slug reaching this method came from a JSON file written by somebody
     * else's API, and `basename()` after the fact is the mitigation that gets
     * forgotten. {@see RtdSlug::assert()} permits no slash and no dot segment,
     * so the result is always a leaf of this directory.
     *
     * @throws PortabilityRefused
     */
    private function pathFor(string $slug, string $resource): string
    {
        return rtrim($this->directory, '/\\')
            .DIRECTORY_SEPARATOR
            .RtdSlug::assert($slug)
            .'.'.$resource.'.json';
    }
}
