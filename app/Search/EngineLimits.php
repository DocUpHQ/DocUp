<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Search;

/**
 * 🛑 §8.16.2's limits, in the shape the **product UI** states them.
 *
 * > §8.16.2: "The documented limits of the default engine MUST be stated **in
 * > the product UI**, not only the documentation: no stemming, no typo
 * > tolerance, a three-character minimum token, 36 default stopwords. 🛑 The
 * > illustration must use a **two**-character term … 'Why can't I find `go`?'
 * > is the real first support question (ADR 0004)."
 *
 * ## 🛑 Why the numbers are read from the server and not written here
 *
 * `innodb_ft_min_token_size` is a **server variable**. An operator who raises
 * it to 4 — or lowers it to 2 to make `go` findable — changes the answer to the
 * support question this requirement exists to pre-empt, and a UI printing the
 * specification's `3` would then be confidently wrong about the one number the
 * reader came to check.
 *
 * So the minimum token length, the maximum, and the stopword count come from
 * `SHOW VARIABLES` and `INFORMATION_SCHEMA.INNODB_FT_DEFAULT_STOPWORD` at render
 * time. §8.16.2's own figures are asserted against a real server by
 * `SearchSchemaTest::test_the_servers_fulltext_defaults_are_the_ones_8_16_2_states()`,
 * which is the only honest way to claim them — and if a
 * MySQL release changes the default, the test says so rather than the UI
 * quietly lying.
 *
 * The **illustrations** are different in kind: `api` returning 100,000 hits at
 * 200,000 sections is a measurement from ADR 0004 that no UI render can repeat.
 * Those are cited as measured, with the section count they were measured at, so
 * a reader can see they are a report rather than a live reading.
 */
final readonly class EngineLimits
{
    /** §8.16.2's stated default, asserted against a real server, not trusted. */
    public const int SPEC_MIN_TOKEN_SIZE = 3;

    /** §8.16.2's stated default stopword count. */
    public const int SPEC_STOPWORD_COUNT = 36;

    /** The section count ADR 0004's illustrations were measured at. */
    public const int MEASURED_AT_SECTIONS = 200_000;

    /**
     * @param  int  $minTokenSize  the live `innodb_ft_min_token_size`, or the
     *                             engine's own floor
     * @param  int  $maxTokenSize  the live `innodb_ft_max_token_size`
     * @param  int  $stopwordCount  how many stopwords the engine actually has
     * @param  bool  $stemming  §8.16.2: the default engine has none
     * @param  bool  $typoTolerance  §8.16.2: the default engine has none
     * @param  string|null  $stopwordTable  the operator's own stopword table,
     *                                      when `innodb_ft_server_stopword_table`
     *                                      names one — stated because an
     *                                      operator who has set one needs the UI
     *                                      to stop quoting the default list
     */
    public function __construct(
        public SearchDriver $driver,
        public int $minTokenSize,
        public int $maxTokenSize,
        public int $stopwordCount,
        public bool $stemming,
        public bool $typoTolerance,
        public ?string $stopwordTable = null,
    ) {}

    /**
     * 🛑 §8.16.2's five illustrations, with the two-character term first.
     *
     * The order is the requirement's, and the first entry is the one it marks
     * 🛑: a **two**-character term returning nothing is the surprise, because
     * three characters clears the default minimum and so every example a
     * well-meaning author reaches for (`api`, `ssl`, `jwt`) works.
     *
     * `$live` is true for the illustrations this object can derive from the
     * server it just read, and false for ADR 0004's measurements — so the UI
     * can label a measurement as one instead of implying it re-ran it.
     *
     * @return list<array{term: string, outcome: string, why: string, live: bool}>
     */
    public function illustrations(): array
    {
        $min = $this->minTokenSize;

        // §9.5.2: the words are in lang/<locale>/search.php (RM-71). The
        // English there is the wording the API has always returned.
        $t = static fn (string $key, array $values = []): string => (string) __('search.illustration.'.$key, $values);
        $count = $this->stopwordCount;

        return [
            [
                'term' => 'go',
                'outcome' => $min > 2 ? $t('no_results') : $t('results'),
                'why' => $min > 2
                    ? $t('short_refused', ['min' => $min])
                    : $t('short_allowed', ['min' => $min]),
                'live' => true,
            ],
            /*
             * 🛑 Each outcome follows from the engine's own figures, as its
             * reason does. Both were "no results" whatever the engine, so on
             * Meilisearch, with typo tolerance and no stopwords, a row said
             * a misspelling finds nothing because it still matches (RM-795,
             * B38-7).
             */
            [
                'term' => 'the',
                'outcome' => $this->stopwordCount > 0 ? $t('no_results') : $t('results'),
                'why' => match (true) {
                    $this->stopwordCount === 0 => $t('no_stopwords'),
                    $this->stopwordTable === null => $t('stopword', ['count' => $count]),
                    default => $t('stopword_table', ['table' => $this->stopwordTable, 'count' => $count]),
                },
                'live' => true,
            ],
            [
                'term' => 'authentcation',
                'outcome' => $this->typoTolerance ? $t('results') : $t('no_results'),
                'why' => $this->typoTolerance ? $t('typo_tolerated') : $t('typo_refused'),
                'live' => true,
            ],
            [
                'term' => 'deploying',
                'outcome' => $this->stemming ? $t('matches_deploy') : $t('not_deploy'),
                'why' => $this->stemming ? $t('stems') : $t('no_stem'),
                'live' => true,
            ],
            // Measured on the default engine (ADR 0004), so shown only there.
            ...($this->driver === SearchDriver::MysqlFulltext ? [[
                'term' => 'api',
                'outcome' => $t('about_100k'),
                'why' => $t('common_term', ['sections' => number_format(self::MEASURED_AT_SECTIONS)]),
                'live' => false,
            ]] : []),
        ];
    }

    /**
     * The limits as the UI and the API render them.
     *
     * @return array{driver: string, driver_label: string, min_token_size: int, max_token_size: int, stopword_count: int, stopword_table: string|null, stemming: bool, typo_tolerance: bool, illustrations: list<array{term: string, outcome: string, why: string, live: bool}>}
     */
    public function toPayload(): array
    {
        return [
            'driver' => $this->driver->value,
            'driver_label' => $this->driver->label(),
            'min_token_size' => $this->minTokenSize,
            'max_token_size' => $this->maxTokenSize,
            'stopword_count' => $this->stopwordCount,
            'stopword_table' => $this->stopwordTable,
            'stemming' => $this->stemming,
            'typo_tolerance' => $this->typoTolerance,
            'illustrations' => $this->illustrations(),
        ];
    }
}
