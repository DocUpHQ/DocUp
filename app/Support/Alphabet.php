<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Support;

/**
 * A value rebuilt, character by character, from an allowlist.
 *
 * 🛑 Rebuilt, not checked and returned. Each character of the result is taken
 * from the allowlist, never copied from the input, so the value that leaves
 * is one DocUp wrote. That is what lets Psalm's taint analysis stop following
 * a stranger's text at this point without an escape annotation (RM-842,
 * `resources/assurance/taint-triage.md`): the earlier practice of returning
 * the input after a `preg_match` left every later sink reporting it.
 *
 * It refuses rather than drops: a character outside the alphabet makes the
 * whole value null, so nothing is ever silently changed into something its
 * author did not write.
 */
final class Alphabet
{
    /** RFC 3986's characters for a path and a query (every unreserved and reserved one but `#`, `[` and `]`), and `%` for its escapes. */
    public const string URL = "abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789-._~!$&'()*+,;=:@%/?";

    /**
     * A whole URI's: {@see self::URL} and the `[` and `]` RFC 3986 reserves
     * for an IPv6 literal host, such as RFC 8252's loopback `[::1]`.
     */
    public const string URI = self::URL.'[]';

    /** A lower-case DNS name's characters. */
    public const string HOST = 'abcdefghijklmnopqrstuvwxyz0123456789.-';

    /**
     * The value, rebuilt from the alphabet, or null when it is empty or has any other character.
     *
     * @param  string  $value  the text to rebuild
     * @param  string  $characters  the allowlist, one byte per character
     */
    public static function only(string $value, string $characters): ?string
    {
        $alphabet = str_split($characters);
        $alphabet = array_combine($alphabet, $alphabet);
        $built = '';

        foreach (str_split($value) as $character) {
            if (! isset($alphabet[$character])) {
                return null;
            }

            $built .= $alphabet[$character];
        }

        return $built === '' ? null : $built;
    }
}
