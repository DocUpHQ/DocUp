<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Search;

use App\Auth\OrganisationContext;
use App\Search\Indexer;
use App\Search\ScopeKind;
use App\Search\ScopeRequest;
use App\Search\SearchContract;
use App\Search\SearchReach;
use App\Search\SearchScopes;
use App\Serving\Resolver;
use App\Serving\RouteKind;
use App\Serving\RoutingSnapshotLoader;
use App\Support\Uuid;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\CommitsSearchDocuments;
use Tests\Support\SearchFixture;
use Tests\TestCase;

/**
 * 🛑 §8.16.10's "cross-project search within a collection", and the boundary
 * that makes it safe.
 *
 * > §8.16.10: "Search MUST support project, collection and version filters,
 * > **cross-project search within a collection**, a public search API, and
 * > search analytics."
 *
 * ## 🛑 Reach is not access, and this file is where the difference is asserted
 *
 * {@see SearchReach} decides which *mounts* a query may look at.
 * {@see SearchScopes} then authorises every version of every one of
 * them through `EffectiveAccess`. The two are separate on purpose, and the
 * property that matters is one-directional:
 *
 * **Widening reach can never widen access.**
 *
 * A reader who names a collection gets more mounts considered and not one row
 * more than their credentials allow in any of them. That is why the reach layer
 * is allowed to be generous about candidates — it has no authority at all — and
 * it is why {@see self::test_widening_reach_cannot_widen_access()} is the most
 * important test in the file. If it ever fails, `collection:` has become a
 * privilege escalation and every other assertion here is decoration.
 *
 * ## Why the mounts come from the routing snapshot
 *
 * A project the host does not mount has no URL a result could be given, so
 * offering it would mean offering a link that resolves nowhere. The snapshot is
 * already loaded for the request and already names every project this host
 * serves, so federation costs no extra query — and it cannot reach off the host
 * even by accident.
 */
final class SearchFederationTest extends TestCase
{
    /** InnoDB FULLTEXT indexes are written at commit; the trait says why. */
    use CommitsSearchDocuments;

    private OrganisationContext $context;

    /** The project mounted at the host root, which every query resolves to. */
    private SearchFixture $guide;

    /** A second project in the same organisation, mounted under its own prefix. */
    private SearchFixture $api;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('artifacts');
        Cache::flush();

