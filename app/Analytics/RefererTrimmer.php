<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Analytics;

/**
 * 🛑 §8.17.7's `Referer`, reduced to the part that answers the question.
 *
 * > §8.17.7: "The system MUST capture 'was this page helpful' feedback and
 * > 404/`Referer` broken-link reports as documentation-quality signals, and
 * > surface both in the admin UI."
 *
 * The question a broken-link report answers is **which page links to a
 * document that is not there**. Scheme, host and path answer it completely.
 *
 * The query string and fragment answer nothing and carry a great deal: session
 * identifiers (`?sid=`), single-use links (`?token=`), the referring site's own
 * search terms (`?q=`), and the campaign parameters that make one reader's
 * referrer unique to them. So they are removed **at write**, before the value
 * reaches a column — the same ordering §8.17.5 requires of query redaction, for
 * the same reason: a value trimmed on display is a value that was already on
 * disk.
 *
 * 🛑 Userinfo goes too. `https://alice:hunter2@wiki.internal/page` is a
 * credential in a header, and a referrer is one of the few places one still
 * arrives.
 */
final class RefererTrimmer
{
    /** Matches the `broken_links.referer` column. */
    public const int MAX_LENGTH = 512;

    /**
     * Trim a `Referer` header to scheme, host, port and path.
     *
     * @param  string|null  $referer  the raw header, or null when absent
     * @return string|null the storable value, or null when there is nothing
     *                     worth storing
     */
    public static function trim(?string $referer): ?string
    {
        if ($referer === null || trim($referer) === '') {
            return null;
        }

        $parts = parse_url(trim($referer));

        /*
         * 🛑 A header that does not parse is discarded rather than stored
         * truncated. `parse_url` returns false on a malformed URL, and the one
         * thing that must not happen is storing an attacker-controlled string
         * that merely *resembles* a URL in a column an admin UI renders as a
         * link.
         */
        if (! is_array($parts)) {
            return null;
        }

        /*
         * No type check beside the `isset`: `parse_url` returns `scheme`,
         * `host` and `path` as strings and `port` as an int by its own
         * contract, so a belt-and-braces `is_string()` here is dead code — and
         * dead code is what the level-9 analysis in this namespace reports
         * rather than tolerates.
         */
        $scheme = isset($parts['scheme']) ? strtolower($parts['scheme']) : null;
        $host = isset($parts['host']) ? strtolower($parts['host']) : null;

        /*
         * 🛑 `http` and `https` only, and a host is required.
         *
         * Everything else — `javascript:`, `data:`, `file:` — is either not a
         * referrer a browser sends or is a payload aimed at whatever renders
         * this value later. The admin UI escapes, but a scheme allowlist at the
         * write is the defence that does not depend on a template getting it
         * right in a year's time.
         */
        if (($scheme !== 'http' && $scheme !== 'https') || $host === null || $host === '') {
            return null;
        }

        $port = isset($parts['port']) ? ':'.$parts['port'] : '';
        $path = $parts['path'] ?? '/';

        /* Query, fragment and userinfo are simply never read from `$parts`. */

        return substr($scheme.'://'.$host.$port.$path, 0, self::MAX_LENGTH);
    }
}
