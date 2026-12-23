<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Search: the engine's capabilities, their notes, and the illustrations
|--------------------------------------------------------------------------
|
| §9.5.2: copy built in PHP and shown on the search settings page. The
| English is the wording the API has always returned, so an API consumer
| reading the default locale sees no change (RM-71).
|
*/

return [
    'capability' => [
        'implicit_and' => 'Implicit AND between terms',
        'exact_phrase' => 'Exact phrase in double quotes',
        'scope_filters' => 'Scope filters (project, collection, self)',
        'typo_tolerance' => 'Typo tolerance',
        'prefix' => 'Prefix matching',
        'proximity' => 'Proximity ranking',
        'stemming' => 'Stemming',
        'field_weights' => 'Per-field weighting',
        'highlighting' => 'Result highlighting',
    ],

    'note' => [
        'mysql_typo_tolerance' => 'A misspelling returns nothing. InnoDB matches whole words against an exact index (§8.16.2).',
        'mysql_prefix' => 'Boolean-mode prefix matching exists in MySQL but is not offered: it would be a term DocUp accepts here and ignores on Meilisearch, which would make §8.16.12\'s "identical suite" false.',
        'mysql_proximity' => 'Terms are ANDed; how near they are does not affect the score. An exact phrase is the way to ask for adjacency.',
        'mysql_stemming' => 'A word matches only itself: `deploying` does not match `deploy` (§8.16.2).',
        'meilisearch_stemming' => 'No stemming. Meilisearch tolerates typos, which covers many of the same misses, but `deploying` still does not match `deploy` — the same limit the default engine has, reached by a different route.',
        'meilisearch_prefix' => 'Applied by the engine to the last word of a query, as Meilisearch does by default. There is no prefix OPERATOR, because §8.16.12 fixes one syntax for every driver and the default engine has none.',
    ],

    'illustration' => [
        'results' => 'results',
        'no_results' => 'no results',
        'matches_deploy' => 'matches deploy',
        'not_deploy' => 'does not match deploy',
        'about_100k' => 'about 100,000 results',
        'short_refused' => 'two characters, and this server\'s minimum indexed token is :min',
        'short_allowed' => 'this server\'s minimum indexed token has been lowered to :min, so two-character terms do match',
        'stopword' => 'a stopword; this server has :count of them',
        'stopword_table' => 'a stopword in :table, this server\'s configured list of :count',
        'no_stopwords' => 'this engine has no stopwords, so a common word is searched like any other',
        'typo_tolerated' => 'this engine tolerates typos, so a misspelling still matches',
        'typo_refused' => 'a misspelling, and this engine has no typo tolerance',
        'stems' => 'this engine stems, so the two share a root',
        'no_stem' => 'this engine does not stem: a word matches only itself',
        'common_term' => 'three characters clears the minimum, so a common term matches half the corpus (measured at :sections sections, ADR 0004)',
    ],
];
