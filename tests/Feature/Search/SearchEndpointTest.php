<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Search;

use App\Access\ReaderContext;
use App\Addons\AddonsContract;
use App\Auth\OrganisationContext;
use App\Auth\Role;
use App\Http\Controllers\Serving\DocumentController;
use App\Http\Controllers\Serving\SearchController;
use App\Http\Middleware\TrustEdgeProxies;
use App\Models\Project;
use App\Models\User;
use App\Readers\Grants\Grant;
use App\Readers\ReaderCookies;
use App\Readers\ReaderResolver;
use App\Readers\ReaderSessions;
use App\Search\Indexer;
use App\Search\SearchContract;
use App\Search\SearchDriver;
use App\Search\SearchEngine;
use App\Search\SearchPlaces;
use App\Search\SearchQuery;
use App\Serving\PenaltyBox;
use App\Support\Uuid;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\CommitsSearchDocuments;
use Tests\Support\SearchFixture;
use Tests\TestCase;

/**
 * 🛑 §17's Phase 30 exit criteria for the reader-facing endpoint.
 *
 * > "Anonymous and member queries on the same string return different result
 * > sets. A `<script>` query round-trips escaped. An injected `filter`
 * > parameter is ignored. 500 queries trip the penalty box and return 429 with
 * > `Retry-After`. No search-engine token is reachable from a browser."
 *
 * ## 🛑 Why these go through the real HTTP pipeline and not through SearchQuery
 *
 * The authorisation half of the first criterion was once asserted through
 * {@see SearchQuery} directly, which is not what the criterion says.
 * "Anonymous and member queries" are *requests*, and two defects were found
 * that a service-level test cannot see and did not see:
 *
 * 1. {@see PenaltyBox} had no call site in `app/` at all, so §8.11.8's limiter
 *    was unreachable while its unit tests passed.
 * 2. {@see TrustEdgeProxies} was registered only on the `web` group, and the
 *    documentation origin has no middleware group — so `$request->ip()` here
 *    was the edge container's address.
 *
 * Both are properties of the *pipeline*. So every assertion here is made by
 * building a `Request` and handing it to the kernel, which is the only way a
 * test can fail for the reason a reader would suffer.
 */
final class SearchEndpointTest extends TestCase
{
    /**
     * 🛑 Not `DatabaseTransactions`: InnoDB FULLTEXT indexes are written at
     * **commit**, so inside a wrapping transaction every document is invisible
     * to `MATCH … AGAINST` while being perfectly visible to a `SELECT`. The
     * trait says it at length.
     */
    use CommitsSearchDocuments;

    /**
     * 🛑 Keys that match the credential pattern and are not credentials.
     *
     * @var list<string>
     */
    private const array NOT_CREDENTIALS = ['branding.theme.tokens'];

    private OrganisationContext $context;

    private SearchFixture $fixture;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('artifacts');
        Cache::flush();

