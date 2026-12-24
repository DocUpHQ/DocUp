<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Serving;

use Illuminate\Http\Request;

/**
 * `If-None-Match` against an entity tag, for every endpoint on the serving
 * path that answers 304.
 *
 * One reading, shared. The chrome loader had its own, which compared
 * strongly, and nginx marks a tag weak when it compresses the response: the
 * browser sent `W/"…"` back, nothing matched, and the whole script went to
 * every reader every hour instead of an empty 304 (RM-807, B21-13).
 */
final class EntityTags
{
    /**
     * Whether `If-None-Match` matches, per RFC 9110's weak comparison.
     *
     * 🛑 Compared against the whole header rather than parsed loosely: a
     * client may send several tags, and `*` means "any representation".
     * Getting this wrong in the permissive direction serves a 304 for content
     * the reader does not have — a blank page they cannot refresh away. DocUp's
     * own tags are strong, so a weak one from a client is compared on its
     * opaque part.
     *
     * @param  string  $etag  the representation's tag, quotes included
     */
    public static function matches(Request $request, string $etag): bool
    {
        $header = $request->headers->get('If-None-Match');

        if (! is_string($header) || $header === '') {
            return false;
        }

        if (trim($header) === '*') {
            return true;
        }

        foreach (explode(',', $header) as $candidate) {
            $candidate = trim($candidate);

            if (str_starts_with($candidate, 'W/')) {
                $candidate = substr($candidate, 2);
            }

            if ($candidate === $etag) {
                return true;
            }
        }

        return false;
    }
}
