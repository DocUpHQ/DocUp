<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Search;

use App\Metrics\SwallowedErrors;
use App\Metrics\SwallowSite;
use App\Models\Project;
use App\Search\Engines\MysqlVocabulary;
use App\Search\Indexer;
use App\Search\ParsedQuery;
use App\Search\QueryParser;
use App\Search\SearchQuery;
use App\Search\SearchResult;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\CommitsSearchDocuments;
use Tests\TestCase;

/**
 * 🛑 RM-422: one word the default engine has not indexed must not empty a
 * search that has others (§8.16.2, §8.16.12).
 */
final class MysqlVocabularyTest extends TestCase
{
    use CommitsSearchDocuments;

    private const string FAKE = 'mysql_vocabulary_test_fake';

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('artifacts');
        // A store of this test's own: what a fake server says must not reach another process's searches.
        config(['cache.default' => 'array']);
    }

    protected function tearDown(): void
    {
        $this->cleanUpCommittedSearchData();

        parent::tearDown();
    }

    /**
     * Through the real pipeline and the real index, as a reader types it.
     *
     * The page holds every small word asked for, so a search that failed for
     * any other reason would fail for the control too.
     */
    public function test_a_question_finds_what_its_longer_words_find(): void
    {
        $fixture = $this->searchFixture('vocab');
        $version = $fixture->version('v1');
        $fixture->publish($version, ['html/index.html' => '<html><body><main><h1 id="top">Quillback</h1><p>How do I back up quillword? It is the v1.2 guide: what\'s kept is on the disk.</p></main></body></html>']);
        $fixture->channels(default: $version, stable: $version, latest: $version);
        app(Indexer::class)->indexProject(Project::withoutGlobalScopes()->findOrFail($fixture->project->id));

        $find = static fn (string $asked): array => app(SearchQuery::class)->forMount($asked, $fixture->mount('/'))->results;

        $this->assertCount(1, $find('back quillword'), 'the control: no small word');

        foreach (['back up quillword', 'how do I back up quillword?', 'the quillword', 'quillword v1.2', "what's quillword", 'back-up quillword', '"back up" quillword'] as $asked) {
            $this->assertCount(1, $find($asked), $asked);
        }

        // §8.16.2 still holds: alone, such a word finds nothing, and a longer word that is absent still counts.
        foreach (['up', 'the', 'is it', 'back up nosuchword'] as $asked) {
            $this->assertSame([], $find($asked), $asked);
        }

        // The excerpt is about what was looked for, and not about every "i".
        $result = $find('how do I back up quillword?')[0];
        $this->assertInstanceOf(SearchResult::class, $result);
        $this->assertSame(['back', 'quillword'], array_values(array_unique(array_map(
            static fn (array $segment): string => mb_strtolower($segment['text']),
            array_filter($result->excerptSegments, static fn (array $segment): bool => $segment['mark']),
        ))));
    }

    /** @return iterable<string, array{string, list<string>, list<string>}> */
    public static function queries(): iterable
    {
        yield 'short words and stopwords go' => ['how do I back up DocUp', ['back', 'DocUp'], []];
        yield 'a word is split where the engine splits it' => ['back-up plan', ['back', 'plan'], []];
        yield 'punctuation joins parts, and one long part is enough' => ['docup:go node.js snake_case', ['docup:go', 'node.js', 'snake_case'], []];
        yield 'no part long enough' => ['v1.2 guide', ['guide'], []];
        yield 'letters are counted, not bytes' => ['été über', ['été', 'über'], []];
        yield 'punctuation at the ends goes' => ['(what is DocUp?)', ['DocUp'], []];
        yield 'what is left of an operator, and OR, which is no operator' => ['nuterm^5 OR other', ['nuterm', 'other'], []];
        yield 'nothing else to look for' => ['up to it', ['up', 'to', 'it'], []];
        yield 'a phrase is never changed' => ['go "is it"', [], ['is it']];
        yield 'and stands alone' => ['"the backup"', [], ['the backup']];
    }

    /**
     * @param  list<string>  $terms
     * @param  list<string>  $phrases
     */
    #[DataProvider('queries')]
    public function test_only_words_with_no_indexed_part_are_left_out(string $asked, array $terms, array $phrases): void
    {
        $query = (new QueryParser)->parse($asked.' project:docs');
        $searchable = (new MysqlVocabulary)->searchable($query);

        $this->assertSame($terms, $searchable->terms);
        $this->assertSame($phrases, $searchable->phrases);
        $this->assertSame($query->scopes, $searchable->scopes, 'a scope is never lost with a word');
        $this->assertSame($query->raw, $searchable->raw);
    }

    /** The operator may lower the minimum, or name a list of their own ("Find shorter words"). */
    public function test_the_servers_own_settings_decide(): void
    {
        $settings = static fn (int $shortest, int $enabled, ?string $named): object => (object) ['shortest' => $shortest, 'enabled' => $enabled, 'named' => $named];

        $this->assertSame(['go', 'back'], $this->onAServer($settings(2, 1, null), ['the'], 'go the back')->terms, 'two letters are indexed there');
        $this->assertSame(['the', 'back'], $this->onAServer($settings(3, 0, null), [], 'go the back')->terms, 'stopwords are off');
        $this->assertSame(['the'], $this->onAServer($settings(3, 1, 'docs/stop_words'), ['Back'], 'the back', 'SELECT value FROM `docs`.`stop_words`')->terms, 'their own list, whatever its case');
        $this->assertSame(['the', 'back'], $this->onAServer($settings(3, 1, 'docs/stop`; DROP TABLE x; --'), ['the'], 'go the back', 'never asked')->terms, 'a name that is not two identifiers is never put in a statement');
    }

    public function test_the_server_is_asked_once_and_not_at_every_search(): void
    {
        $vocabulary = new MysqlVocabulary;
        DB::enableQueryLog();

        foreach (range(1, 3) as $ignored) {
            $vocabulary->searchable((new QueryParser)->parse('back up'));
        }

        $this->assertCount(2, DB::getQueryLog(), 'the settings and the list');
        $this->assertTrue(Cache::has(MysqlVocabulary::CACHE_KEY));
    }

    public function test_a_server_that_will_not_say_costs_no_search(): void
    {
        $before = SwallowedErrors::count(SwallowSite::SearchDefaultStopwords);

        $this->assertSame(['the', 'back'], $this->onAServer(null, [], 'go the back')->terms, 'the documented minimum, and no list');
        $this->assertSame($before + 1, SwallowedErrors::count(SwallowSite::SearchDefaultStopwords));
    }

    /**
     * What is left of a query on a server that answers like this.
     *
     * @param  object|null  $settings  null for a server that refuses
     * @param  list<string>  $stopwords
     * @param  string  $list  the one statement the list may be read with
     */
    private function onAServer(?object $settings, array $stopwords, string $asked, string $list = 'SELECT value FROM INFORMATION_SCHEMA.INNODB_FT_DEFAULT_STOPWORD'): ParsedQuery
    {
        $server = new class($settings, $stopwords, $list) extends Connection
        {
            /** @param  list<string>  $stopwords */
            public function __construct(private readonly ?object $settings, private readonly array $stopwords, private readonly string $list)
            {
                parent::__construct(static fn (): \PDO => throw new \LogicException('the fake server has no PDO'));
            }

            /**
             * @param  string  $query
             * @param  array<mixed>  $bindings
             * @param  bool  $useReadPdo
             */
            public function selectOne($query, $bindings = [], $useReadPdo = true): mixed
            {
                return $this->settings ?? throw new \RuntimeException('refused');
            }

            /**
             * @param  string  $query
             * @param  array<mixed>  $bindings
             * @param  bool  $useReadPdo
             * @param  array<mixed>  $fetchUsing
             * @return list<object>
             */
            public function select($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []): array
            {
                return $query === $this->list
                    ? array_map(static fn (string $word): object => (object) ['value' => $word], $this->stopwords)
                    : throw new \LogicException('asked: '.$query);
            }
        };

        $default = config('database.default');
        DB::extend(self::FAKE, static fn (): Connection => $server);
        config(['database.connections.'.self::FAKE => ['driver' => self::FAKE], 'database.default' => self::FAKE]);
        Cache::forget(MysqlVocabulary::CACHE_KEY);

        try {
            return (new MysqlVocabulary)->searchable((new QueryParser)->parse($asked));
        } finally {
            config(['database.default' => $default]);
            DB::purge(self::FAKE);
        }
    }
}
