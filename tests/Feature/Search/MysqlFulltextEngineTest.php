<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Search;

use App\Auth\AccessLevel;
use App\Search\AuthorisedScope;
use App\Search\DocumentHit;
use App\Search\EngineLimits;
use App\Search\Engines\MysqlFulltextEngine;
use App\Search\ExtractedFrom;
use App\Search\ParsedQuery;
use App\Search\ScopeFact;
use App\Search\Section;
use App\Search\SectionBatch;
use App\Support\Uuid;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\CommitsSearchDocuments;
use Tests\TestCase;

/**
 * The default engine's own guards and fallbacks, asked directly.
 *
 * {@see EngineContractTest} reaches the engine through `SearchQuery`, which
 * answers an empty query or an empty scope itself and never asks the engine.
 * So the engine's own guards, and its readings of the server's FULLTEXT
 * settings, were exercised by nothing. The engine is §8.16.6's last line, and
 * a guard nothing tests is a guard a refactor removes.
 *
 * 🛑 Committed rows, not a transaction: InnoDB FULLTEXT cannot see an
 * uncommitted row ({@see CommitsSearchDocuments} says how that was found).
 * tearDown() deletes every build this file writes.
 */
final class MysqlFulltextEngineTest extends TestCase
{
    /** The connection {@see self::askingAFakeServer()} puts in front of the engine. */
    private const string FAKE = 'mysql_fulltext_engine_test_fake';

    private MysqlFulltextEngine $engine;

