<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Search;

/**
 * 🛑 §17's "result highlighting", computed here rather than by either engine.
 *
 * A snippet around the match is half of highlighting and the marks are the
 * other half. Both are this class, and the reason they are one class is that
 * they have to agree — a window chosen by one component and marks computed
 * by another is two answers to "where is the match", and they disagree at
 * every boundary.
 *
 * ## 🛑 Why not the engine's own highlighter
 *
 * Meilisearch will return `_formatted` fields with `<em>` inserted, and MySQL
 * will return nothing of the kind. Using it would make §8.16.12's claim — "one
 * minimum query syntax every driver honours", so that "the identical suite
 * passes on both engines" is meaningful — false for the one field a reader
 * actually looks at: the same query would highlight differently per driver, and
 * the suite would have to stop asserting it. So highlighting is computed from
 * {@see DocumentHit::$content}, which both drivers return, by code neither
 * driver can influence.
 *
 * ## 🛑 Segments, not offsets, and not markup
 *
 * The output is a list of `{text, mark}` pairs. Three things are wrong with the
 * alternatives, and the third is a vulnerability:
 *
 * - **Character offsets** would be computed in PHP as code points and applied
 *   in JavaScript as UTF-16 code units. They agree until a reader searches a
 *   document containing an emoji or any other astral character, and then every
 *   mark after it is displaced — a bug that cannot be found by testing in
 *   English.
 * - **Pre-escaped HTML** moves an escaping obligation into a field that looks
 *   like text, and the next surface to render it — an `api_only` consumer, an
 *   email digest — has no way to know.
 * - **Raw markup** is §17's "A `<script>` query round-trips escaped" failing by
 *   construction. The runtime builds a text node per segment and an ordinary
 *   element for a marked one, so a query of `<script>alert(1)</script>` is
 *   marked, displayed, and inert, because at no point was it parsed as HTML.
 *
 * {@see SearchResult::$excerpt} stays exactly the concatenation of the
 * segments' text, which
 * `SearchHighlighterTest::test_the_segments_spell_the_excerpt()` asserts: an
 * older runtime that
 * knows nothing of segments still shows the right words, and the two fields can
 * never drift into disagreeing about what the excerpt says.
 */
