<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Metrics;

use App\Auth\Providers\Bindings;
use App\Auth\Providers\BindingState;
use App\Metrics\SwallowedErrors;
use App\Metrics\SwallowSite;
use App\Readers\Containment;
use App\Search\EngineLimits;
use App\Search\Engines\MysqlFulltextEngine;
use App\Search\SearchRanking;
use App\Search\SectionExtractor;
use App\Support\Uuid;
use Illuminate\Cache\ArrayStore;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * RM-238: the fail-open catches that still swallowed what they caught.
 *
 * Each case forces its catch the way the failure would really arrive, then
 * reads the count. Before RM-238 every one of these answered the same way and
 * left nothing behind; the answer is unchanged, and the count is what is new.
 * The two analytics sites are proven where their requests already are
 * (BrokenLinkTest, ConsentScopeTest), and the provider driver in
 * ProviderCorpusTest beside the bindings it needs.
 */
final class SwallowSitesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        SwallowedErrors::forgetThrottle();
    }

    protected function tearDown(): void
    {
        SwallowedErrors::forgetThrottle();

        parent::tearDown();
    }

    /** A page the parser refuses is unindexed, and counted. */
    public function test_a_page_the_parser_refuses_is_counted(): void
    {
        $before = SwallowedErrors::count(SwallowSite::SearchDocumentParse);

        $extractor = new SectionExtractor(static fn (string $html): never => throw new \RuntimeException('parser refused'));

        $this->assertSame([], $extractor->extract('index.html', '<h1>Title</h1><p>Body</p>', SearchRanking::none()));
        $this->assertSame($before + 1, SwallowedErrors::count(SwallowSite::SearchDocumentParse));
    }

    /** An unreadable verdict is still `never_run`, and now says it was unreadable. */
    public function test_an_unreadable_containment_verdict_is_counted(): void
    {
        $disk = Storage::disk('local');
        $path = 'containment-self-test.json';
        $previous = $disk->exists($path) ? $disk->get($path) : null;

        $before = SwallowedErrors::count(SwallowSite::ContainmentVerdictRead);

        try {
            $disk->put($path, '{not json');

            $this->assertNull(app(Containment::class)->verdict());
            $this->assertSame($before + 1, SwallowedErrors::count(SwallowSite::ContainmentVerdictRead));
        } finally {
            $previous === null ? $disk->delete($path) : $disk->put($path, $previous);
        }
    }

    /** A dependency that fails the readiness probe is a 503, and its cause is counted. */
    public function test_a_failed_readiness_probe_is_counted(): void
    {
        Cache::extend('refusing', fn () => Cache::repository(new class extends ArrayStore
        {
            public function get($key): mixed
            {
                throw new \RuntimeException('cache is down');
            }
        }));
        config(['cache.stores.refusing' => ['driver' => 'refusing'], 'cache.default' => 'refusing']);

        $before = SwallowedErrors::count(SwallowSite::ReadinessProbe);

        $this->get('/_/health/ready')->assertStatus(503)->assertJsonPath('checks.cache', false);

        $this->assertSame($before + 1, SwallowedErrors::count(SwallowSite::ReadinessProbe));
    }

    /**
     * 🛑 Sealed secrets that will not open degrade the binding, and are
     * counted: a KEK rotated without its predecessor does this to every
     * binding at once.
     */
    public function test_secrets_that_will_not_open_are_counted(): void
    {
        $before = SwallowedErrors::count(SwallowSite::BindingSecretsOpen);

        $context = app(Bindings::class)->contextFor([
            'id' => Uuid::v7(),
            'type' => 'oidc',
            'state' => BindingState::Active->value,
            'name' => 'corporate',
            'envelope_version' => 1,
            'kek_fingerprint' => 'not-this-installations-key',
            'wrapped_key' => 'AAAA',
            'ciphertext' => 'sealed by someone else',
        ]);

        $this->assertSame(BindingState::Degraded, $context->state);
        $this->assertSame($before + 1, SwallowedErrors::count(SwallowSite::BindingSecretsOpen));
    }

    /**
     * The engine falls back to §8.16.2's figures when the server will not
     * say, and each refusal is counted, so a permissions problem is not
     * mistaken for a server running the defaults.
     *
     * The stopword table count is only asked for when the server names an
     * operator's table, which a test cannot configure server-wide; the
     * database is answered through a stand-in for exactly this call.
     */
    public function test_engine_settings_the_server_will_not_give_are_counted(): void
    {
        $engine = new MysqlFulltextEngine;
        $sites = [
            SwallowSite::SearchServerVariable,
            SwallowSite::SearchStopwordTable,
            SwallowSite::SearchStopwordTableCount,
            SwallowSite::SearchDefaultStopwords,
        ];
        $before = array_map(SwallowedErrors::count(...), $sites);

        $limits = $this->withDatabaseAnswering(
            static fn (string $query): object => str_contains($query, 'innodb_ft_server_stopword_table')
                ? (object) ['v' => 'docup/stopwords']
                : throw new \RuntimeException('denied'),
            $engine->limits(...),
        );

        $this->assertSame(EngineLimits::SPEC_MIN_TOKEN_SIZE, $limits->minTokenSize);
        $this->assertSame(EngineLimits::SPEC_STOPWORD_COUNT, $limits->stopwordCount);
        $this->assertSame(
            [$before[0] + 2, $before[1], $before[2] + 1, $before[3] + 1],
            array_map(SwallowedErrors::count(...), $sites),
            'two variables, the operator table\'s count, then the default list',
        );

        $this->withDatabaseAnswering(static fn (string $query): never => throw new \RuntimeException('denied'), $engine->limits(...));

        $this->assertSame($before[1] + 2, SwallowedErrors::count(SwallowSite::SearchStopwordTable));
    }

    /**
     * Run $call with `DB::selectOne()` answered by $answer, then put the real
     * database back whatever happened.
     *
     * @template T
     *
     * @param  \Closure(string): ?object  $answer
     * @param  \Closure(): T  $call
     * @return T
     */
    private function withDatabaseAnswering(\Closure $answer, \Closure $call): mixed
    {
        $real = DB::getFacadeRoot();

        DB::swap(new class($real, $answer)
        {
            public function __construct(private readonly object $real, private readonly \Closure $answer) {}

            /** @param  array<mixed>  $bindings */
            public function selectOne(string $query, array $bindings = [], bool $useReadPdo = true): ?object
            {
                return ($this->answer)($query);
            }

            /** @param  array<mixed>  $arguments */
            public function __call(string $method, array $arguments): mixed
            {
                return $this->real->{$method}(...$arguments);
            }
        });

        try {
            return $call();
        } finally {
            DB::swap($real);
        }
    }
}
