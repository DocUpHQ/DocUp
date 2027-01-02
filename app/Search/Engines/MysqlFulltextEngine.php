<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Search\Engines;

use App\Metrics\SwallowedErrors;
use App\Metrics\SwallowSite;
use App\Search\AuthorisedScope;
use App\Search\DocumentHit;
use App\Search\EngineCapabilities;
use App\Search\EngineCapability;
use App\Search\EngineLimits;
use App\Search\LiteralTerm;
use App\Search\ParsedQuery;
use App\Search\ScopeFact;
use App\Search\SearchBuildIndex;
use App\Search\SearchDriver;
use App\Search\SearchEngine;
use App\Search\SearchRefused;
use App\Search\SearchRejection;
use App\Search\SectionBatch;
use App\Support\Uuid;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\Feature\Search\EngineContractTest;

/**
 * 🛑 §8.16.1's shipped default: InnoDB FULLTEXT, with no service to run.
 *
 * > §8.16.1: "MySQL InnoDB FULLTEXT as the shipped default (no additional
 * > service — requirement §8.1.1)".
 *
 * ## 🛑 What this driver cannot do, and why that is stated rather than hidden
 *
 * §8.16.2 fixes the limits and §8.16.12 requires them published: no stemming,
 * no typo tolerance, a three-character minimum token and 36 stopwords. ADR 0004
 * names the consequence — *"Why can't I find `go`?" is the real first support
 * question* — and the answer is not a workaround. A two-character term is not
 * in the index at all, so no query construction can find it.
 *
 * {@see EngineLimits} reads those numbers from the **running server** rather
 * than quoting the specification, because `innodb_ft_min_token_size` is a
 * server variable an operator can change and a UI confidently printing `3`
 * while the server says `4` would be wrong about the one number the reader came
 * to check.
 *
 * ## 🛑 The measured cost, and why the limit does not control it
 *
 * §8.16.6: "a `MATCH … AGAINST` with a `build_id`/scope predicate runs at p95
 * **80 ms** against **10 ms** unfiltered at 200,000 sections, because MySQL
 * cannot combine a FULLTEXT index with a secondary index and the `WHERE` clause
 * defeats its early-`LIMIT` optimisation. The cost therefore scales with
 * **match-set size, not result limit**."
 *
 * So the query below looks like it should be cheap — it has a `LIMIT 10` — and
 * is not. The FULLTEXT index produces every matching row, the scope predicate
 * filters them in the server, and only then is the limit applied. A smaller
 * limit buys nothing. That is what sets §8.16.1's Meilisearch threshold, and
 * `doctor` warns at it rather than leaving an operator to discover it.
 *
 * That is the cost of starting from the term. When the scope is the smaller of
 * the two, as it is for one project of a large installation, the query starts
 * from the scope instead: see {@see self::SCOPE_FIRST_SECTIONS}.
 *
 * ## 🛑 Boolean mode, and the escaping that makes it safe
 *
 * The query is built in `IN BOOLEAN MODE`, because §8.16.12's implicit AND and
 * exact phrases are expressible there and not in natural-language mode. Boolean
 * mode has its own operator language — `+ - > < ( ) ~ * " @` — and a reader's
 * term is **not** an expression in it: {@see self::booleanQuery()} strips every
 * operator from a term and escapes the quote in a phrase, so a query can change
 * what is searched for and never how. The abuse corpus carries the cases, and a
 * `-` reaching the engine unescaped would be a reader able to exclude the
 * documents a filter had just included.
 */
