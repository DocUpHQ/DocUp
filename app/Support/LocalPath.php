<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Support;

/**
 * A same-origin path, or nothing.
 *
 * 🛑 A browser reads `//host/x` and `/\host/x` as another origin, and a value
 * with a scheme as whatever that scheme does. So a path is kept only when it
 * starts with one slash followed by something other than a slash or a
 * backslash, and holds no whitespace or control byte. Nor may it hold a `.`
 * or `..` segment, raw or percent-encoded, so it names the path it spells
 * and climbs out of nothing. What survives can be a redirect target, an
 * `href` or a header value without leaving the origin it is used on.
 *
 * It is also what Psalm's taint analysis is told: a value that has been through
 * here carries no redirect, URL-scheme or URL-path taint. 🛑 LocalPathTest
 * runs hostile inputs through it, the scheme and protocol-relative cases among
 * them; an annotation with no test behind it would only turn the scanner off.
 */
final class LocalPath
{
    /**
     * The path, when it is same-origin; otherwise null.
     *
     * @psalm-taint-escape redirect
     * @psalm-taint-escape url_scheme
     * @psalm-taint-escape url_path
     */
    public static function of(mixed $path): ?string
    {
        if (! is_string($path) || preg_match('#^/(?![/\\\\])[^\s\x00-\x1f\x7f]*$#D', $path) !== 1) {
            return null;
        }

        $segments = explode('/', strtok($path, '?#') ?: '/');

        foreach ($segments as $segment) {
            if (in_array(rawurldecode($segment), ['.', '..'], true)) {
                return null;
            }
        }

        return $path;
    }

    /**
     * A path with these query parameters set, and its fragment dropped.
     *
     * 🛑 Each parameter replaces any the path already had under the same name,
     * however that name was spelt: percent-encoded, or with `[]` after it,
     * which PHP reads as the same parameter. So a stored path that already
     * says `?status=passed` cannot make a failure read as a pass. The
     * fragment is dropped because a query appended after it would be part of
     * the fragment, and the server would never see it.
     *
     * The other parameters the path carries are kept as they were. A pair
     * cannot hold `&`, because the query is split on it, so none of them can
     * add a parameter that this method set.
     *
     * @param  array<string, string>  $query
     *
     * @psalm-taint-escape url_component
     */
    public static function withQuery(string $path, array $query): string
    {
        $withoutFragment = explode('#', $path, 2)[0];
        [$bare, $existing] = array_pad(explode('?', $withoutFragment, 2), 2, '');

        $kept = array_filter(
            $existing === '' ? [] : explode('&', $existing),
            static function (string $pair) use ($query): bool {
                $name = explode('[', urldecode(explode('=', $pair, 2)[0]), 2)[0];

                return $pair !== '' && ! array_key_exists($name, $query);
            },
        );

        return $bare.'?'.implode('&', [...$kept, http_build_query($query)]);
    }
}
