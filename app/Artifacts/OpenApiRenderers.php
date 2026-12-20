<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Artifacts;

/**
 * The renderers this release ships, as the reference loader fetches them.
 *
 * Outside `App\Artifacts\OpenApi` on purpose: that namespace is the ingest,
 * and reads no file but the schemas it vendors (PresetsTest). This reads the
 * release's own renderer manifest, which is serving's business, not ingest's.
 *
 * > §8.23.5: "Renderers are vendored at pinned versions, built into DocUp's
 * > release and served content-addressed under `/_/openapi/` (§20.2)."
 * > §8.23.12: "Renderer upgrades ship only with DocUp releases and need no
 * > rebuild, because pages load renderers through the loader."
 *
 * The release build writes {@see self::MANIFEST}: each renderer's pinned
 * version and the content-addressed files the image carries. A renderer
 * absent from it is not installed, and a reference set to it falls back to
 * the page's own download link, never to a renderer from somewhere else.
 */
final class OpenApiRenderers
{
    /** Written by the release build, beside the files it names. */
    public const string MANIFEST = 'resources/openapi/renderers/renderers.json';

    /** Where the content-addressed files live. */
    public const string DIRECTORY = 'resources/openapi/renderers';

    /** The URL prefix they are served under (§20.2). */
    public const string URL_PREFIX = '/_/openapi/';

    /**
     * Every installed renderer: its pinned version, and its script and
     * stylesheet as served URLs.
     *
     * @return array<string, array{version: string, script: string, style: string|null}>
     */
    public static function installed(): array
    {
        $installed = [];

        foreach (self::manifest() as $name => $entry) {
            $installed[$name] = [
                'version' => $entry['version'],
                'script' => self::URL_PREFIX.$name.'/'.$entry['script'],
                'style' => $entry['style'] === null ? null : self::URL_PREFIX.$name.'/'.$entry['style'],
            ];
        }

        return $installed;
    }

    /**
     * The file behind a served name, or null: only a name the manifest lists
     * for that renderer is ever served, so the route cannot be walked.
     */
    public static function file(string $renderer, string $name): ?string
    {
        $entry = self::manifest()[$renderer] ?? null;

        if ($entry === null || ! in_array($name, [$entry['script'], $entry['style']], true)) {
            return null;
        }

        $path = base_path(self::DIRECTORY.'/'.$renderer.'/'.$name);

        return is_file($path) ? $path : null;
    }

    /**
     * @return array<string, array{version: string, script: string, style: string|null}>
     */
    private static function manifest(): array
    {
        $path = base_path(self::MANIFEST);

        if (! is_file($path)) {
            return [];
        }

        $decoded = json_decode((string) file_get_contents($path), true, 8);
        $manifest = [];

        foreach (is_array($decoded) ? $decoded : [] as $name => $entry) {
            if (! is_string($name) || ! is_array($entry) || ! is_string($entry['version'] ?? null) || ! is_string($entry['script'] ?? null)) {
                continue;
            }

            $manifest[$name] = [
                'version' => $entry['version'],
                'script' => $entry['script'],
                'style' => is_string($entry['style'] ?? null) ? $entry['style'] : null,
            ];
        }

        return $manifest;
    }
}