final readonly class MysqlFulltextEngine implements SearchEngine
{
    /**
     * §8.16.3's title boost, as a multiplier on the title-only relevance.
     *
     * Two, and the number is a judgement rather than a measurement: a term in a
     * section's own heading is a stronger signal than the same term in its
     * body, and twice is enough to put it first without letting a one-word
     * heading outrank a page that is actually about the subject. The
     * {@see EngineContractTest} asserts the **ordering**
     * this produces, which is the part both drivers owe; the constant is this
     * driver's way of achieving it.
     */
    private const float TITLE_WEIGHT = 2.0;

    /** §8.16.3's nested-title boost. One: above content, below the title. */
    private const float HEADING_WEIGHT = 1.0;

    /**
     * RM-810: a section holding a phrase made with a word the index leaves
     * out, such as "back up", counts as much as one whose title matches. One
     * that merely holds "back" and "DocUp" is the wrong page as often as not.
     */
    private const float PHRASE_WEIGHT = 2.0;

    /** RM-810: how many of the best rows a boost re-ranks; see {@see self::boosted()}. */
    private const int BOOST_WINDOW = 200;

    /**
     * What the re-ranking orders by after the score, as the statement itself
     * does. Only in a boosted statement: the inner one's columns are otherwise
     * what they were.
     */
    private const string BOOST_COLUMNS = "\n                   d.position AS boost_position,\n                   d.id AS boost_id,";

    /**
     * 🛑 The most (build, generation) pairs put into one scope predicate.
     *
     * A project-scoped search — the common case — has one pair per
     * mount, so a handful. §8.16.12's `self:me` over the reader's whole
     * accessible set is the one that can grow, and a `IN` list of ten thousand
     * row constructors is a parse cost paid before the FULLTEXT index is even
     * consulted.
     *
     * Truncation **loses results**, which is why it is ordered deterministically
     * and logged as a warning when it happens (RM-795, B27-16: this said
     * "reported", and nothing was). An accessible set that does
     * not fit in a predicate has no design here; an installation large enough
     * to hit this is an installation §8.16.1 already recommends Meilisearch to.
     */
    private const int MAX_SCOPE_KEYS = 1_000;

    /** Rows deleted per statement by {@see self::forgetSections()}. */
    private const int DELETE_BATCH = 1_000;

    /**
     * The largest scope, in sections, that a search starts from (RM-284).
     *
     * MySQL either reads every row the term matches and keeps those in scope,
     * or reads every row in scope and keeps those that match. The second costs
     * the same whatever the term, so it wins on a common one and loses a
     * little on a rare one, and both differences grow with the scope.
     *
     * Measured over 500,000 sections on four processors (RM-365). From the
     * term, whatever the scope: 10 ms for a rare one, 107 ms for one in 5% of
     * the corpus and 1.9 s for one in nearly all of it. From the scope, at
     * 14,000 sections: 25 ms, 55 ms and 0.75 s. At 24,000: 36 ms, 75 ms and
     * 0.74 s. At 38,000: 52 ms, 99 ms and 0.84 s, where all that is left of the
     * gain is the commonest terms', and every rare search pays for it. So the
     * limit is twenty thousand. It was ten, the only size RM-284 measured.
     */
    private const int SCOPE_FIRST_SECTIONS = 20_000;

    /** @param  int  $scopeFirstSections  the largest scope a search starts from; the default is the measured one */
    public function __construct(private int $scopeFirstSections = self::SCOPE_FIRST_SECTIONS) {}

    public function driver(): SearchDriver
    {
        return SearchDriver::MysqlFulltext;
    }

    public function capabilities(): EngineCapabilities
    {
        return EngineCapabilities::of(
            SearchDriver::MysqlFulltext,
            [
                EngineCapability::ImplicitAnd->value => true,
                EngineCapability::ExactPhrase->value => true,
                EngineCapability::ScopeFilters->value => true,
                EngineCapability::FieldWeights->value => true,
                /*
                 * Not this engine's to lack. `SearchHighlighter` marks the
                 * section text every driver returns, so a reader sees the
                 * same marks whichever engine answered (RM-255).
                 */
                EngineCapability::Highlighting->value => true,
            ],
            [
                // §9.5.2: the notes are in lang/<locale>/search.php (RM-71).
                EngineCapability::TypoTolerance->value => (string) __('search.note.mysql_typo_tolerance'),
                EngineCapability::Prefix->value => (string) __('search.note.mysql_prefix'),
                EngineCapability::Proximity->value => (string) __('search.note.mysql_proximity'),
                EngineCapability::Stemming->value => (string) __('search.note.mysql_stemming'),
            ],
        );
    }

    /**
     * §8.16.2's limits, read from the running server.
     *
     * 🛑 `@@global.…` rather than `performance_schema.global_variables`. The
     * latter takes a placeholder and is the tidier query; it also needs the
     * `PROCESS` privilege on some configurations, and DocUp's application user
     * has the privileges §8.1 grants it and no more. A system-variable read is
     * available to every user, and the variable names here are literals in this
     * file — not input — so there is nothing to parameterise.
     *
     * 🛑 Every failure falls back to §8.16.2's documented default rather than
     * throwing. This method is called to render a UI panel; a server that
     * answers "I don't know" must not take the page down, and the specification's
     * figure is the right thing to show when the server will not say.
     */
    public function limits(): EngineLimits
    {
        return new EngineLimits(
            driver: SearchDriver::MysqlFulltext,
            minTokenSize: $this->variable('innodb_ft_min_token_size', EngineLimits::SPEC_MIN_TOKEN_SIZE),
            maxTokenSize: $this->variable('innodb_ft_max_token_size', 84),
            stopwordCount: $this->stopwordCount(),
            stemming: false,
            typoTolerance: false,
            stopwordTable: $this->stopwordTable(),
        );
    }

    /**
     * Always reachable: it is the same database the request is already using.
     *
     * 🛑 This is §8.16.1's whole argument for the default — "no additional
     * service" means there is no second thing that can be down. If this
     * connection is unavailable the request has already failed for reasons that
     * have nothing to do with search.
     */
    public function isReachable(): bool
    {
        return true;
    }

    public function hasSections(string $buildId, int $buildGeneration, int $extractorVersion): bool
    {
        return DB::table('search_documents')
            ->where('build_id', self::key($buildId))
            ->where('build_generation', $buildGeneration)
            ->where('extractor_version', $extractorVersion)
            ->exists();
    }

    public function writeSections(SectionBatch $batch): void
    {
        if ($batch->isEmpty()) {
            return;
        }

        $buildKey = self::key($batch->buildId);
        $now = now();
        $rows = [];

        foreach ($batch->sections as $section) {
            $rows[] = [
                'uuid' => Uuid::v7(),
                'build_id' => $buildKey,
                'build_generation' => $batch->buildGeneration,
                'language' => $batch->language,
                'path' => $section->path,
                'anchor' => $section->anchor,
                'title' => $section->title,
                'heading_path' => $section->headingPath,
                'page_title' => $section->pageTitle,
                'content' => $section->content,
                'page_rank' => $section->rank,
                'position' => $section->position,
                'extracted_from' => $batch->extractedFrom->value,
                'extractor_version' => $batch->extractorVersion,
                'created_at' => $now,
            ];
        }

        /*
         * 🛑 An upsert, so a re-run of a pass that died halfway is idempotent.
         *
         * The conflict target is `search_documents_section_unique`, over
         * `build_id`, `build_generation` and the two **generated** hashes —
         * which is why `uuid` is left out of the update list: a document that
         * already exists keeps the business key other rows may reference. The
         * unique-by argument is informational on MySQL (the driver emits
         * `ON DUPLICATE KEY UPDATE`), and the columns are named anyway so the
         * intent survives a change of database.
         */
        DB::table('search_documents')->upsert(
            $rows,
            ['build_id', 'build_generation', 'path', 'anchor'],
            [
                'language', 'title', 'heading_path', 'page_title', 'content',
                'page_rank', 'position', 'extracted_from', 'extractor_version',
            ],
        );
    }

    /**
     * 🛑 A no-op, deliberately, and this is the honest place to say so.
     *
     * §8.16.8's filterable attributes are `search_mount_scopes` under this
     * driver: the join to that table **is** the filter, so there is nothing to
     * copy onto a document and nothing that could go stale. The method exists
     * on the seam because {@see MeilisearchEngine} needs
     * it, and §8.16.8's "declared in v1" has to be a property of the seam
     * rather than of one driver — an engine added later must be told that the
     * complete set is its responsibility.
     *
     * @param  list<ScopeFact>  $facts
     */
    public function declareFilters(string $buildId, int $buildGeneration, array $facts): void
    {
        // Intentionally empty; see the docblock.
    }

    public function forgetSections(string $buildId, int $buildGeneration): int
    {
        $key = self::key($buildId);
        $removed = 0;

        /*
         * 🛑 §8.16.11's batched delete. The table is unpartitionable, so there
         * is no `DROP PARTITION`, and a single `DELETE` of a 200,000-row
         * generation is a long transaction holding row locks on a §10.9 hot
         * table. §10.9 also requires the scheduled `OPTIMIZE TABLE` these
         * deletes make necessary: they plateau at roughly +28% rather than
         * reclaiming, which is `SearchRetention`'s job.
         */
        do {
            $deleted = DB::table('search_documents')
                ->where('build_id', $key)
                ->where('build_generation', $buildGeneration)
                ->limit(self::DELETE_BATCH)
                ->delete();

            $removed += $deleted;
        } while ($deleted >= self::DELETE_BATCH);

        return $removed;
    }

    /**
     * @return list<DocumentHit>
     */
    public function search(ParsedQuery $query, AuthorisedScope $scope, int $limit): array
    {
        /*
         * 🛑 The empty-scope guard, first, and it is not an optimisation.
         * §8.16.6 makes the scope the whole of the visibility filter, so a
         * `MATCH` built without one would return the installation.
         */
        if ($scope->isEmpty() || $query->isEmpty()) {
            return [];
        }

        $expression = $this->booleanQuery($query);
        $boosts = self::boostPatterns($query);

        if ($expression === '') {
            /*
             * Every term was an operator, a stopword's worth of punctuation, or
             * otherwise left nothing to match. §8.16.12's degradation rule: no
             * error, no results.
             */
            return [];
        }

        /*
         * A scope that is not empty has at least one key, so the `IN` list
         * below always has a pair.
         */
        $all = $scope->documentKeys();
        $keys = array_slice($all, 0, self::MAX_SCOPE_KEYS);

        if (count($all) > self::MAX_SCOPE_KEYS) {
            Log::warning('a search scope was cut to its first builds; results from the rest are missing', [
                'scope_builds' => count($all),
                'searched' => self::MAX_SCOPE_KEYS,
            ]);
        }
        $pairs = array_fill(0, count($keys), '(?, ?)');

        /*
         * 🛑 Three `MATCH` expressions against three FULLTEXT indexes, because
         * MySQL offers no other way to weight a field. `MATCH(title)` is legal
         * only with an index on exactly `(title)`, so §8.16.3's three boost
         * levels are three indexes — the migration says the same thing from the
         * schema's side.
         *
         * The rank is **multiplicative**, which is Read the Docs' own model and
         * the reason §8.16.3 bounds it at ±10: `1 + rank/10` makes −10 a factor
         * of zero ("effectively never surface this page") and +10 a factor of
         * two. An additive bonus would make a +10 rank outrank a genuine match
         * on a page ranked 0, which is a ranking hint behaving like a filter.
         */
        $inScope = [];

        foreach ($keys as [$buildId, $buildGeneration]) {
            $inScope[] = self::key($buildId);
            $inScope[] = $buildGeneration;
        }

        $pairs = implode(', ', $pairs);

        /*
         * 🛑 **Whether, never how much.** Each `MATCH` is reduced to whether the
         * words are there. InnoDB's score is term frequency times the square of
         * the inverse document frequency, and that frequency is counted over
         * the whole index, every organisation's private pages included, not
         * over the rows the scope keeps. Ordered by it, two pages a tenant
         * planted could be compared to learn how many sections of other
         * tenants' documentation hold any word (RM-795, B27-9; §8.12.21). A
         * presence is a fact about the row alone, so the order of a reader's
         * results now depends on nothing the reader cannot see.
         *
         * The two forms find the same rows with the same scores and differ in
         * which index MySQL starts from. With `MATCH` in the `WHERE` it has no
         * choice: InnoDB makes the FULLTEXT index the access path. In the
         * select list it is worked out for each row the scope reads.
         *
         * 🛑 `matched > 0` and not `relevance > 0`: a page ranked -10 has a
         * relevance of zero and is still a match (§8.16.3).
         */
        $fromScope = $this->startsFromScope($pairs, $inScope);
        $condition = $fromScope
            ? 'WHERE (d.build_id, d.build_generation) IN (%s) HAVING matched > 0'
            : 'WHERE MATCH (d.title, d.heading_path, d.content) AGAINST (? IN BOOLEAN MODE)'
                .' AND (d.build_id, d.build_generation) IN (%s)';

        $sql = <<<'SQL'
            SELECT d.build_id,
                   d.build_generation,
                   d.path,
                   d.anchor,
                   d.title,
                   d.heading_path,
                   d.page_title,
                   d.content,
                   d.page_rank,%s
                   MATCH (d.title, d.heading_path, d.content) AGAINST (? IN BOOLEAN MODE) AS matched,
                   (
                       (
                           (MATCH (d.title, d.heading_path, d.content) AGAINST (? IN BOOLEAN MODE) > 0)
                           + ? * (MATCH (d.title) AGAINST (? IN BOOLEAN MODE) > 0)
                           + ? * (MATCH (d.heading_path) AGAINST (? IN BOOLEAN MODE) > 0)
                       )
                       * (1 + (d.page_rank / 10))
                   ) AS relevance
              FROM search_documents d
             %s
             ORDER BY relevance DESC, d.page_rank DESC, d.position ASC, d.id ASC
             LIMIT ?
            SQL;

        /*
         * The bindings in the order the statement reads them: the match
         * itself, the three scored `MATCH` expressions with the two weights
         * interleaved, the `WHERE`'s own expression where it has one, the
         * scope pairs, then the limit.
         */
        $bindings = [
            $expression,
            $expression,
            self::TITLE_WEIGHT,
            $expression,
            self::HEADING_WEIGHT,
            $expression,
            ...($fromScope ? [] : [$expression]),
            ...$inScope,
            max(1, $limit),
        ];

        if ($boosts !== []) {
            // The outer statement's weight and patterns first, then the inner's own, its limit the window's.
            $bindings = [
                self::PHRASE_WEIGHT,
                ...$boosts,
                ...array_slice($bindings, 0, -1),
                max($limit, self::BOOST_WINDOW),
                max(1, $limit),
            ];
        }

        /*
         * 🛑 A database error is the engine refusing, not a 500. A syntax the
         * expression builder missed, or InnoDB's "FTS query exceeds result
         * cache limit" on a large index, escaped as an exception, where
         * §8.16.12 asks for degradation without an error (RM-795, B27-15).
         */
        try {
            $statement = sprintf($sql, $boosts === [] ? '' : self::BOOST_COLUMNS, sprintf($condition, $pairs));
            $rows = DB::select($boosts === [] ? $statement : self::boosted($statement, count($boosts)), $bindings);
        } catch (QueryException $failure) {
            SwallowedErrors::report(SwallowSite::SearchQueryRefused, $failure);

            throw new SearchRefused(SearchRejection::EngineRefused, ['driver' => SearchDriver::MysqlFulltext->value]);
        }

        $hits = [];

        foreach ($rows as $row) {
            /*
             * 🛑 A row whose key is not 16 bytes is skipped rather than
             * converted. `Uuid::toText()` throws on anything else — correctly,
             * because a half-written key is a bug and not a value — and a
             * reader's search must not 500 on one corrupt row. The row is
             * unreachable by any other route anyway: the scope predicate
             * matched it, so a key that then fails this check means the column
             * itself is damaged.
             */
            if (! is_string($row->build_id) || ! Uuid::isBytes($row->build_id)) {
                continue;
            }

            $hits[] = new DocumentHit(
                buildId: Uuid::toText($row->build_id),
                buildGeneration: (int) $row->build_generation,
                path: is_string($row->path) ? $row->path : '',
                anchor: is_string($row->anchor) ? $row->anchor : null,
                title: is_string($row->title) ? $row->title : '',
                headingPath: is_string($row->heading_path) ? $row->heading_path : '',
                pageTitle: is_string($row->page_title) ? $row->page_title : '',
                content: is_string($row->content) ? $row->content : '',
                rank: (int) $row->page_rank,
                score: (float) ($row->boosted ?? $row->relevance),
            );
        }

        return $hits;
    }

    /**
     * Whether the scope is small enough to start from.
     *
     * Counted no further than the limit, and in the index alone, so asking
     * costs a few milliseconds however large the scope is.
     *
     * @param  string  $pairs  one `(?, ?)` for each key
     * @param  list<string|int>  $inScope  the keys, as the pairs bind them
     */
    private function startsFromScope(string $pairs, array $inScope): bool
    {
        $sections = DB::scalar(
            'SELECT COUNT(*) AS sections FROM ('
                .'SELECT 1 FROM search_documents WHERE (build_id, build_generation) IN ('.$pairs.') LIMIT ?'
                .') AS counted',
            [...$inScope, $this->scopeFirstSections + 1],
        );

        return is_numeric($sections) && (int) $sections <= $this->scopeFirstSections;
    }

    public function sectionCount(): int
    {
        /*
         * 🛑 An approximation from `information_schema`, not `COUNT(*)`.
         *
         * §10.9 names `search_documents` a hot table and §8.16.1's threshold is
         * 200,000 sections — a `COUNT(*)` at that size is a full index scan,
         * and the one caller is `doctor`, which an operator runs when search is
         * already slow. InnoDB's row estimate is within a few per cent, which
         * is far inside the precision a "you are near the threshold" warning
         * needs.
         *
         * A `COUNT(*)` fallback would be worse than the estimate, not better,
         * so there is none: an absent estimate reports zero and `doctor` says
         * it could not read the figure.
         */
        /** @var object{n: int|string|null}|null $row */
        $row = DB::selectOne(
            'SELECT TABLE_ROWS AS n FROM information_schema.TABLES
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
            ['search_documents'],
        );

        return $row === null || ! is_numeric($row->n) ? 0 : (int) $row->n;
    }

    /**
     * 🛑 §8.16.12's syntax, as a boolean-mode expression — and nothing more.
     *
     * Each term becomes `+term` (implicit AND) and each phrase `+"phrase"`
     * (exact phrase). Everything else a reader typed is **removed**, not
     * escaped into a literal: boolean mode's operators cannot be escaped in
     * MySQL, so `+`, `-`, `~`, `<`, `>`, `(`, `)`, `*`, `@` and `"` are
     * stripped from a term rather than passed through.
     *
     * That is the only safe reading. A `-` surviving into the expression is a
     * reader able to **exclude** documents — `authentication -internal` would
     * quietly subtract from a result set a filter had just defined — and a `*`
     * is a prefix search this driver's capability matrix says it does not
     * offer. Stripping leaves the word searchable, which is §8.16.12's
     * "degrade to a literal term rather than erroring".
     *
     * A term reduced to nothing is dropped. A whole query reduced to nothing
     * returns no results, which {@see self::search()} handles.
     *
     * 🛑 The reduction is {@see LiteralTerm}'s and not this driver's, so the
     * two engines cannot disagree about what a reader typed. That class records
     * what happened when each driver stripped its own set.
     */
    private function booleanQuery(ParsedQuery $query): string
    {
        $parts = [];

        // RM-649: words, once each, within the cap; not every word of every token.
        foreach (LiteralTerm::wordsOfAll($query->terms, count($query->phrases)) as $word) {
            $parts[] = '+'.$word;
        }

        foreach ($query->phrases as $phrase) {
            $clean = LiteralTerm::of($phrase);

            if ($clean !== '') {
                $parts[] = '+"'.$clean.'"';
            }
        }

        return implode(' ', $parts);
    }

    /**
     * RM-810: one `LIKE` pattern for each of the query's boost phrases.
     *
     * 🛑 Not a `MATCH`: InnoDB's phrase search skips a word shorter than its
     * minimum token size, so `"back up"` is searched as `back`, and raised
     * every section the search already found. `LIKE` reads the text itself.
     * It is case-insensitive under the column's collation, and its wildcards
     * are escaped, so a reader's `_` or `%` is a character and not a pattern.
     *
     * @return list<string>
     */
    private static function boostPatterns(ParsedQuery $query): array
    {
        $patterns = [];

        foreach ($query->boosts as $boost) {
            $clean = LiteralTerm::of($boost);

            if ($clean !== '') {
                $patterns[] = '%'.addcslashes($clean, '\\%_').'%';
            }
        }

        return $patterns;
    }

    /**
     * 🛑 RM-810: the statement, re-ranked with the boosts, over its best
     * {@see self::BOOST_WINDOW} rows only.
     *
     * A `LIKE` reads the text itself. Measured on 50,000 sections that all
     * held the common word: each pattern over every matched row added about
     * 160 ms to a 340 ms query, and three doubled it. Over the best 200 rows
     * by the score the search already gives, it adds about a millisecond, and
     * the section that says "back up" is among them unless a word is on
     * nearly every page, where it is ranked as before.
     *
     * The boost never filters: the inner statement decides what matches, and
     * a section holding any pattern gains {@see self::PHRASE_WEIGHT}, scaled
     * by its page's rank as the rest of the score is. A search with no boost
     * never comes here, so it asks exactly what it asked before (§9.2's
     * budgets were measured on it).
     */
    private static function boosted(string $statement, int $boosts): string
    {
        $tests = implode(' OR ', array_fill(0, $boosts, "CONCAT_WS(' ', b.title, b.heading_path, b.content) LIKE ?"));

        return <<<SQL
            SELECT b.*,
                   b.relevance + ? * (1 + (b.page_rank / 10)) * ({$tests}) AS boosted
              FROM ({$statement}) b
             ORDER BY boosted DESC, b.page_rank DESC, b.boost_position ASC, b.boost_id ASC
             LIMIT ?
            SQL;
    }

    /** One InnoDB system variable as an int, or the stated default. */
    private function variable(string $name, int $default): int
    {
        try {
            /*
             * The name is a literal from this file's own call sites and can
             * never be input — `SearchArchitectureTest` asserts this method is
             * private and called only with literals, so there is nothing to
             * parameterise and nothing a reader can influence.
             */
            /** @var object{v: int|string|null}|null $row */
            $row = DB::selectOne('SELECT @@global.'.$name.' AS v');
        } catch (\Throwable $unread) {
            // The default would hide a permissions problem; counted (RM-238).
            SwallowedErrors::report(SwallowSite::SearchServerVariable, $unread);

            return $default;
        }

        return $row !== null && is_numeric($row->v) ? (int) $row->v : $default;
    }

    /**
     * How many stopwords this server actually has.
     *
     * The operator's own table when `innodb_ft_server_stopword_table` names
     * one, because §8.16.2's "36 default stopwords" stops being the truth the
     * moment an operator configures their own — and the UI's job is to state
     * what is true of this installation.
     */
    private function stopwordCount(): int
    {
        $table = $this->stopwordTable();

        if ($table !== null) {
            $count = $this->countOfStopwordTable($table);

            if ($count !== null) {
                return $count;
            }
        }

        try {
            /** @var object{n: int|string|null}|null $row */
            $row = DB::selectOne('SELECT COUNT(*) AS n FROM INFORMATION_SCHEMA.INNODB_FT_DEFAULT_STOPWORD');
        } catch (\Throwable $unread) {
            SwallowedErrors::report(SwallowSite::SearchDefaultStopwords, $unread);

            return EngineLimits::SPEC_STOPWORD_COUNT;
        }

        return $row !== null && is_numeric($row->n)
            ? (int) $row->n
            : EngineLimits::SPEC_STOPWORD_COUNT;
    }

    /** The operator's configured stopword table, or null for the default list. */
    private function stopwordTable(): ?string
    {
        try {
            /** @var object{v: string|null}|null $row */
            $row = DB::selectOne('SELECT @@global.innodb_ft_server_stopword_table AS v');
        } catch (\Throwable $unread) {
            SwallowedErrors::report(SwallowSite::SearchStopwordTable, $unread);

            return null;
        }

        $value = $row?->v;

        return is_string($value) && trim($value) !== '' ? $value : null;
    }

    /**
     * Count an operator-configured stopword table, or null.
     *
     * 🛑 The name comes from a **server variable**, not from a request, and it
     * still goes through a strict shape check before it is interpolated: the
     * variable's documented form is `db/table`, and anything else is refused
     * rather than quoted. A server variable is operator input, and §9.3's
     * posture on operator input is the same as on anybody else's — the
     * difference is who is surprised when it is wrong.
     */
    private function countOfStopwordTable(string $table): ?int
    {
        if (preg_match('/^[A-Za-z0-9_$]{1,64}\/[A-Za-z0-9_$]{1,64}$/', $table) !== 1) {
            return null;
        }

        [$schema, $name] = explode('/', $table, 2);

        try {
            /** @var object{n: int|string|null}|null $row */
            $row = DB::selectOne('SELECT COUNT(*) AS n FROM `'.$schema.'`.`'.$name.'`');
        } catch (\Throwable $unread) {
            SwallowedErrors::report(SwallowSite::SearchStopwordTableCount, $unread);

            return null;
        }

        return $row !== null && is_numeric($row->n) ? (int) $row->n : null;
    }

    /**
     * Raw key bytes for a canonical build id.
     *
     * An unparseable id becomes a key that matches nothing rather than an
     * exception — {@see SearchBuildIndex} takes the same direction
     * and says why.
     */
    private static function key(string $buildIdText): string
    {
        return Uuid::tryToBytes($buildIdText) ?? str_repeat("\xff", 16);
    }
}
