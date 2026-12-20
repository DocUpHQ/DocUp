<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Artifacts\OpenApi;

/**
 * 🛑 §8.23.3's pages: the HTML DocUp writes for each reference, and for a
 * version whose only content is references.
 *
 * > "For each reference, ingest MUST write a page at
 * > `html/openapi/<name>/index.html` … from DocUp's own template. … With one
 * > reference, its page is written at `html/index.html`; with several,
 * > `html/index.html` lists them. 🛑 The template MUST NOT inline the
 * > document or any value from it but the escaped title. The renderer fetches
 * > the document by same-origin URL, so nothing an author writes becomes
 * > markup in a page DocUp wrote."
 *
 * So the only author-supplied text here is the title, through
 * {@see self::escape()}, and the reference's name, which §8.23.1's grammar
 * already holds to `[a-z0-9-]`. Everything the renderer shows it reads from
 * `openapi.json` in the reader's browser, under the page's own CSP.
 *
 * 🛑 **Renderer-neutral** (§8.23.4). The page loads `/_/openapi/loader.js`
 * and nothing else of its own; which renderer draws it is server-side state
 * the loader reads from `/_/addons`, so switching renderer rewrites no page.
 * The chrome is injected at ingest as on any page (§8.15.1).
 */
final class ReferencePages
{
    /** §8.23.4's stable loader, the one script a reference page names. */
    public const string LOADER_PATH = '/_/openapi/loader.js';

    /** The element the loader mounts the renderer in. */
    public const string MOUNT_ID = 'docup-openapi';

    /** Marks a page as DocUp's, for the serving path's CSP and for re-ingest. */
    public const string MARKER = 'docup-openapi-reference';

    /**
     * A reference's page.
     *
     * @param  string  $documentUrl  the bundle, relative to the page
     */
    public static function page(BundledReference $reference, string $documentUrl = BundledReference::BUNDLE_LEAF): string
    {
        $title = self::escape($reference->title);
        $name = $reference->name;
        $document = self::escape($documentUrl);
        $mount = self::MOUNT_ID;
        $marker = self::MARKER;
        $loader = self::LOADER_PATH;

        return <<<HTML
            <!doctype html>
            <html lang="en">
            <head>
            <meta charset="utf-8">
            <meta name="viewport" content="width=device-width, initial-scale=1">
            <meta name="generator" content="DocUp">
            <title>{$title}</title>
            </head>
            <body>
            <main id="{$mount}" class="{$marker}" data-reference="{$name}" data-document="{$document}">
            <h1>{$title}</h1>
            <p><a href="{$document}" download="openapi.json">Download the OpenAPI document (openapi.json)</a></p>
            <noscript><p>This API reference is drawn by JavaScript. The OpenAPI document above describes every operation.</p></noscript>
            </main>
            <script type="module" src="{$loader}"></script>
            </body>
            </html>

            HTML;
    }

    /**
     * The version's root page, when the artifact has no `html/index.html`.
     *
     * @param  list<BundledReference>  $references  at least one, by name
     */
    public static function root(array $references): string
    {
        if (count($references) === 1) {
            return self::page($references[0], 'openapi/'.$references[0]->name.'/'.BundledReference::BUNDLE_LEAF);
        }

        $items = implode("\n", array_map(
            static fn (BundledReference $reference): string => '<li><a href="openapi/'.$reference->name.'/">'.self::escape($reference->title).'</a></li>',
            $references,
        ));
        $list = self::MARKER.'-list';

        return <<<HTML
            <!doctype html>
            <html lang="en">
            <head>
            <meta charset="utf-8">
            <meta name="viewport" content="width=device-width, initial-scale=1">
            <title>API reference</title>
            </head>
            <body>
            <main class="{$list}">
            <h1>API reference</h1>
            <ul>
            {$items}
            </ul>
            </main>
            </body>
            </html>

            HTML;
    }

    /** The one way author text enters a page DocUp writes. */
    public static function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }
}