        $this->context = app(OrganisationContext::class);
        $this->fixture = $this->searchFixture('endpoint');
    }

    protected function tearDown(): void
    {
        $this->cleanUpCommittedSearchData();

        /*
         * 🛑 `Request::setTrustedProxies()` is static and process-wide, so a
         * test that configured an edge would otherwise leave every later test
         * in this process trusting `X-Forwarded-For`. That is the kind of
         * leakage that makes a security test pass for the wrong reason in one
         * file and fail inexplicably in another.
         */
        Request::setTrustedProxies([], 0);

        parent::tearDown();
    }

    // ------------------------------------------------------------------- 1

    /**
     * 🛑 "Anonymous and member queries on the same string return different
     * result sets."
     *
     * The same index, the same path, the same query string. Nothing changes
     * except the cookie, which is what §8.16.6's "visibility filtering is
     * applied server-side only" is worth.
     */
    public function test_an_anonymous_reader_and_a_member_get_different_result_sets(): void
    {
        $open = $this->fixture->version('v-open');
        $shut = $this->fixture->version('v-shut', visibility: 'members');

        $this->fixture->publish($open, $this->page('openword', 'open'));
        $this->fixture->publish($shut, $this->page('shutword', 'shut'));
        $this->fixture->channels(default: $open, stable: $shut, latest: $open);

        app(Indexer::class)->indexProject($this->fixture->project);

        $anonymous = $this->search('shutword');

        $anonymous->assertOk();
        $this->assertSame(
            [],
            $this->resultsOf($anonymous),
            'the members version is absent for an anonymous reader',
        );

        /*
         * 🛑 The control, in the same breath. Without it this test would pass
         * for a project whose whole index was unreachable — a different bug
         * wearing the same empty list.
         */
        $this->assertNotSame([], $this->resultsOf($this->search('openword')));

        $member = $this->search('shutword', cookies: [
            ReaderCookies::SESSION => $this->signIn(),
        ]);

        $member->assertOk();

        $results = $this->resultsOf($member);

        $this->assertNotSame([], $results, 'and present for a member');
        $this->assertSame('v-shut', $results[0]['version']);
        $this->assertStringStartsWith('/en/v-shut/', (string) $results[0]['href']);
    }

    /**
     * 🛑 A version withdrawn from serving leaves search at the same moment
     * (RM-234, P40-F24).
     *
     * Its index rows stay until the sweeper reaches them, and search once
     * answered from them, with results for pages serving would not
     * answer. The rows carried the old ceiling, so it was never a widening:
     * it was search and serving disagreeing about what exists.
     */
    public function test_a_withdrawn_version_leaves_search_when_it_leaves_serving(): void
    {
        $open = $this->fixture->version('v-open');
        $old = $this->fixture->version('v-old');

        $this->fixture->publish($open, $this->page('openword', 'open'));
        $this->fixture->publish($old, $this->page('oldword', 'old'));
        // `stable` when the indexer ran, which is how its pages reached the index.
        $this->fixture->channels(default: $open, stable: $old, latest: $open);

        app(Indexer::class)->indexProject($this->fixture->project);

        // The control: before it is withdrawn, the version is found.
        $this->assertNotSame([], $this->resultsOf($this->search('oldword')), 'a published version is searchable');

        $old->forceFill(['active' => false])->save();

        $this->assertSame([], $this->resultsOf($this->search('oldword')), 'a deactivated version is not');
        $this->assertNotSame([], $this->resultsOf($this->search('openword')), 'and the rest of the project still is');

        // 🛑 And a hidden one, at once, as the flyout loses it (RM-796, B28-11).
        $old->forceFill(['active' => true, 'listed' => false])->save();
        $this->assertSame([], $this->resultsOf($this->search('oldword')), 'a hidden version stayed in search until the next pass');
    }

    // ------------------------------------------------------------------- 2

    /**
     * 🛑 "An injected `filter` parameter is ignored."
     *
     * §8.16.12: "Filter expressions MUST NOT be accepted from the client in any
     * form; scope filters are parsed from the query string and re-derived
     * server-side against the authorised view."
     *
     * Every spelling an engine or a copied snippet might use is sent at once,
     * by an anonymous reader, naming the private version explicitly. The
     * assertion is that the answer is identical to the one with no parameters
     * at all — not that the request was refused. A refusal would be a denylist
     * somebody has to keep complete;
     * {@see SearchController} reads three named
     * parameters instead, and a method that reads three things cannot have an
     * incomplete denylist.
     */
    public function test_an_injected_filter_parameter_is_ignored(): void
    {
        $open = $this->fixture->version('v-open');
        $shut = $this->fixture->version('v-shut', visibility: 'members');

        $this->fixture->publish($open, $this->page('openword', 'open'));
        $this->fixture->publish($shut, $this->page('shutword', 'shut'));
        $this->fixture->channels(default: $open, stable: $shut, latest: $open);

        app(Indexer::class)->indexProject($this->fixture->project);

        $injected = $this->search('shutword', extra: [
            'filter' => 'version_slug = "v-shut"',
            'fq' => 'visibility:members',
            'facetFilters' => '[["version_slug:v-shut"]]',
            'scope' => 'all',
            'project' => (string) $this->fixture->project->slug,
            'version' => 'v-shut',
            'visibility' => 'members',
            'min_access' => 'public',
        ]);

        $injected->assertOk();
        $this->assertSame(
            [],
            $this->resultsOf($injected),
            'no client-supplied filter widened an anonymous reader\'s view',
        );

        /*
         * 🛑 And the same parameters cannot *narrow* a view either, which is
         * the half that is easy to forget: a `project` or `version` parameter
         * read from the query string would make the public result disappear
         * here, and a reader would be told "no results" for a page they can
         * read. "Ignored" has to mean ignored in both directions.
         */
        $this->assertNotSame([], $this->resultsOf($this->search('openword', extra: [
            'filter' => 'version_slug = "nothing-like-this"',
            'version' => 'v-shut',
        ])));
    }

    // ------------------------------------------------------------------- 3

    /**
     * 🛑 A query that is not UTF-8 is answered, not a 500. `q=%FF`, or an old
     * Latin-1 link such as `q=caf%E9`, reached the JSON encoder raw on every
     * documentation host (RM-808, B22-9).
     */
    public function test_a_query_that_is_not_utf8_is_answered_with_valid_json(): void
    {
        foreach (["\xFF", "caf\xE9"] as $query) {
            $response = $this->search($query);

            $response->assertOk();
            $this->assertIsArray(json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR));
            $this->assertTrue(mb_check_encoding((string) $response->json('query'), 'UTF-8'));
        }
    }

    /**
     * 🛑 "A `<script>` query round-trips escaped."
     *
     * Asserted on the **bytes**, which is the only form of this assertion that
     * means anything: `JSON_HEX_TAG` and friends mean the sequence `<script`
     * never appears in the response at all, so the escaping survives the body
     * being written somewhere it should not be. A test that decoded the JSON
     * first and compared strings would pass equally well against a response
     * that embedded the tag raw.
     */
    public function test_a_script_query_round_trips_escaped(): void
    {
        $hostile = '<script>alert("1")</script>&\'';

        $response = $this->search($hostile);

        $response->assertOk();

        $body = (string) $response->getContent();

        $this->assertStringNotContainsString('<script', $body, 'the raw tag is not in the body');
        $this->assertStringNotContainsString('<', $body);
        $this->assertStringNotContainsString('>', $body);
        $this->assertStringNotContainsString('&', $body);
        $this->assertStringNotContainsString("'", $body);

        /*
         * 🛑 And it is still the *same query* after decoding — escaped, not
         * sanitised. A controller that stripped the tag would satisfy every
         * assertion above while having changed what the reader typed, which is
         * how a search box comes to disagree with its own results.
         */
        $decoded = json_decode($body, true);

        $this->assertIsArray($decoded);
        $this->assertSame($hostile, $decoded['query']);
        $this->assertSame(SearchContract::VERSION, $decoded['version']);
    }

    // ------------------------------------------------------------------- 4

    /**
     * 🛑 "500 queries trip the penalty box and return 429 with `Retry-After`."
     *
     * Five hundred real requests. Not sixty `record()` calls against a
     * constructed {@see PenaltyBox} — that is what an earlier test did, and it
     * is why nobody noticed that the class had no call site.
     */
    public function test_five_hundred_queries_trip_the_penalty_box_and_return_429(): void
    {
        $this->holdTheLimiterStill();

        $statuses = [];
        $retryAfter = null;

        for ($i = 0; $i < 500; $i++) {
            $response = $this->search('anything'.$i, server: ['REMOTE_ADDR' => '198.51.100.9']);

            $status = $response->getStatusCode();
            $statuses[$status] = ($statuses[$status] ?? 0) + 1;

            if ($status === 429 && $retryAfter === null) {
                $retryAfter = $response->headers->get('Retry-After');
            }
        }

        $this->assertArrayHasKey(429, $statuses, '500 queries from one source trip the penalty box');

        /*
         * 🛑 The free allowance and not one request more. §8.11.8 makes this
         * progressive rather than a fixed window, so the number of answered
         * requests is bounded by {@see PenaltyBox::FREE_PER_MINUTE} — a limiter
         * that re-opened after each penalty would answer far more than sixty of
         * these and would still "return 429" somewhere in the run.
         */
        $this->assertSame(
            PenaltyBox::FREE_PER_MINUTE,
            $statuses[200] ?? 0,
            'exactly the free allowance was answered',
        );
        $this->assertSame(500 - PenaltyBox::FREE_PER_MINUTE, $statuses[429]);

        $this->assertNotNull($retryAfter, '§17 names Retry-After explicitly');
        $this->assertMatchesRegularExpression('/^[1-9][0-9]*$/', (string) $retryAfter);
        $this->assertLessThanOrEqual(PenaltyBox::MAX_PENALTY_SECONDS, (int) $retryAfter);
    }

    /**
     * 🛑 RM-626 (§8.11.8): a new address in the same IPv6 /64 for every
     * request shares one budget. Each address used to have its own.
     */
    public function test_a_slash_64_shares_one_budget(): void
    {
        $this->holdTheLimiterStill();
        $statuses = [];

        for ($i = 0; $i <= PenaltyBox::FREE_PER_MINUTE; $i++) {
            $status = $this->search('x'.$i, server: ['REMOTE_ADDR' => '2001:db8:7:7::'.dechex($i + 1)])->getStatusCode();
            $statuses[$status] = ($statuses[$status] ?? 0) + 1;
        }

        $this->assertArrayHasKey(429, $statuses, '🛑 one /64 searched without limit by changing address');
        $this->assertSame(200, $this->search('control', server: ['REMOTE_ADDR' => '2001:db8:7:8::1'])->getStatusCode(), 'the next /64 is not held');
    }

    /**
     * 🛑 RM-622 (§8.11.8): `/_/search/`, with a trailing slash, is limited as
     * `/_/search` is. It reached the same search and was neither limited nor
     * counted, so one source could search as fast as it liked.
     */
    public function test_a_trailing_slash_is_limited_as_well(): void
    {
        $this->holdTheLimiterStill();
        $statuses = [];

        for ($i = 0; $i <= PenaltyBox::FREE_PER_MINUTE; $i++) {
            $status = $this->read(SearchContract::PATH.'/', [SearchContract::QUERY => 'x'.$i], [], ['REMOTE_ADDR' => '198.51.100.22'])->getStatusCode();
            $statuses[$status] = ($statuses[$status] ?? 0) + 1;
        }

        $this->assertArrayHasKey(429, $statuses, '🛑 a trailing slash skipped the search limiter');
    }

    /**
     * 🛑 Retry-After counts down by the application's clock, and the penalty lapses when it says.
     *
     * With the wall clock in the box, a held clock would still read the
     * first penalty's full length here, and the countdown would be untestable.
     */
    public function test_retry_after_counts_down_and_the_penalty_lapses(): void
    {
        $this->holdTheLimiterStill();
        $source = ['REMOTE_ADDR' => '198.51.100.10'];

        for ($i = 0; $i < PenaltyBox::FREE_PER_MINUTE; $i++) {
            $this->search('q'.$i, server: $source)->assertOk();
        }

        $this->assertSame(
            (string) PenaltyBox::FIRST_PENALTY_SECONDS,
            $this->search('q', server: $source)->assertStatus(429)->headers->get('Retry-After'),
        );

        $this->travel(PenaltyBox::FIRST_PENALTY_SECONDS - 15)->seconds();

        $this->assertSame('15', $this->search('q', server: $source)->assertStatus(429)->headers->get('Retry-After'));

        $this->travel(16)->seconds();

        $this->search('q', server: $source)->assertOk();
    }

    /**
     * 🛑 The limiter reads the **reader's** address, asserted rather than
     * described.
     *
     * {@see TrustEdgeProxies} was registered on the `web` group and the
     * documentation origin has no middleware group, so `$request->ip()` here
     * was once the edge container's address. A per-source
     * penalty box keyed on that puts every reader on the internet into one
     * bucket and closes search for all of them within seconds of ordinary
     * traffic — while looking exactly like a limiter that works.
     *
     * So: exhaust one reader's allowance behind the edge, then ask as a second
     * reader behind the **same** edge. If the middleware order in
     * `routes/docs.php` changes, or {@see TrustEdgeProxies} is dropped from the
     * group, the second reader is refused and this fails.
     */
    public function test_the_limiter_keys_on_the_reader_address_and_not_the_edge(): void
    {
        $this->holdTheLimiterStill();
        config(['docup.edge.trusted_proxies' => '127.0.0.1']);

        $edge = ['REMOTE_ADDR' => '127.0.0.1'];

        for ($i = 0; $i <= PenaltyBox::FREE_PER_MINUTE; $i++) {
            $response = $this->search('q'.$i, server: [
                ...$edge,
                'HTTP_X_FORWARDED_FOR' => '203.0.113.7',
            ]);

            $expected = $i < PenaltyBox::FREE_PER_MINUTE ? 200 : 429;

            $this->assertSame($expected, $response->getStatusCode(), 'request '.$i);
        }

        $second = $this->search('q', server: [
            ...$edge,
            'HTTP_X_FORWARDED_FOR' => '203.0.113.8',
        ]);

        $second->assertOk();
    }

    // ------------------------------------------------------------------- 5

    /**
     * 🛑 "No search-engine token is reachable from a browser."
     *
     * §8.16.6: "Search MUST be proxied server-side; no search-engine token is
     * ever readable by the browser." The admin key is the only key the system
     * holds, so the assertion is that it appears in neither response a browser
     * can make — body or headers — and that neither payload carries a field
     * shaped like a credential for some future runtime to start sending.
     */
    public function test_no_search_engine_credential_is_reachable_from_a_browser(): void
    {
        /*
         * A test value, generated here. §6 forbids a committed secret and the
         * whole point of the assertion is that whatever is configured does not
         * leave the process — so it has to be something this test can
         * recognise on sight.
         */
        $key = 'test-only-meili-key-'.bin2hex(random_bytes(8));
        $url = 'http://meilisearch.invalid:7700';

        /*
         * On the real engine (the Meilisearch CI job runs this test) its own
         * URL and key, so indexing reaches it and the assertions are about
         * the credential the process actually holds. `url` is the key the
         * transport reads: this once set `host`, which nothing reads
         * (RM-146, D1-15), and the test only ever ran on the default
         * driver, which never contacts the engine.
         */
        $configuredKey = config('docup.search.meilisearch.key');
        $configuredUrl = config('docup.search.meilisearch.url');

        if (config('docup.search.driver') === 'meilisearch' && is_string($configuredKey) && is_string($configuredUrl)) {
            [$key, $url] = [$configuredKey, $configuredUrl];
        }

        config([
            'docup.search.meilisearch.key' => $key,
            'docup.search.meilisearch.url' => $url,
        ]);

        $host = (string) parse_url($url, PHP_URL_HOST);
        $this->assertNotSame('', $host);

        $open = $this->fixture->version('v-open');
        $this->fixture->publish($open, $this->page('openword', 'open'));
        $this->fixture->channels(default: $open, stable: $open, latest: $open);

        app(Indexer::class)->indexProject($this->fixture->project);

        foreach ([SearchContract::PATH, AddonsContract::PATH] as $path) {
            $response = $this->read($path);

            $body = (string) $response->getContent();

            $this->assertStringNotContainsString($key, $body, $path.' carries no engine key');
            $this->assertStringNotContainsString(
                $host,
                $body,
                $path.' does not name the engine either — a reachable host is half a credential',
            );

            foreach ($response->headers->all() as $name => $values) {
                foreach ($values as $value) {
                    $this->assertStringNotContainsString($key, (string) $value, (string) $name);
                }
            }

            $decoded = json_decode($body, true);

            $this->assertIsArray($decoded);
            $this->assertSame([], $this->credentialShapedKeysIn($decoded), $path);
        }
    }

    // ------------------------------------------------------------- the flag

    /**
     * 🛑 The addons payload advertises the endpoint, and only once there is
     * something behind it.
     *
     * The flag was once hard-coded `enabled: false`, because no endpoint
     * existed. It is a per-project computation, and the two halves have to be
     * asserted together: a runtime told `enabled: true` with no index renders a
     * search box that always says "no results", and a runtime told
     * `enabled: false` with a working index hides a feature the operator paid
     * to build.
     */
    public function test_the_addons_payload_advertises_the_endpoint_only_once_indexed(): void
    {
        $before = json_decode((string) $this->read(AddonsContract::PATH)->getContent(), true);

        $this->assertIsArray($before);
        $this->assertFalse($before['search']['enabled']);
        $this->assertNull($before['search']['endpoint']);

        $open = $this->fixture->version('v-open');
        $this->fixture->publish($open, $this->page('openword', 'open'));
        $this->fixture->channels(default: $open, stable: $open, latest: $open);

        app(Indexer::class)->indexProject($this->fixture->project);

        $after = json_decode((string) $this->read(AddonsContract::PATH)->getContent(), true);

        $this->assertIsArray($after);
        $this->assertTrue($after['search']['enabled']);
        $this->assertSame(SearchContract::PATH, $after['search']['endpoint']);
    }

    // ------------------------------------------------------- no disclosure

    /**
     * 🛑 An unindexed project answers 200 and an empty list.
     *
     * Not 404, and not the project's §8.12.23 status. §8.16.6's empty set is
     * already the shape that cannot disclose: an anonymous reader on a private
     * project, a gated project, an unindexed project and a filter naming
     * something unreadable must all look the same, or the empty list becomes an
     * oracle for what exists.
     */
    public function test_an_unindexed_project_answers_two_hundred_with_an_empty_list(): void
    {
        $response = $this->search('anything');

        $response->assertOk();
        $this->assertSame([], $this->resultsOf($response));
    }

    /**
     * 🛑 §9.3.2: private content never carries a public cache directive.
     *
     * A search answer is per-reader by construction — the same query returns
     * different sets to different readers, which is criterion 1 — so a shared
     * cache holding one would serve a member's results to an anonymous reader.
     */
    public function test_a_search_answer_is_never_publicly_cacheable(): void
    {
        $control = (string) $this->search('anything')->headers->get('Cache-Control');

        $this->assertStringContainsString('private', $control);
        $this->assertStringNotContainsString('public', $control);
        $this->assertStringContainsString('no-store', $control);
    }

    /**
     * 🛑 The `path` parameter is canonicalised by the controller, because
     * `RejectNonCanonicalPath` ran against `/_/search` and not against a
     * parameter of it. Without this the parameter is a hole beside a locked
     * door: §8.9.6's traversal and double-encoding rules would apply to the
     * endpoint's own path and not to the path it resolves a project from.
     */
    public function test_a_non_canonical_path_parameter_is_refused(): void
    {
        foreach (['/en/latest/../../etc/passwd', '/en//latest/', '/en/%2e%2e/latest/'] as $path) {
            $response = $this->search('anything', extra: [SearchContract::PATH_PARAMETER => $path]);

            $this->assertSame(400, $response->getStatusCode(), $path);
        }
    }

    /**
     * 🛑 RM-413: with every place for a search taken, the reader is told the
     * search is busy, as a 503 with `Retry-After`, and not given an empty list
     * that would say nothing matched. A freed place answers again.
     */
    public function test_a_search_with_every_place_taken_answers_busy(): void
    {
        $open = $this->fixture->version('v-open');
        $this->fixture->publish($open, $this->page('openword', 'open'));
        $this->fixture->channels(default: $open, stable: $open, latest: $open);
        app(Indexer::class)->indexProject($this->fixture->project);

        $places = $this->takeEveryPlace();
        $busy = $this->search('openword');

        $this->assertSame(503, $busy->getStatusCode());
        $this->assertSame((string) SearchPlaces::RETRY_AFTER_SECONDS, $busy->headers->get('Retry-After'));
        $this->assertSame('search.busy', $busy->headers->get(DocumentController::NOTICE_HEADER));
        $this->assertSame('openword', $busy->json('query'), 'echoed, so the runtime knows which query is busy');
        $this->assertSame(SearchContract::VERSION, $busy->json('version'));
        $this->assertSame([], $this->resultsOf($busy));
        $this->assertStringContainsString('no-store', (string) $busy->headers->get('Cache-Control'));
        $this->assertSame('nosniff', $busy->headers->get('X-Content-Type-Options'));

        $places[0]->release();

        $this->assertNotSame([], $this->resultsOf($this->search('openword')->assertOk()), 'a freed place answers again');
    }

    /**
     * 🛑 RM-413, and §8.12.23's reason for the empty list: a reader who may
     * search nothing here gets the same empty 200 however busy the
     * installation is. A 503 for them would say there was something to search.
     */
    public function test_a_reader_who_may_search_nothing_is_never_told_search_is_busy(): void
    {
        $shut = $this->fixture->version('v-shut', visibility: 'members');
        $this->fixture->publish($shut, $this->page('shutword', 'shut'));
        $this->fixture->channels(default: $shut, stable: $shut, latest: $shut);
        app(Indexer::class)->indexProject($this->fixture->project);

        $this->takeEveryPlace();
        $response = $this->search('shutword');

        $response->assertOk();
        $this->assertSame([], $this->resultsOf($response));
        $this->assertNull($response->headers->get('Retry-After'));
    }

    /**
     * RM-413 limits the default engine only: Meilisearch is a service with
     * limits of its own, and its searches do not wait for a place here.
     */
    public function test_the_optional_engine_does_not_wait_for_a_place(): void
    {
        $open = $this->fixture->version('v-open');
        $this->fixture->publish($open, $this->page('openword', 'open'));
        $this->fixture->channels(default: $open, stable: $open, latest: $open);
        app(Indexer::class)->indexProject($this->fixture->project);

        $engine = \Mockery::mock(SearchEngine::class);
        $engine->allows('driver')->andReturn(SearchDriver::Meilisearch);
        $engine->allows('isReachable')->andReturn(true);
        $engine->expects('search')->once()->andReturn([]);
        $this->app->instance(SearchEngine::class, $engine);

        $this->takeEveryPlace();

        $this->search('openword')->assertOk();
    }

    // ----------------------------------------------------------- machinery

    /**
     * Take every place for a search, on a store of this test's own.
     *
     * 🛑 Not on the tests' Valkey, which every test process shares: a place
     * held there would make another process's search busy.
     *
     * @return list<Lock>
     */
    private function takeEveryPlace(): array
    {
        config([
            'cache.default' => 'array',
            'docup.search.concurrency' => 2,
        ]);

        $places = [];

        foreach ([0, 1] as $number) {
            $place = Cache::lock(SearchPlaces::LOCK_PREFIX.$number, SearchPlaces::HOLD_SECONDS);
            $this->assertTrue($place->get());
            $places[] = $place;
        }

        return $places;
    }

    /**
     * 🛑 Run the limiter on a store of this test's own, by a clock that does not move (RM-166).
     *
     * In the container the cache is Valkey (phpunit.xml says why), which
     * every test and every process shares, and the window is sixty seconds
     * of wall time. Five hundred real requests can outlast the window on a
     * slow run, and another process can flush the store part way through.
     * Either answers more than the free allowance, and the exact count fails
     * for a reason that is not the limiter's.
     */
    private function holdTheLimiterStill(): void
    {
        config(['cache.default' => 'array']);
        $this->freezeTime();
    }

    /**
     * One real documentation request to the search endpoint.
     *
     * @param  array<string, string>  $cookies
     * @param  array<string, string>  $server
     * @param  array<string, string>  $extra  query parameters beyond `q` —
     *                                        injected filters live here
     * @return TestResponse<Response>
     */
    private function search(string $query, array $cookies = [], array $server = [], array $extra = []): TestResponse
    {
        return $this->read(SearchContract::PATH, [
            SearchContract::QUERY => $query,
            ...$extra,
        ], $cookies, $server);
    }

    /**
     * One real documentation request.
     *
     * 🛑 With **no tenant context**, which is what makes it a real request
     * rather than a dashboard one wearing a reader's cookie: §8.9.4 resolves
     * the project from the host and the path alone, so the serving path
     * declares no organisation and anything that needed one would fail here as
     * it would in production.
     *
     * @param  array<string, string>  $parameters
     * @param  array<string, string>  $cookies
     * @param  array<string, string>  $server
     * @return TestResponse<Response>
     */
    private function read(string $path, array $parameters = [], array $cookies = [], array $server = []): TestResponse
    {
        $this->context->forget();

        $request = Request::create(
            'https://'.$this->fixture->host.$path,
            'GET',
            $parameters,
            $cookies,
            [],
            ['REMOTE_ADDR' => '127.0.0.1', ...$server],
        );

        return TestResponse::fromBaseResponse($this->app->handle($request));
    }

    /**
     * A reader session on this project and this origin, as §8.12.10's handoff
     * leaves one.
     *
     * 🛑 A **session**, not a {@see ReaderContext} constructed in
     * the test. The session is what supplies §12.3's `members` floor, so
     * asserting through one means the member half of criterion 1 is proved by
     * the same {@see ReaderResolver} ladder a signed-in reader
     * goes through — including the parts of it that can go wrong on an origin
     * with no middleware group.
     */
    private function signIn(): string
    {
        $domainId = (string) DB::table('domains')
            ->where('host', $this->fixture->host)
            ->value('id');

        /*
         * 🛑 Re-read inside the tenant context. The fixture created the project
         * with three columns, so §10.8's epoch columns came from their database
         * defaults and the in-memory model holds `null` where the row holds a
         * number. Nothing resolves a session on an epoch today, but a session
         * established with a fabricated one is a session that stops resolving
         * the moment something does.
         */
        $this->context->for($this->fixture->organisation->id);

        $project = Project::query()->findOrFail($this->fixture->project->id);
        $user = User::factory()->create();

        /*
         * 🛑 The role assignment is not decoration — it is what makes this a
         * member. §12.3 defines the `members` rung as "a reader whose identity
         * maps to a role assignment **or group** on this organisation", and
         * {@see ReaderSessions::contextFor()} implements exactly that: a
         * session whose user holds no role resolves to `authenticated`, one
         * rung below, and a `members` version stays invisible. Without this row
         * the test would establish a perfectly valid session, receive an empty
         * result set, and look for all the world like an authorisation bug in
         * `SearchScopes`.
         */
        DB::table('role_assignments')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => $this->fixture->organisation->id,
            'subject_type' => 'user',
            'subject_id' => $user->id,
            'scope_type' => 'organisation',
            'scope_id' => $this->fixture->organisation->id,
            'role' => Role::OrgMember->value,
            'source' => 'manual',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $established = app(ReaderSessions::class)->establish(
            project: $project,
            domainId: $domainId,
            subject: $user,
            combinedEpoch: Grant::combinedEpoch(
                (int) $project->authz_epoch,
                (int) $project->identity_epoch,
                (int) $project->permission_epoch,
            ),
        );

        return (string) $established['handle'];
    }

    /**
     * The `results` list, decoded.
     *
     * @param  TestResponse<Response>  $response
     * @return list<array<string, mixed>>
     */
    private function resultsOf(TestResponse $response): array
    {
        $payload = json_decode((string) $response->getContent(), true);

        $this->assertIsArray($payload);
        $this->assertArrayHasKey('results', $payload);
        $this->assertIsArray($payload['results']);

        /** @var list<array<string, mixed>> */
        return $payload['results'];
    }

    /**
     * Any key anywhere in a payload whose name says it holds a credential.
     *
     * 🛑 Structural rather than value-matching, and that is the point: the
     * value assertion catches today's configured key, and this catches a future
     * field called `api_key` that a well-meaning change adds so a runtime can
     * talk to Meilisearch directly. §8.16.6's rule is that no such field may
     * exist, not that this one happens to be empty.
     *
     * @param  array<array-key, mixed>  $payload
     * @return list<string>
     */
    private function credentialShapedKeysIn(array $payload, string $prefix = ''): array
    {
        /*
         * 🛑 Named, with the reason, rather than softened out of the pattern.
         * §8.15's chrome payload carries `branding.theme.tokens` — *design*
         * tokens, a palette — and the tempting fix was to stop matching the
         * plural. That would have let a real `api_tokens` field through
         * silently. One named exception is a collision somebody can read; a
         * narrowed regex is a hole nobody can see.
         */
        $found = [];

        foreach ($payload as $key => $value) {
            $name = $prefix === '' ? (string) $key : $prefix.'.'.$key;

            if (
                is_string($key)
                && preg_match('/(^|_)(key|token|secret|password|credential)s?$/i', $key) === 1
                && ! in_array($name, self::NOT_CREDENTIALS, true)
            ) {
                $found[] = $name;
            }

            if (is_array($value)) {
                $found = [...$found, ...$this->credentialShapedKeysIn($value, $name)];
            }
        }

        return $found;
    }

    /**
     * One page carrying one term, under one anchor.
     *
     * @return array<string, string>
     */
    private function page(string $term, string $anchor): array
    {
        return [
            'html/index.html' => '<!DOCTYPE html><html><head><meta charset="utf-8"><title>T</title></head>'
                .'<body><main><h1 id="top">Title</h1>'
                .'<h2 id="'.$anchor.'">Section</h2><p>Body mentioning '.$term.' once.</p>'
                .'</main></body></html>',
        ];
    }
}
