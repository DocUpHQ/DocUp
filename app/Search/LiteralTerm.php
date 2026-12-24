<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Search;

/**
 * 🛑 §8.16.12's degradation, in **one** place so two drivers cannot disagree.
 *
 * > §8.16.12: "Syntax a driver cannot support — typo tolerance, prefix,
 * > proximity, fuzziness — MUST be documented per driver in a published
 * > capability matrix and MUST degrade to a literal term rather than erroring."
 *
 * A reader who types `~authentication` must get the same answer on both
 * engines, and that is only true if both reduce the term the same way. The
 * first version left each driver to strip its own syntax — MySQL's boolean-mode
 * operators in one, Meilisearch's exclusion operator in the other — and
 * `~nuterm` then found the document on MySQL and nothing on Meilisearch,
 * because `~` is an operator there and a literal character here.
 *
 * That made §8.16.12's "the identical suite passes on both engines" false for
 * exactly the clause §8.16.12 is about. One function, both drivers, and
 * `SearchArchitectureTest` asserts neither driver strips operators of its own.
 *
 * ## 🛑 Why the terms are not reduced in the parser instead
 *
 * {@see QueryParser} keeps a term as the reader typed it, because the raw term
 * is what §8.16.10's round-trip needs and because a parser that silently
 * rewrote `C++` to `C` would be making a search decision on the reader's
 * behalf before anything had looked at an index. The reduction belongs at the
 * engine boundary, where it is one driver's syntax being neutralised rather
 * than the query being rewritten.
 */
final readonly class LiteralTerm
{
    /**
     * Every character that is syntax in **either** engine.
     *
     * The union, not each driver's own set — which is the whole point. MySQL's
     *
     * boolean mode uses `+ - > < ( ) ~ * @ "`, Meilisearch uses `-` and `"`,
     * and the backslash is here because it is an escape in both and a lone one
     * is a parse hazard in neither's favour.
     *
     * 🛑 Removed rather than escaped. MySQL's boolean mode has **no** escape
     * for its operators, so there is nothing to escape them to — and a `-`
     * surviving into a boolean expression is a reader able to **exclude**
     * documents a filter had just included, which is the one outcome that is
     * not merely a worse search.
     */
    private const array OPERATORS = ['+', '-', '~', '<', '>', '(', ')', '*', '@', '"', '\\', '^'];

    /**
     * 🛑 The most words, and phrases, an engine is asked for: ten.
     *
     * Meilisearch ignores every term after the tenth, so a twelve-word search
     * found pages without its last two words there and not on MySQL, against
     * the guide's "switching engines changes speed, not results" (RM-795,
     * B27-13). Both engines take the first ten, and the guide says so.
     */
    public const int MAX_WORDS = 10;

    /**
     * A term or phrase with both engines' syntax removed.
     *
     * Returns `''` when nothing is left, which the drivers drop — a query
     * reduced entirely to operators matches nothing, which is §8.16.12's
     * "rather than erroring".
     */
    public static function of(string $term): string
    {
        $term = str_replace(self::OPERATORS, ' ', $term);

        return trim((string) preg_replace('/\s+/u', ' ', $term));
    }

    /**
     * 🛑 A **term** as the words it reduces to — which may be more than one.
     *
     * Removing an operator can split a word: `nuterm^5` is `nuterm` and `5`,
     * and `a-b` is `a` and `b`. The characters are replaced with a space rather
     * than deleted for the reason `QueryParser` gives about control characters
     * — joining two tokens into one invents a word nobody typed, and a defeated
     * filter is worse than a failed search — so the result has to be read as
     * several words.
     *
     * Both drivers then require **all** of them, which is §8.16.12's implicit
     * AND applied consistently: `nuterm^5` behaves exactly like
     * `nuterm 5`, and `foo OR bar` exactly like `foo OR bar`. The alternative —
     * keeping the first word and dropping the rest — would make the engines
     * agree while silently discarding part of the query.
     *
     * 🛑 This is where the two engines last disagreed. With the whitespace left
     * inside one term, MySQL's boolean mode read `+nuterm 5` as "nuterm
     * required, 5 optional" and matched, while Meilisearch's `all` strategy
     * required both and did not. Splitting here makes them identical.
     *
     * @return list<string>
     */
    public static function wordsOf(string $term): array
    {
        $reduced = self::of($term);

        if ($reduced === '') {
            return [];
        }

        $words = preg_split('/\s+/u', $reduced);

        /*
         * 🛑 And a word with no letter, mark or number is no word. `100 %`
         * became `+100 +%`, a MySQL syntax error, because `%` is no token in
         * boolean mode and `+` with nothing after it ends the expression; the
         * reader got a 500 (RM-795, B27-15).
         */
        return is_array($words)
            ? array_values(array_filter($words, static fn (string $w): bool => $w !== '' && preg_match('/[\p{L}\p{M}\p{N}]/u', $w) === 1))
            : [];
    }

    /**
     * Every term's words, each once, and no more than §8.16.12's cap less the
     * phrases: what an engine is actually asked for.
     *
     * 🛑 RM-649. The parser caps tokens, keeping each as typed, and every
     * engine split a token here into its words: `api-api-…` was one term
     * there and 128 required words here, so six tokens made MySQL look one
     * word up hundreds of times. The cap and the duplicates are settled in
     * this one step, which every engine and the vocabulary use.
     *
     * @param  list<string>  $terms  the parser's terms, as typed
     * @param  int  $phrases  how many phrases share the cap
     * @return list<string>
     */
    public static function wordsOfAll(array $terms, int $phrases = 0): array
    {
        $words = [];
        $seen = [];

        foreach ($terms as $term) {
            foreach (self::wordsOf($term) as $word) {
                $key = mb_strtolower($word);

                if (isset($seen[$key])) {
                    continue;
                }

                if (count($words) + $phrases >= min(QueryParser::MAX_TERMS, self::MAX_WORDS)) {
                    return $words;
                }

                $seen[$key] = true;
                $words[] = $word;
            }
        }

        return $words;
    }
}
