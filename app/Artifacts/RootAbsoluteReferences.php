<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Artifacts;

/**
 * 🛑 §8.11.5's ingest-time question: does a `404.html` reference anything by a
 * root-absolute path?
 *
 * > "The ingestor MUST therefore record whether a `404.html` contains
 * > root-absolute references, and the chain MUST **skip** one so flagged
 * > whenever the project is served at a non-root `path_prefix` or under a
 * > component-mount prefix."
 *
 * A root-absolute reference is a URL that starts with exactly one `/`:
 * `/assets/main.css` resolves against the host's root, so at `/docs/` it
 * names somebody else's file. `//cdn.example/x.css` (scheme-relative) and
 * `https://…` do not depend on where the page is served, and neither does a
 * fragment or a relative path, so none of them count.
 *
 * 🛑 **Conservative by construction.** The answer is used one way: `true`
 * withholds the build's page at a prefix and serves DocUp's instead, which
 * costs a reader the project's styling; a wrong `false` serves a
 * stylesheet-less page that looks like a broken site. So anything that
 * merely looks like a root-absolute reference counts — an attribute in a
 * code sample, a `url(` in a comment — and nothing that could be one is
 * explained away. A script that builds a URL at run time cannot be seen and
 * is not claimed to be.
 */
final class RootAbsoluteReferences
{
    /**
     * One leading slash, then anything but a second slash or a backslash
     * (browsers read `/\host` as scheme-relative too).
     */
    private const ROOT = '\/(?![\/\\\\])';

    /**
     * Attributes whose value is a URL the page loads or navigates to.
     * `<base href="/">` is among them and is the most damaging case: it
     * re-anchors every relative reference in the document at once.
     */
    private const URL_ATTRIBUTES = 'href|src|action|formaction|poster|data|background|xlink:href|manifest|icon|ping';

    /**
     * Whether the document references anything by a root-absolute path.
     */
    public static function in(string $html): bool
    {
        $patterns = [
            // href="/x", src='/x', action=/x — quoted or not, any spacing.
            '/\b(?:'.self::URL_ATTRIBUTES.')\s*=\s*["\']?\s*'.self::ROOT.'/i',
            // CSS, inline or in a <style> block: url(/x), url("/x").
            '/url\(\s*["\']?\s*'.self::ROOT.'/i',
            // CSS imports: @import "/x".
            '/@import\s+["\']\s*'.self::ROOT.'/i',
            // A meta refresh: content="0; url=/x".
            '/\burl\s*=\s*["\']?\s*'.self::ROOT.'/i',
        ];

        foreach ($patterns as $pattern) {
            // 1 is a match; false is a PCRE failure, which is "could not tell", which is "yes".
            if (preg_match($pattern, $html) !== 0) {
                return true;
            }
        }

        return self::inSrcset($html);
    }

    /**
     * `srcset="a.png 1x, /b.png 2x"`: any candidate, not only the first.
     */
    private static function inSrcset(string $html): bool
    {
        if (preg_match_all('/\b(?:srcset|imagesrcset)\s*=\s*(["\'])(.*?)\1/is', $html, $matches) === false) {
            // A backtracking failure is an answer of "could not tell", which is "yes".
            return true;
        }

        foreach ($matches[2] as $value) {
            foreach (explode(',', $value) as $candidate) {
                if (preg_match('/^\s*'.self::ROOT.'/', $candidate) === 1) {
                    return true;
                }
            }
        }

        return false;
    }
}
