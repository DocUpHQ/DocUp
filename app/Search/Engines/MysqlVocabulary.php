<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Search\Engines;

use App\Metrics\SwallowedErrors;
use App\Metrics\SwallowSite;
use App\Search\EngineLimits;
use App\Search\LiteralTerm;
use App\Search\ParsedQuery;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * 🛑 The words the default engine cannot look up, left out of a query that has
 * others (§8.16.2, §8.16.12; RM-422).
 *
 * InnoDB indexes no word shorter than its minimum and no stopword, and
 * §8.16.12 requires every word. Together they made one small word empty a
 * whole search: "back DocUp" found pages, and "back up DocUp", "the backup"
 * and "how do I back up DocUp" found none. People type questions, and AI
 * applications pass them on.
 *
 * What stays as it was:
 *
 * - **A query of nothing but such words** goes to the engine unchanged and
 *   finds nothing, which is what §8.16.2 tells the reader about `go`.
 * - **A quoted phrase.** Measured on MySQL 8.4: InnoDB ignores the unindexed
 *   words of a phrase itself, so `"back up"` already works, and a phrase made
 *   only of them was asked for exactly.
 *
 * Applied before the engine is asked and before the excerpts are made, so
 * that a result is not marked at every `i` for a question that said "I".
 */
final readonly class MysqlVocabulary
{
    /** Where the server's answer is kept between requests. */
    public const string CACHE_KEY = 'docup:search:mysql-vocabulary';

    /**
     * How long it is kept, in seconds.
     *
     * It is asked on every search, and changes only when the operator changes
     * a server setting and restarts MySQL ("Find shorter words", in the
     * search guide).
     */
    public const int CACHE_SECONDS = 300;

    /** The most boost phrases one query carries (RM-810). */
    public const int MAX_BOOSTS = 3;

    /** The query without the words this server has not indexed, or the query itself when nothing else is left. */
    public function searchable(ParsedQuery $query): ParsedQuery
    {
        if ($query->terms === []) {
            return $query;
        }

        // Punctuation at a word's ends is nothing to the index, and would stop the excerpt from marking "DocUp" for "DocUp?".
        $words = array_map(
            static fn (string $word): string => (string) preg_replace('/(?:^[^\p{L}\p{M}\p{N}_]+)|(?:[^\p{L}\p{M}\p{N}_]+$)/u', '', $word),
            LiteralTerm::wordsOfAll($query->terms, count($query->phrases)),
        );
        ['min' => $min, 'stopwords' => $stopwords] = $this->server();
        $indexed = array_map(static fn (string $word): bool => self::isIndexed($word, $min, $stopwords), $words);
        $kept = array_values(array_filter($words, static fn (string $word, int $at): bool => $indexed[$at], ARRAY_FILTER_USE_BOTH));

        return $kept === [] && $query->phrases === []
            ? $query
            : new ParsedQuery(terms: $kept, phrases: $query->phrases, scopes: $query->scopes, raw: $query->raw, boosts: self::boosts($words, $indexed, $stopwords));
    }

    /**
     * RM-810: what a left-out word still says, as an order and never a filter.
     *
     * "how do I back up DocUp?" searches for "back" and "DocUp", and pages
     * about "fall back" ranked above "Back up and restore". Each pair of
     * neighbouring words where one was left out and the other kept, such as
     * "back up", becomes a phrase that raises the sections holding it. MySQL
     * matches such a phrase, small word and all (measured in RM-422). Two left
     * out words together hold nothing indexed, so they make no phrase; nor
     * does a stopword, which the index does not hold at any position, so
     * "I back" would raise every section with "back" and spend a place.
     *
     * At most {@see self::MAX_BOOSTS}, because each is matched against every
     * section the search scores.
     *
     * @param  list<string>  $words  the query's words, in the order typed
     * @param  list<bool>  $indexed  whether each is indexed
     * @param  array<string, true>  $stopwords  the server's, lower-cased
     * @return list<string>
     */
    private static function boosts(array $words, array $indexed, array $stopwords): array
    {
        $boosts = [];

        for ($at = 0; $at + 1 < count($words) && count($boosts) < self::MAX_BOOSTS; $at++) {
            $leftOut = $indexed[$at] ? $words[$at + 1] : $words[$at];

            if ($indexed[$at] !== $indexed[$at + 1] && ! isset($stopwords[mb_strtolower($leftOut)])) {
                $boosts[] = $words[$at].' '.$words[$at + 1];
            }
        }

        return $boosts;
    }

    /**
     * Whether any part of a word can be looked up.
     *
     * 🛑 Any part, because InnoDB reads a word with punctuation in it as a
     * phrase of its parts: `docup:backup` and `node.js` are found by them,
     * and only a word with no indexed part at all, such as `v1.2` or
     * `what's`, matches nothing.
     *
     * @param  array<string, true>  $stopwords
     */
    private static function isIndexed(string $word, int $min, array $stopwords): bool
    {
        foreach (preg_split('/[^\p{L}\p{M}\p{N}_]+/u', $word, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $part) {
            if (mb_strlen($part) >= $min && ! isset($stopwords[mb_strtolower($part)])) {
                return true;
            }
        }

        return false;
    }

    /**
     * The server's shortest indexed word and its stopwords, which an operator
     * can change.
     *
     * @return array{min: int, stopwords: array<string, true>}
     */
    private function server(): array
    {
        /** @var array{min: int, stopwords: array<string, true>} */
        return Cache::remember(self::CACHE_KEY, self::CACHE_SECONDS, static function (): array {
            try {
                /** @var object{shortest: int|string, enabled: int|string, named: string|null} $row */
                $row = DB::selectOne('SELECT @@global.innodb_ft_min_token_size AS shortest, @@global.innodb_ft_enable_stopword AS enabled, @@global.innodb_ft_server_stopword_table AS named');
                $table = (string) $row->named;

                $words = match (true) {
                    (int) $row->enabled === 0 => [],
                    $table === '' => DB::select('SELECT value FROM INFORMATION_SCHEMA.INNODB_FT_DEFAULT_STOPWORD'),
                    // 🛑 The documented form is `db/table`. Anything else is not put in a statement.
                    preg_match('/^[A-Za-z0-9_$]{1,64}\/[A-Za-z0-9_$]{1,64}$/', $table) === 1 => DB::select('SELECT value FROM `'.str_replace('/', '`.`', $table).'`'),
                    default => [],
                };

                /** @var list<object{value: string}> $words */
                return [
                    'min' => (int) $row->shortest,
                    'stopwords' => array_fill_keys(array_map(static fn (object $word): string => mb_strtolower($word->value), $words), true),
                ];
            } catch (\Throwable $unread) {
                // The default minimum still helps, and a search must not fail for want of this list.
                SwallowedErrors::report(SwallowSite::SearchDefaultStopwords, $unread);

                return ['min' => EngineLimits::SPEC_MIN_TOKEN_SIZE, 'stopwords' => []];
            }
        });
    }
}