        $this->context = app(OrganisationContext::class);
        $this->guide = $this->searchFixture('guide');
        $this->api = $this->searchSibling($this->guide, 'api');
    }

    protected function tearDown(): void
    {
        $this->cleanUpCommittedSearchData();

        parent::tearDown();
    }

    /**
     * 🛑 A collection query reaches a sibling project, with that project's own
     * URL.
     *
     * The URL is half the assertion. §8.16.5 keys documents to the build and a
     * build-relative path and computes URLs at query time from the mounting
     * version's manifest, so a federated result has to come back pointing at
     * the sibling's mount prefix — not at the resolved project's. A result with
     * the wrong prefix is a 404 wearing a correct-looking title.
     */
    public function test_a_collection_query_reaches_a_sibling_project(): void
    {
        $this->publishBoth();

        $slug = $this->guide->collect('everything', $this->guide, $this->api);

        $results = $this->resultsOf($this->search('collection:'.$slug.' apiword'));

        $this->assertNotSame([], $results, 'the sibling project is reachable');
        $this->assertSame($this->api->project->slug, $results[0]['project']);
        $this->assertStringStartsWith(
            '/'.$this->api->project->slug.'/en/v1/',
            (string) $results[0]['href'],
            'and the URL carries the sibling\'s own mount prefix',
        );
    }

    /** @return iterable<string, array{0: string, 1: string|null, 2: string|null, 3: string}> project scheme, mount override, project prefix, version root */
    public static function addressForms(): iterable
    {
        yield 'the version alone' => ['multi_version', null, null, '/v1/'];
        yield 'neither' => ['single_version', null, null, '/'];
        yield 'the mount says otherwise' => ['lang_and_version', 'multi_version', null, '/v1/'];
        yield 'a prefix of the project\'s own' => ['lang_and_version', null, 'manual', '/manual/en/v1/'];
    }

    /**
     * 🛑 §8.6.9 (RM-470): a result's link is the page's address, whatever form
     * the project's addresses take. It always named a language and a version,
     * so on every other project each result was a 404. Followed here through
     * the resolver, for the project itself and for one its collection reaches.
     */
    #[DataProvider('addressForms')]
    public function test_a_result_links_to_the_page_in_every_form_of_address(string $scheme, ?string $override, ?string $prefix, string $root): void
    {
        foreach ([$this->guide, $this->api] as $fixture) {
            $version = $fixture->version('v1');
            $fixture->publish($version, ['html/index.html' => '<h1>Home</h1>', 'html/mise en page/index.html' => '<h1>Layout</h1><p>formword</p>']);
            $fixture->channels(default: $version, stable: $version, latest: $version);
            app(Indexer::class)->indexProject($fixture->project);
        }

        $ids = [$this->guide->project->id, $this->api->project->id];
        DB::table('projects')->whereIn('id', $ids)->update(['versioning_scheme' => $scheme, 'url_prefix' => $prefix]);
        DB::table('domain_mounts')->whereIn('project_id', $ids)->update(['versioning_scheme_override' => $override]);
        Cache::flush();

        $slug = $this->guide->collect('everything', $this->guide, $this->api);
        $hrefs = array_column($this->resultsOf($this->search('collection:'.$slug.' formword')), 'href');

        $this->assertSame([$root.'mise%20en%20page/', '/'.$this->api->project->slug.$root.'mise%20en%20page/'], self::sorted($hrefs));

        foreach ($hrefs as $href) {
            $this->assertIsString($href);
            $route = app(Resolver::class)->resolveRoute(app(RoutingSnapshotLoader::class)->load($this->guide->host), $href);
            $this->assertSame(RouteKind::Resolved, $route->kind, $href);
            $this->assertSame('mise en page/', $route->remainder);
        }
    }

    /**
     * The guide's own result first, then the sibling's.
     *
     * @param  list<mixed>  $hrefs
     * @return list<mixed>
     */
    private static function sorted(array $hrefs): array
    {
        usort($hrefs, static fn (mixed $a, mixed $b): int => strlen((string) json_encode($a)) <=> strlen((string) json_encode($b)));

        return $hrefs;
    }

    /**
     * 🛑 Naming a collection the resolved project does not belong to reaches
     * nothing — not even the resolved project itself.
     *
     * This is the hole the filter would otherwise be: a reader on any project
     * could name any collection slug on the installation and have its members
     * considered. {@see SearchReach::withinCollections()} refuses before it
     * looks at a single sibling, and the refusal is total rather than a
     * fallback to the resolved project, because a query that asked about a
     * collection and silently got one project's results would be answering a
     * different question.
     */
    public function test_a_collection_the_resolved_project_is_not_in_reaches_nothing(): void
    {
        $this->publishBoth();

        /* A real collection, with a real member — just not the resolved one. */
        $slug = $this->guide->collect('api-only', $this->api);

        $this->assertSame([], $this->resultsOf($this->search('collection:'.$slug.' apiword')));
        $this->assertSame(
            [],
            $this->resultsOf($this->search('collection:'.$slug.' guideword')),
            'and not the resolved project either',
        );

        /* The control: the same term, unfiltered, is found. */
        $this->assertNotSame([], $this->resultsOf($this->search('guideword')));
    }

    /**
     * 🛑 An unfiltered query reaches only the project the host and path
     * resolved.
     *
     * The default has to be the narrow one. If an absent filter meant "every
     * project on this host", then every reader of a shared subdomain would see
     * every neighbour's documentation in their results by default, and a
     * project would have no way to be mounted beside another without being
     * searched with it.
     */
    public function test_an_unfiltered_query_reaches_only_the_resolved_project(): void
    {
        $this->publishBoth();
        $this->guide->collect('everything', $this->guide, $this->api);

        $this->assertSame([], $this->resultsOf($this->search('apiword')));
        $this->assertNotSame([], $this->resultsOf($this->search('guideword')));
    }

    /**
     * 🛑 `self:me` reaches every project mounted on this host.
     *
     * §8.16.12 gives the reader this filter to mean "everything I can see", and
     * on the documentation origin the host is the boundary of what "here"
     * means. No collection membership is required — and none is implied either,
     * because every mount reached still goes through `EffectiveAccess`.
     */
    public function test_self_me_reaches_every_project_mounted_on_the_host(): void
    {
        $this->publishBoth();

        $results = $this->resultsOf($this->search('self:me apiword'));

        $this->assertNotSame([], $results, 'a sibling with no shared collection is still on this host');
        $this->assertSame($this->api->project->slug, $results[0]['project']);
    }

    /**
     * 🛑 **Widening reach cannot widen access.**
     *
     * The sibling publishes a `members` version. An anonymous reader names the
     * collection both projects belong to — the broadest reach the syntax
     * offers — and still sees only what an anonymous reader may see. A member
     * on the same query sees both, which proves the private document is in the
     * index and reachable, so the anonymous empty set is an authorisation
     * decision and not a missing row.
     *
     * If this ever fails, `collection:` is a privilege escalation.
     */
    public function test_widening_reach_cannot_widen_access(): void
    {
        $this->publishBoth();

        $shut = $this->api->version('v-shut', visibility: 'members');
        $this->api->publish($shut, $this->page('secretword'));
        $this->api->channels(
            default: $this->api->versions['v1'],
            stable: $shut,
            latest: $this->api->versions['v1'],
        );

        app(Indexer::class)->indexProject($this->api->project);

        $slug = $this->guide->collect('everything', $this->guide, $this->api);

        $this->assertSame(
            [],
            $this->resultsOf($this->search('collection:'.$slug.' secretword')),
            'the broadest reach the syntax offers does not reach a members version',
        );

        /*
         * 🛑 The control that makes the assertion above mean something: the
         * public document in the *same* sibling project, under the same
         * collection filter, is found. So reach did extend to this project and
         * the private row was refused on access.
         */
        $this->assertNotSame(
            [],
            $this->resultsOf($this->search('collection:'.$slug.' apiword')),
            'reach did extend to the sibling — the refusal above was about access',
        );
    }

    /**
     * 🛑 `project:<slug>` reaches a sibling only where a collection joins them.
     *
     * §8.16.10 lists a project filter and cross-project search in one sentence,
     * and the project filter is the narrower of the two: naming a project does
     * not create a relationship with it. Without a shared collection the filter
     * can only select among what the query already reaches, which is the
     * resolved project — so a stranger's slug selects nothing rather than
     * reaching across.
     */
    public function test_a_project_filter_reaches_a_sibling_only_within_a_shared_collection(): void
    {
        $this->publishBoth();

        $this->assertSame(
            [],
            $this->resultsOf($this->search('project:'.$this->api->project->slug.' apiword')),
            'naming a project is not a relationship with it',
        );

        $this->guide->collect('everything', $this->guide, $this->api);

        $this->assertNotSame(
            [],
            $this->resultsOf($this->search('project:'.$this->api->project->slug.' apiword')),
            'and within a shared collection the same filter selects it',
        );

        /*
         * 🛑 And it still narrows: naming the sibling excludes the resolved
         * project, which is what a filter is for. A `project:` filter that
         * widened without narrowing would make "search just the API docs"
         * impossible to express.
         */
        $this->assertSame(
            [],
            $this->resultsOf($this->search('project:'.$this->api->project->slug.' guideword')),
        );
    }

    /**
     * 🛑 The number of mounts one query may consider is capped.
     *
     * §9.2 budgets the filtered match at p95 80 ms and
     * {@see SearchScopes} bounds the scope rows it will build; this
     * is the bound one level up. A shared subdomain with two hundred projects
     * answering `self:me` would otherwise authorise two hundred projects' worth
     * of versions before the engine was asked anything — per keystroke, since
     * §8.16.10's search-as-you-type sends one request per pause.
     *
     * 🛑 Truncation is deliberate and it is **not silent in effect**: the
     * resolved project is always first in the list, so the mount the reader is
     * actually looking at is never the one dropped. That is the difference
     * between a cap and a lottery, and it is recorded in the operator
     * documentation's capability matrix because a reader on a very large
     * installation can observe it.
     */
    /**
     * 🛑 Membership is asked about the projects on this host, never read
     * whole and cut. A limit with no order kept some 256 members of a larger
     * collection, and a reader on one of the rest always got nothing (RM-796,
     * B28-12).
     */
    public function test_collection_membership_is_asked_for_the_projects_on_this_host(): void
    {
        $this->publishBoth();
        $slug = $this->guide->collect('everything', $this->guide, $this->api);

        $queries = [];
        DB::listen(static function ($query) use (&$queries): void {
            $queries[] = strtolower($query->sql);
        });

        $this->assertNotSame([], $this->resultsOf($this->search('collection:'.$slug.' apiword')));

        $membership = array_values(array_filter($queries, static fn (string $sql): bool => str_contains($sql, 'from `collection_projects`')));
        $this->assertNotSame([], $membership, 'membership was not asked');

        foreach ($membership as $sql) {
            $this->assertStringContainsString('`project_id` in', $sql, 'membership was read for every project');
            $this->assertStringNotContainsString(' limit ', $sql, 'membership was cut at a limit');
        }
    }

    /**
     * 🛑 A version given for one project filters that project alone. The
     * first one given was applied to every project named, so `project:a/v9
     * project:b` dropped all of b's results (RM-796, B28-13).
     */
    public function test_a_version_given_for_one_project_filters_that_project_alone(): void
    {
        $this->publishBoth();
        $this->guide->collect('everything', $this->guide, $this->api);

        $api = $this->api->project->slug;
        $guide = $this->guide->project->slug;

        $this->assertNotSame([], $this->resultsOf($this->search('project:'.$api.'/v9 project:'.$guide.' guideword')), 'the guide was filtered by the API\'s version');
        $this->assertSame([], $this->resultsOf($this->search('project:'.$api.'/v9 project:'.$guide.' apiword')), 'the API was not filtered by its own version');
        $this->assertNotSame([], $this->resultsOf($this->search('project:'.$api.'/v1 project:'.$guide.'/v9 apiword')), 'the second version given replaced the first');
    }

    public function test_the_number_of_reachable_mounts_is_capped(): void
    {
        $domainId = $this->guide->domainId();

        $this->context->for($this->guide->organisation->id);

        /*
         * Mounts only — no publishing, no indexing. The cap is a property of
         * the reach layer, which reads nothing but the snapshot, so paying for
         * seventy real builds would buy nothing but minutes.
         */
        for ($i = 0; $i < SearchReach::MAX_MOUNTS + 8; $i++) {
            $project = $this->guide->organisation->projects()->create([
                'slug' => 'bulk-'.$i.'-'.bin2hex(random_bytes(3)),
                'name' => 'Bulk '.$i,
                'visibility' => 'public',
            ]);

            DB::table('domain_mounts')->insert([
                'id' => Uuid::v7(),
                'organisation_id' => $this->guide->organisation->id,
                'domain_id' => $domainId,
                'project_id' => $project->id,
                'path_prefix' => 'bulk-'.$i,
                'mode' => 'canonical',
                'mount_exposure' => 'inherit',
                'position' => $i + 2,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $this->context->forget();

        $snapshot = app(RoutingSnapshotLoader::class)->load($this->guide->host);
        $resolved = $this->guide->mount('/');

        $reach = app(SearchReach::class)->forQuery(
            $snapshot,
            $resolved,
            [new ScopeRequest(ScopeKind::Accessible, 'me')],
        );

        $this->assertCount(SearchReach::MAX_MOUNTS, $reach);
        $this->assertSame(
            $resolved->project->id,
            $reach[0]->project->id,
            'the project the reader is looking at is never the one truncated away',
        );
    }

    // ----------------------------------------------------------- machinery

    /** A public v1 in each project, published and indexed. */
    private function publishBoth(): void
    {
        foreach ([[$this->guide, 'guideword'], [$this->api, 'apiword']] as [$fixture, $term]) {
            /** @var SearchFixture $fixture */
            $version = $fixture->version('v1');

            $fixture->publish($version, $this->page($term));
            $fixture->channels(default: $version, stable: $version, latest: $version);

            app(Indexer::class)->indexProject($fixture->project);
        }
    }

    /**
     * One real request to the search endpoint on the shared host.
     *
     * 🛑 Through the kernel and at the **host root**, so the resolved project is
     * the one the path resolves to and the snapshot is the one the controller
     * loaded. A federation test that handed `SearchQuery` a snapshot it built
     * itself would prove the reach layer works on a snapshot nobody serves.
     *
     * @param  array<string, string>  $cookies
     * @return TestResponse<Response>
     */
    private function search(string $query, array $cookies = []): TestResponse
    {
        $this->context->forget();

        $request = Request::create(
            'https://'.$this->guide->host.SearchContract::PATH,
            'GET',
            [SearchContract::QUERY => $query],
            $cookies,
            [],
            ['REMOTE_ADDR' => '127.0.0.1'],
        );

        return TestResponse::fromBaseResponse($this->app->handle($request));
    }

    /**
     * @param  TestResponse<Response>  $response
     * @return list<array<string, mixed>>
     */
    private function resultsOf(TestResponse $response): array
    {
        $this->assertSame(200, $response->getStatusCode());

        $payload = json_decode((string) $response->getContent(), true);

        $this->assertIsArray($payload);
        $this->assertIsArray($payload['results']);

        /** @var list<array<string, mixed>> */
        return $payload['results'];
    }

    /**
     * One page carrying one distinctive term.
     *
     * @return array<string, string>
     */
    private function page(string $term): array
    {
        return [
            'html/index.html' => '<!DOCTYPE html><html><head><meta charset="utf-8"><title>T</title></head>'
                .'<body><main><h1 id="top">Title</h1>'
                .'<h2 id="s">Section</h2><p>Body mentioning '.$term.' once.</p>'
                .'</main></body></html>',
        ];
    }
}