final readonly class SearchHighlighter
{
    /**
     * The excerpt's length in characters.
     *
     * Two lines in §8.15.8's combobox at a typical width. Long enough to carry
     * the sentence the match is in, short enough that ten of them are a list
     * rather than a page.
     */
    public const int EXCERPT_LENGTH = 200;

    /**
     * How much of the excerpt sits before the match.
     *
     * 🛑 A quarter rather than a half, because the words *after* a match are
     * what tell a reader whether the result is the one they want — the match
     * itself they already know, they typed it.
     */
    public const int LEAD_LENGTH = 50;

    /**
     * The most marked ranges one excerpt carries.
     *
     * A bound on output rather than on input: sixteen terms (§8.16.12's
     * {@see QueryParser::MAX_TERMS}) against a 200-character window cannot
     * reasonably produce more, and a pathological case produces a readable
     * excerpt with the tail unmarked rather than a list longer than the text.
     */
    public const int MAX_MARKS = 32;

    /**
     * The excerpt for one hit, as segments.
     *
     * 🛑 Falls back to the section's opening when no searchable token appears in
     * the content at all, which is **not** a defect and happens for a real
     * reason: §8.16.12 documents that a driver's typo tolerance and prefix
     * matching are "enjoyed, not offered", so Meilisearch can legitimately
     * return a document in which the literal term never occurs. Marking nothing
     * and showing the opening is honest; inventing a mark where the term is not
     * would be the surface claiming a match the engine did not make.
     *
     * @return list<array{text: string, mark: bool}>
     */
    public function excerpt(string $content, ParsedQuery $query): array
    {
        $content = $this->collapse($content);

        if ($content === '') {
            return [];
        }

        /*
         * 🛑 The window is placed at the first place any word occurs, and the
         * marks are found inside it, with the limit applied there. Marked over
         * the whole section first, the longest word could spend every mark
         * outside the excerpt, so a word inside it went unmarked, and the
         * window was placed without the rarer word in mind (RM-796, B28-16).
         */
        $first = $this->firstOccurrence($content, $query->tokens());
        $window = $this->windowFor($content, $first === null ? [] : [[$first, 0]]);

        return $this->segment($window['text'], $this->rangesIn($window['text'], $query->tokens()), $window['ellipsis']);
    }

    /**
     * Where the first of any of these words occurs, in characters, or null.
     *
     * @param  list<string>  $tokens
     */
    private function firstOccurrence(string $haystack, array $tokens): ?int
    {
        $first = null;

        foreach ($tokens as $token) {
            $at = $token === '' ? false : mb_stripos($haystack, $token);

            if ($at !== false && ($first === null || $at < $first)) {
                $first = $at;
            }
        }

        return $first;
    }

    /**
     * The title for one hit, as segments.
     *
     * The same marks over a string that is not windowed: a heading is already
     * short, and truncating it would lose the end, which is the specific part a
     * reader scanning a result list is comparing.
     *
     * @return list<array{text: string, mark: bool}>
     */
    public function title(string $title, ParsedQuery $query): array
    {
        $title = $this->collapse($title);

        if ($title === '') {
            return [];
        }

        return $this->segment($title, $this->rangesIn($title, $query->tokens()), ellipsis: false);
    }

    /**
     * Every non-overlapping occurrence of any token, in document order.
     *
     * 🛑 Longest token first, so `project` does not mark three characters of
     * `projects` and leave the rest bare when both were typed. Occurrences are
     * matched as **substrings** and deliberately not as whole words: MySQL
     * matches whole words and Meilisearch matches prefixes, so a whole-word rule
     * would leave a prefix match unmarked on the engine that found it. What the
     * marks claim is "here is where your term appears", which is true either
     * way; they never claim to be the engine's reason for the match.
     *
     * @param  list<string>  $tokens
     * @return list<array{0: int, 1: int}> `[from, length]` in characters
     */
    private function rangesIn(string $haystack, array $tokens): array
    {
        $tokens = array_values(array_unique(array_filter(
            $tokens,
            static fn (string $token): bool => $token !== '',
        )));

        usort($tokens, static fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));

        $taken = [];

        foreach ($tokens as $token) {
            $length = mb_strlen($token);
            $from = 0;

            while (count($taken) < self::MAX_MARKS) {
                $at = mb_stripos($haystack, $token, $from);

                if ($at === false) {
                    break;
                }

                if (! $this->overlaps($taken, $at, $length)) {
                    $taken[] = [$at, $length];
                }

                $from = $at + $length;
            }
        }

        usort($taken, static fn (array $a, array $b): int => $a[0] <=> $b[0]);

        return $taken;
    }

    /**
     * The slice of content the excerpt is taken from.
     *
     * @param  list<array{0: int, 1: int}>  $ranges
     * @return array{text: string, from: int, length: int, ellipsis: bool}
     */
    private function windowFor(string $content, array $ranges): array
    {
        $total = mb_strlen($content);

        if ($total <= self::EXCERPT_LENGTH) {
            return ['text' => $content, 'from' => 0, 'length' => $total, 'ellipsis' => false];
        }

        $first = $ranges === [] ? 0 : $ranges[0][0];
        $from = max(0, min($first - self::LEAD_LENGTH, $total - self::EXCERPT_LENGTH));

        /*
         * 🛑 Advanced to the next word boundary, so an excerpt never opens
         * mid-word. Bounded by the lead length rather than searching forward
         * indefinitely: a 200-character window with no space in it is a minified
         * file or a language that does not use them, and in both cases cutting
         * at the character is better than cutting at the match.
         */
        if ($from > 0) {
            $space = mb_strpos($content, ' ', $from);

            if ($space !== false && $space - $from < self::LEAD_LENGTH) {
                $from = $space + 1;
            }
        }

        $length = min(self::EXCERPT_LENGTH, $total - $from);

        return [
            'text' => mb_substr($content, $from, $length),
            'from' => $from,
            'length' => $length,
            'ellipsis' => true,
        ];
    }

    /**
     * Text plus ranges, as alternating marked and unmarked segments.
     *
     * @param  list<array{0: int, 1: int}>  $ranges
     * @return list<array{text: string, mark: bool}>
     */
    private function segment(string $text, array $ranges, bool $ellipsis): array
    {
        $segments = [];
        $at = 0;

        foreach ($ranges as [$from, $length]) {
            if ($from > $at) {
                $segments[] = ['text' => mb_substr($text, $at, $from - $at), 'mark' => false];
            }

            $segments[] = ['text' => mb_substr($text, $from, $length), 'mark' => true];
            $at = $from + $length;
        }

        if ($at < mb_strlen($text)) {
            $segments[] = ['text' => mb_substr($text, $at), 'mark' => false];
        }

        if ($ellipsis && $segments !== []) {
            /*
             * The ellipsis is part of a segment's text rather than a flag,
             * because every consumer that renders text renders it correctly and
             * no consumer has to know what it means. It is unmarked by
             * construction: it is not part of what the reader typed.
             */
            $segments[] = ['text' => '…', 'mark' => false];
            array_unshift($segments, ['text' => '…', 'mark' => false]);
        }

        return $segments;
    }

    /**
     * 🛑 Whitespace collapsed before anything else is measured.
     *
     * {@see SectionExtractor} stores the section's text as it found it, which
     * for an indented HTML document is runs of newlines and spaces. Without
     * this, a 200-character window is mostly indentation, the excerpt looks
     * broken, and — worse — the match offsets are correct while appearing
     * wrong, so the bug reads as a highlighting fault rather than a whitespace
     * one.
     */
    private function collapse(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    /**
     * @param  list<array{0: int, 1: int}>  $taken
     */
    private function overlaps(array $taken, int $from, int $length): bool
    {
        foreach ($taken as [$at, $size]) {
            if ($from < $at + $size && $at < $from + $length) {
                return true;
            }
        }

        return false;
    }
}
