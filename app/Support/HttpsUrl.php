<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Support;

/**
 * An absolute https URL, or nothing.
 *
 * 🛑 For a link DocUp builds to one of its own canonical origins, as
 * `'https://'.$host` plus a path. The scheme is required to be `https`, so a
 * `javascript:` or `data:` value cannot survive. The authority must be a bare
 * host name, with no userinfo (`https://a@evil`), so the link names the host
 * it appears to. The rest must hold no whitespace or control byte, and its
 * path must pass {@see LocalPath}.
 *
 * It is also what Psalm's taint analysis is told: a value that has been
 * through here carries no URL-scheme taint. 🛑 HttpsUrlTest runs the hostile
 * forms through it; an annotation with no test behind it would only turn the
 * scanner off.
 */
final class HttpsUrl
{
    /**
     * The URL, when it is https to a bare host with a same-origin path;
     * otherwise null.
     *
     * @psalm-taint-escape url_scheme
     */
    public static function of(mixed $url): ?string
    {
        if (! is_string($url) || preg_match('#^https://([a-z0-9.-]+(?::[0-9]{1,5})?)(/.*)?$#Di', $url, $match) !== 1) {
            return null;
        }

        $path = $match[2] ?? '';

        return $path === '' || LocalPath::of($path) !== null ? $url : null;
    }
}