    /** @var list<string> every build written, as text, for tearDown() */
    private array $builds = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->engine = new MysqlFulltextEngine;
    }

    protected function tearDown(): void
    {
        foreach ($this->builds as $build) {
            DB::table('search_documents')->where('build_id', Uuid::toBytes($build))->delete();
        }

        parent::tearDown();
    }

    /**
     * 🛑 §8.16.6: the scope is the whole of the visibility filter. An empty
     * scope matches nothing, even where the same query matches with a scope.
     */
    public function test_an_empty_scope_matches_nothing_the_query_would(): void
    {
        $build = $this->write([$this->section('guide.html', 'A needle in the haystack.')]);

        $this->assertCount(1, $this->engine->search($this->parsed('needle'), $this->scopeOf($build), 10), 'the control');
        $this->assertSame([], $this->engine->search($this->parsed('needle'), new AuthorisedScope([]), 10));
    }

    /**
     * §8.16.12's degradation rule: a query that leaves nothing to match is no
     * results, never an error. An empty query is the same answer.
     */
    public function test_a_query_with_nothing_left_to_match_finds_nothing(): void
    {
        $build = $this->write([$this->section('guide.html', 'A needle in the haystack.')]);
        $operators = new ParsedQuery(terms: ['+-*', '~'], phrases: ['"<>"'], scopes: [], raw: '+-* ~ "<>"');
        $empty = new ParsedQuery(terms: [], phrases: [], scopes: [], raw: '');

        $this->assertSame([], $this->engine->search($operators, $this->scopeOf($build), 10));
        $this->assertSame([], $this->engine->search($empty, $this->scopeOf($build), 10));
    }

    /**
     * A row whose build key is no UUID is skipped. The scope matched it, so the
     * column is damaged, and one damaged row must not fail a reader's search.
     */
    public function test_a_row_whose_build_key_is_damaged_is_skipped(): void
    {
        $damaged = '00000000-0000-0000-0000-000000000000';
        $this->builds[] = $damaged;
        $this->engine->writeSections($this->batch($damaged, [$this->section('damaged.html', 'A needle in a damaged row.')]));
        $build = $this->write([$this->section('guide.html', 'A needle in the haystack.')]);

        $hits = $this->engine->search(
            $this->parsed('needle'),
            new AuthorisedScope([$this->fact($damaged), $this->fact($build)]),
            10,
        );

        $this->assertSame([$build], array_map(static fn (DocumentHit $hit): string => $hit->buildId, $hits));
    }

    /**
     * 🛑 RM-284: where a search starts from decides how long it takes and
     * nothing else. Both ways find the same sections, in the same order, with
     * the same scores, and neither sees past the scope.
     *
     * @param  list<string>  $terms
     * @param  list<string>  $phrases
     * @param  list<string>  $expected
     */
    #[DataProvider('searchesAskedBothWays')]
    public function test_both_ways_of_searching_find_the_same(array $terms, array $phrases, array $expected): void
    {
        $build = $this->write([
            new Section(path: 'title.html', anchor: null, title: 'Needle', headingPath: '', pageTitle: 'T', content: 'The thread and nothing else here.'),
            new Section(path: 'heading.html', anchor: 'a', title: 'Guide', headingPath: 'Needle', pageTitle: 'T', content: 'The thread is blue.'),
            new Section(path: 'body.html', anchor: null, title: 'Guide', headingPath: '', pageTitle: 'T', content: 'A blue needle with a thread.'),
            new Section(path: 'buried.html', anchor: null, title: 'Guide', headingPath: '', pageTitle: 'T', content: 'A needle nobody should see first.', rank: -10),
            new Section(path: 'other.html', anchor: null, title: 'Guide', headingPath: '', pageTitle: 'T', content: 'Only a button.'),
        ]);
        $this->write([$this->section('elsewhere.html', 'A blue needle with a thread, in a build that is not in scope.')]);
        $this->engine->writeSections($this->batch($build, [$this->section('old.html', 'A blue needle with a thread, in another generation.')], generation: 2));

        $query = new ParsedQuery(terms: $terms, phrases: $phrases, scopes: [], raw: 'raw');
        $fromScope = (new MysqlFulltextEngine(PHP_INT_MAX - 1))->search($query, $this->scopeOf($build), 10);
        $fromTerm = (new MysqlFulltextEngine(0))->search($query, $this->scopeOf($build), 10);

        $this->assertEquals($fromTerm, $fromScope);
        $this->assertSame($expected, array_map(static fn (DocumentHit $hit): string => $hit->path, $fromScope));
    }

    /**
     * 🛑 The order of a reader's results does not move when a build they
     * cannot see gains sections. It was InnoDB's score, which counts how
     * often a word occurs across the whole index, so two planted pages told a
     * tenant how many sections of other tenants' private pages held any word
     * (RM-795, B27-9; §8.12.21).
     */
    public function test_the_order_does_not_depend_on_builds_out_of_scope(): void
    {
        $mine = $this->write([
            $this->section('a.html', 'projectfalcon projectfalcon projectfalcon projectfalcon zqxword'),
            $this->section('b.html', 'projectfalcon zqxword zqxword zqxword zqxword'),
        ]);
        $query = new ParsedQuery(terms: ['projectfalcon', 'zqxword'], phrases: [], scopes: [], raw: 'raw');
        $order = fn (): array => array_map(static fn (DocumentHit $hit): string => $hit->path, $this->engine->search($query, $this->scopeOf($mine), 10));

        $before = $order();

        $sections = [];

        for ($i = 0; $i < 40; $i++) {
            $sections[] = $this->section('other-'.$i.'.html', 'projectfalcon appears in somebody else\'s private page '.$i);
        }

        $this->write($sections);

        $this->assertSame($before, $order(), 'another tenant\'s pages moved the reader\'s results');
    }

    /** @return iterable<string, array{list<string>, list<string>, list<string>}> */
    public static function searchesAskedBothWays(): iterable
    {
        yield 'a term, with a page ranked last still found' => [['needle'], [], ['title.html', 'heading.html', 'body.html', 'buried.html']];
        yield 'two terms, both needed' => [['needle', 'blue'], [], ['heading.html', 'body.html']];
        yield 'a phrase' => [[], ['blue needle'], ['body.html']];
        yield 'a term that is not there' => [['haystack'], [], []];
    }

    /** RM-284: a scope of exactly the limit starts from the scope, and one section more does not. */
    public function test_a_search_starts_from_a_small_scope_and_not_from_a_large_one(): void
    {
        $build = $this->write([
            $this->section('one.html', 'A needle.'),
            $this->section('two.html', 'Another needle.'),
            $this->section('three.html', 'A third needle.'),
        ]);

        foreach ([3 => true, 2 => false] as $limit => $fromScope) {
            $asked = [];
            DB::listen(static function (QueryExecuted $query) use (&$asked): void {
                $asked[] = $query->sql;
            });

            $hits = (new MysqlFulltextEngine($limit))->search($this->parsed('needle'), $this->scopeOf($build), 10);

            $this->assertCount(3, $hits);
            $search = implode("\n", array_filter($asked, static fn (string $sql): bool => str_contains($sql, 'relevance')));
            $this->assertSame($fromScope, str_contains($search, 'HAVING matched > 0'), 'a limit of '.$limit);
            $this->assertSame(! $fromScope, str_contains($search, 'WHERE MATCH'), 'a limit of '.$limit);
        }
    }

    /**
     * The indexer skips a build whose sections exist, so the answer has to
     * name the generation and the extractor version that wrote them. Any
     * other answer either reindexes for nothing or keeps a stale extraction.
     */
    public function test_has_sections_answers_for_the_generation_and_extractor_that_wrote_them(): void
    {
        $build = $this->write([$this->section('guide.html', 'A needle in the haystack.')], generation: 2, extractorVersion: 3);

        $this->assertTrue($this->engine->hasSections($build, 2, 3));
        $this->assertFalse($this->engine->hasSections($build, 1, 3), 'another generation');
        $this->assertFalse($this->engine->hasSections($build, 2, 4), 'another extractor version');
        $this->assertFalse($this->engine->hasSections($this->newBuild(), 2, 3), 'another build');
    }

    /** A page with no sections writes nothing, and is no error. */
    public function test_an_empty_batch_writes_nothing(): void
    {
        $build = $this->newBuild();

        $this->engine->writeSections($this->batch($build, []));

        $this->assertFalse($this->engine->hasSections($build, 1, 1));
    }

    /**
     * 🛑 A server that will not say falls back to §8.16.2's figures. The
     * limits are read to render a settings page, and a failed read must not
     * take the page down.
     */
    public function test_a_server_that_will_not_say_gives_the_documented_figures(): void
    {
        $limits = $this->askingAFakeServer([]);

        $this->assertSame(EngineLimits::SPEC_MIN_TOKEN_SIZE, $limits->minTokenSize);
        $this->assertSame(84, $limits->maxTokenSize);
        $this->assertSame(EngineLimits::SPEC_STOPWORD_COUNT, $limits->stopwordCount);
        $this->assertNull($limits->stopwordTable);
    }

    /** A setting the server answers with something other than a number is not believed. */
    public function test_a_setting_that_is_not_a_number_gives_the_documented_figure(): void
    {
        $limits = $this->askingAFakeServer([
            'SELECT @@global.innodb_ft_min_token_size AS v' => (object) ['v' => 'three'],
            'SELECT @@global.innodb_ft_max_token_size AS v' => (object) ['v' => '50'],
            'SELECT COUNT(*) AS n FROM INFORMATION_SCHEMA.INNODB_FT_DEFAULT_STOPWORD' => (object) ['n' => 'many'],
        ]);

        $this->assertSame(EngineLimits::SPEC_MIN_TOKEN_SIZE, $limits->minTokenSize);
        $this->assertSame(50, $limits->maxTokenSize);
        $this->assertSame(EngineLimits::SPEC_STOPWORD_COUNT, $limits->stopwordCount);
    }

    /**
     * §8.16.2: an operator's own stopword table replaces the default list, so
     * its rows are the count the page states.
     */
    public function test_an_operators_stopword_table_is_the_count(): void
    {
        $limits = $this->askingAFakeServer([
            'SELECT @@global.innodb_ft_server_stopword_table AS v' => (object) ['v' => 'docs/stop_words'],
            'SELECT COUNT(*) AS n FROM `docs`.`stop_words`' => (object) ['n' => '7'],
        ]);

        $this->assertSame(7, $limits->stopwordCount);
        $this->assertSame('docs/stop_words', $limits->stopwordTable);
    }

    /**
     * 🛑 The table's name is the server's setting, and it is quoted into SQL.
     * A name that is not two identifiers is never queried; the default
     * list's count is given instead.
     */
    public function test_a_stopword_table_name_that_is_not_two_identifiers_is_never_queried(): void
    {
        $asked = [];
        $limits = $this->askingAFakeServer([
            'SELECT @@global.innodb_ft_server_stopword_table AS v' => (object) ['v' => 'docs/stop`; DROP TABLE x; --'],
            'SELECT COUNT(*) AS n FROM INFORMATION_SCHEMA.INNODB_FT_DEFAULT_STOPWORD' => (object) ['n' => '36'],
        ], $asked);

        $this->assertSame(36, $limits->stopwordCount);
        $this->assertSame([], array_values(array_filter($asked, static fn (string $sql): bool => str_contains($sql, 'stop`'))));
    }

    /**
     * A stopword table that cannot be counted, or whose count is not a
     * number, falls back to the default list's count rather than failing.
     */
    public function test_a_stopword_table_that_cannot_be_counted_falls_back_to_the_default_list(): void
    {
        $unreadable = $this->askingAFakeServer([
            'SELECT @@global.innodb_ft_server_stopword_table AS v' => (object) ['v' => 'docs/stop_words'],
            'SELECT COUNT(*) AS n FROM INFORMATION_SCHEMA.INNODB_FT_DEFAULT_STOPWORD' => (object) ['n' => '30'],
        ]);
        $nonsense = $this->askingAFakeServer([
            'SELECT @@global.innodb_ft_server_stopword_table AS v' => (object) ['v' => 'docs/stop_words'],
            'SELECT COUNT(*) AS n FROM `docs`.`stop_words`' => (object) ['n' => 'unknown'],
            'SELECT COUNT(*) AS n FROM INFORMATION_SCHEMA.INNODB_FT_DEFAULT_STOPWORD' => (object) ['n' => '31'],
        ]);

        $this->assertSame(30, $unreadable->stopwordCount);
        $this->assertSame(31, $nonsense->stopwordCount);
    }

    // --------------------------------------------------------------- helpers

    /**
     * The engine's limits, read through a server that answers only `$answers`
     * and refuses every other query.
     *
     * A fake connection, because the failures this file needs are a server's
     * refusals, and the test database is shared: changing its global settings
     * would change every other test's answers.
     *
     * @param  array<string, object>  $answers  SQL → the row it returns
     * @param  list<string>  $asked  filled with every query the engine sent
     */
    private function askingAFakeServer(array $answers, array &$asked = []): EngineLimits
    {
        $server = new class($answers) extends Connection
        {
            /** @var list<string> */
            public array $asked = [];

            /**
             * No PDO: every query this server answers is answered by
             * selectOne() below, and reaching for a PDO is a query it was
             * never meant to be asked.
             *
             * @param  array<string, object>  $answers
             */
            public function __construct(private readonly array $answers)
            {
                parent::__construct(static fn (): \PDO => throw new \LogicException('the fake server has no PDO'));
            }

            /**
             * @param  string  $query
             * @param  array<mixed>  $bindings
             * @param  bool  $useReadPdo
             *
             * @throws \RuntimeException for any query it has no answer to
             */
            public function selectOne($query, $bindings = [], $useReadPdo = true): mixed
            {
                $this->asked[] = $query;

                return $this->answers[$query] ?? throw new \RuntimeException('refused: '.$query);
            }
        };

        $default = config('database.default');
        DB::extend(self::FAKE, static fn (): Connection => $server);
        config(['database.connections.'.self::FAKE => ['driver' => self::FAKE], 'database.default' => self::FAKE]);

        try {
            return $this->engine->limits();
        } finally {
            config(['database.default' => $default]);
            DB::purge(self::FAKE);
            $asked = $server->asked;
        }
    }

    /**
     * @param  list<Section>  $sections
     * @return string the build's id, as text
     */
    private function write(array $sections, int $generation = 1, int $extractorVersion = 1): string
    {
        $build = $this->newBuild();
        $this->engine->writeSections($this->batch($build, $sections, $generation, $extractorVersion));

        return $build;
    }

    private function newBuild(): string
    {
        $build = Uuid::toText(Uuid::v7());
        $this->builds[] = $build;

        return $build;
    }

    /** @param  list<Section>  $sections */
    private function batch(string $build, array $sections, int $generation = 1, int $extractorVersion = 1): SectionBatch
    {
        return new SectionBatch(
            buildId: $build,
            buildGeneration: $generation,
            language: 'en',
            extractedFrom: ExtractedFrom::Html,
            extractorVersion: $extractorVersion,
            sections: $sections,
        );
    }

    private function section(string $path, string $content): Section
    {
        return new Section(path: $path, anchor: null, title: 'Guide', headingPath: '', pageTitle: 'Guide', content: $content);
    }

    private function parsed(string $term): ParsedQuery
    {
        return new ParsedQuery(terms: [$term], phrases: [], scopes: [], raw: $term);
    }

    private function scopeOf(string $build): AuthorisedScope
    {
        return new AuthorisedScope([$this->fact($build)]);
    }

    /** Everything but the build key is what the engine never reads. */
    private function fact(string $build): ScopeFact
    {
        return new ScopeFact(
            projectId: Uuid::toText(Uuid::v7()),
            projectSlug: 'engine',
            versionId: Uuid::toText(Uuid::v7()),
            versionSlug: 'latest',
            manifestId: null,
            buildId: $build,
            buildGeneration: 1,
            language: 'en',
            scope: AccessLevel::Public,
            minAccess: null,
            channel: 'latest',
        );
    }
}
