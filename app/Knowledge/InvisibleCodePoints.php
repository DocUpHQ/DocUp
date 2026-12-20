<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Knowledge;

/**
 * 🛑 §8.24.9: invisible code points removed from knowledge and search text
 * before any agent or reader sees them.
 *
 * These characters draw nothing, so text written with them survives a human
 * review untouched and still reaches a model. Unicode tag characters spell
 * ASCII invisibly; bidirectional overrides make a reviewer read text in an
 * order the model does not; a run of variation selectors encodes one byte per
 * selector after a visible character.
 *
 * What is kept, and why:
 *  - U+200C and U+200D (ZWNJ, ZWJ). Persian, the Indic scripts and emoji
 *    sequences need them, and removing them changes what a reader sees.
 *  - A single variation selector. U+FE0F after an emoji, or one ideographic
 *    variation selector after a Han character, is how those characters are
 *    meant to be written. Only a **run** of two or more is removed (§8.24.9's
 *    words), since one selector after a character carries no hidden payload.
 *  - U+200E, U+200F and U+061C, the bidirectional marks. Right-to-left
 *    documentation uses them to order punctuation, and unlike the overrides
 *    they cannot reorder a run of text.
 *
 * 🛑 U+200B, the zero-width space, is counted here but **not** removed here.
 * It marks a word break in Thai, and Material's search plugin wraps every
 * segmented Chinese word in one. The search text turns it into a space, so
 * those words stay separately searchable; the Markdown drops it, so prose
 * reads as written. Both renderings remove it; they differ only in what takes
 * its place, which is why that decision is left to each.
 */
final class InvisibleCodePoints
{
    /** Tag characters and the bidirectional embeddings, overrides and isolates: removed and flagged. */
    private const string FLAGGED = '/[\x{E0000}-\x{E007F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u';

    /** A run of two or more variation selectors, from either block: removed and flagged. */
    private const string VARIATION_RUN = '/[\x{FE00}-\x{FE0F}\x{E0100}-\x{E01EF}]{2,}/u';

    /** Word joiners, the invisible operators and the byte-order mark: removed, not flagged. */
    private const string ZERO_WIDTH = '/[\x{2060}-\x{2064}\x{FEFF}]/u';

    /** The zero-width space, which each rendering replaces in its own way. */
    public const string ZERO_WIDTH_SPACE = "\u{200B}";

    /**
     * Remove what §8.24.9 lists from one string, counting into the tally.
     *
     * @param  string  $text  UTF-8; invalid sequences are replaced first, since
     *                        a pattern cannot match over them and text that is
     *                        not checked must not pass as clean
     * @param  RemovedCodePoints  $tally  incremented, never reset
     * @return string the text without those code points; U+200B is left in
     *                place and counted (see the class note)
     */
    public static function clean(string $text, RemovedCodePoints $tally): string
    {
        /*
         * Every code point this class removes is outside ASCII, and most
         * documentation text is ASCII. The check costs one scan and saves four
         * regular expressions on nearly every text node, which is the
         * difference §9.2's 25% extraction budget is measured against.
         */
        if ($text === '' || preg_match('/[^\x00-\x7F]/', $text) !== 1) {
            return $text;
        }

        if (! mb_check_encoding($text, 'UTF-8')) {
            $text = mb_scrub($text, 'UTF-8');
        }

        $text = self::remove(self::FLAGGED, $text, $tally, flagged: true);
        $text = self::remove(self::VARIATION_RUN, $text, $tally, flagged: true);
        $text = self::remove(self::ZERO_WIDTH, $text, $tally, flagged: false);

        $tally->removed += substr_count($text, self::ZERO_WIDTH_SPACE);

        return $text;
    }

    /**
     * Remove a string's invisible code points without keeping count: for text
     * whose removals are already counted where it was read, such as a page
     * title taken from a heading the extractor will also walk.
     *
     * @return string the text, as {@see self::clean()} returns it
     */
    public static function strip(string $text): string
    {
        return self::clean($text, new RemovedCodePoints);
    }

    /**
     * Search text from a string read outside the extractor's walk, such as an
     * OpenAPI summary: stripped, and the zero-width space turned into the
     * word break it stands for, as the extractor's collapse does.
     */
    public static function forSearch(string $text): string
    {
        return str_replace(self::ZERO_WIDTH_SPACE, ' ', self::strip($text));
    }

    /** Replace one pattern's matches with nothing, counting the code points removed. */
    private static function remove(string $pattern, string $text, RemovedCodePoints $tally, bool $flagged): string
    {
        $result = preg_replace_callback(
            $pattern,
            static function (array $match) use ($tally, $flagged): string {
                $count = mb_strlen($match[0], 'UTF-8');
                $tally->removed += $count;

                if ($flagged) {
                    $tally->flagged += $count;
                }

                return '';
            },
            $text,
        );

        /*
         * A null here would mean the engine gave up (a backtrack or JIT stack
         * limit). Returning the input would pass text this class never checked
         * as clean, so the whole string is refused instead: an empty section is
         * a visible loss, hidden instructions are not.
         */
        return $result ?? '';
    }
}
