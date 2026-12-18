<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Branding;

/**
 * DocUp's own mark, for the pages an installation has not branded (RM-313).
 *
 * The files are `resources/brand/` (RM-310). They reach a page as `data:`
 * URIs rather than as files under `public/`, for one reason:
 *
 * 🛑 The edge serves an existing file from `/app/public` **before PHP runs,
 * on every host** (deploy/Caddyfile, `root /app/public` with `php_server`).
 * A logo at `public/brand/docup-logo.svg` would answer `/brand/docup-logo.svg`
 * on every customer's documentation domain, shadowing whatever that site keeps
 * at the path. That is the defect §8.11.6's `index-003` corpus case records
 * for `robots.txt`, and the reason `public/favicon.ico` was deleted. A `data:`
 * URI is a file nowhere, so it can shadow nothing, and `img-src` admits
 * `data:` on both the dashboard and the documentation policy.
 *
 * Only the installation's own surfaces use this: the dashboard shell, the
 * dashboard sign-in page and the installation index. Reader documentation is
 * branded by its organisation (§8.14), and DocUp's mark does not appear there.
 */
final class DocUpMark
{
    /**
     * The `brand.name` default. An installation still called this has set no
     * name of its own, so DocUp's logo may stand in for the wordmark. One that
     * has been renamed keeps its own name, because that is what `brand.name`
     * says the wordmark is (TokenRegistry).
     */
    public const string NAME = 'DocUp';

    /** @var array<string, string> data URIs already built, by file name */
    private static array $uris = [];

    /**
     * The favicon: the simplified symbol, legible at 16 px.
     *
     * @return string a `data:image/svg+xml;base64,…` URI
     *
     * @throws \RuntimeException when the file is missing from `resources/brand/`
     */
    public static function favicon(): string
    {
        return self::uri('docup-symbol-small.svg');
    }

    /**
     * The logo (symbol and wordmark) for a light background.
     *
     * @return string a `data:image/svg+xml;base64,…` URI
     *
     * @throws \RuntimeException when the file is missing from `resources/brand/`
     */
    public static function logo(): string
    {
        return self::uri('docup-logo.svg');
    }

    /**
     * The logo for a dark background.
     *
     * @return string a `data:image/svg+xml;base64,…` URI
     *
     * @throws \RuntimeException when the file is missing from `resources/brand/`
     */
    public static function logoDark(): string
    {
        return self::uri('docup-logo-dark.svg');
    }

    /**
     * Whether an installation with this name has set none of its own.
     *
     * @param  string  $installationName  the resolved `brand.name`
     */
    public static function standsIn(string $installationName): bool
    {
        return $installationName === self::NAME;
    }

    /**
     * @throws \RuntimeException when the file cannot be read
     */
    private static function uri(string $file): string
    {
        if (isset(self::$uris[$file])) {
            return self::$uris[$file];
        }

        $path = resource_path('brand/'.$file);
        $svg = is_file($path) ? file_get_contents($path) : false;

        if ($svg === false) {
            throw new \RuntimeException("DocUp's mark is missing: resources/brand/{$file}");
        }

        // The licence comments are for the repository's copy; a page needs
        // the drawing only, and every byte here is in the page's HTML.
        $svg = trim((string) preg_replace('/<!--.*?-->\s*/s', '', $svg));

        return self::$uris[$file] = 'data:image/svg+xml;base64,'.base64_encode($svg);
    }
}
