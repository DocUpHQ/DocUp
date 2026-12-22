<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Search;

use App\Auth\ApiTokens;
use App\Auth\Capability;
use App\Auth\OrganisationContext;
use App\Auth\Role;
use App\Http\Controllers\Api\ProjectSearchController;
use App\Http\Middleware\RequireTokenCapability;
use App\Models\Organisation;
use App\Models\User;
use App\Search\Indexer;
use App\Search\SearchContract;
use App\Search\SearchPlaces;
use App\Search\SearchRejection;
use App\Support\Uuid;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\CommitsSearchDocuments;
use Tests\Support\SearchFixture;
use Tests\TestCase;

/**
 * 🛑 §8.16.10's "public search API", and the four ways it can be asked by
 * somebody who should not get an answer.
 *
 * > §8.16.10: "Search MUST support project, collection and version filters,
 * > cross-project search within a collection, **a public search API**, and
 * > search analytics."
 *
 * The interesting assertions here are all about the rung an API token stands
 * on. {@see ProjectSearchController} maps a token to
 * §12.3's `members` and no higher, and the two halves of that are asserted
 * separately: a `members` version **is** readable (otherwise the mapping is
 * useless) and a `restricted` one is **not** (otherwise it is a privilege
 * escalation with a bearer token in front of it).
 */
final class SearchApiTest extends TestCase
{
    /** InnoDB FULLTEXT indexes are written at commit; the trait says why. */
    use CommitsSearchDocuments;

    private OrganisationContext $context;

    private SearchFixture $fixture;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('artifacts');
        Cache::flush();

        $this->context = app(OrganisationContext::class);
        $this->fixture = $this->searchFixture('api');
        $this->token = $this->mint([Capability::ProjectView]);
    }

    protected function tearDown(): void
    {
        $this->cleanUpCommittedSearchData();

        parent::tearDown();
    }

    /**
     * 🛑 A token carrying `project.view` searches the project, and the results
     * carry URLs on the project's own documentation host.
     *
     * The URL is the assertion that the API went through the real routing
     * snapshot rather than inventing a mount: a fabricated mount would produce
     * a plausible path with no host behind it.
     */
    public function test_a_token_bearing_project_view_searches_the_project(): void
    {
        $this->publish('v1', 'openword');

        $response = $this->searchAs($this->token);

        $response->assertOk();
        $this->assertSame($this->fixture->project->slug, $response->json('project'));
        $this->assertSame(SearchContract::VERSION, $response->json('version'));

        $results = $response->json('results');

        $this->assertIsArray($results);
        $this->assertNotSame([], $results);
        /*
         * §7.3's grammar with §8.16.5's section anchor: the project is mounted
         * at the root of its own host, so the prefix is empty, and the result
         * points at the heading the match was found under rather than at the
         * top of the page.
         */
        $this->assertSame('/en/v1/#s', $results[0]['href']);
    }

    /**
     * 🛑 No credential is 401, not an empty result set.
     *
     * This endpoint differs from the reader's deliberately. There, an empty 200
     * is the answer because §8.12.23 requires the denying case to look like the
     * ordinary one — a reader must not learn from a search whether a project
     * exists. Here the caller has already named a project by slug inside a
     * tenant, and a tenant cannot be named at all without a token: there is
     * nothing to conceal from somebody who has not yet identified themselves,
     * and 401 with `WWW-Authenticate` is what tells a client library to go and
     * get a credential.
     */
    public function test_no_token_is_unauthorised(): void
    {
        $this->publish('v1', 'openword');

        $response = $this->getJson($this->url());

        $response->assertStatus(401);
        $this->assertNotNull($response->headers->get('WWW-Authenticate'));
    }

    /**
     * 🛑 A token that cannot view the project cannot search it.
     *
     * `project.version.publish` is a *write* capability and a publishing token
     * is the one most likely to be sitting in a CI secret store. If search
     * accepted any valid token, a leaked deploy key would become a read-anything
     * credential for the whole organisation's private documentation.
     */
    public function test_a_token_without_project_view_is_refused(): void
    {
        $this->publish('v1', 'openword');

        $this->searchAs($this->mint([Capability::ProjectVersionPublish]))->assertStatus(403);
    }

    /**
     * 🛑 A token from another organisation cannot see the project at all.
     *
     * §8.2.2's tenant rule: "404, never 403" — whether another organisation's
     * project exists must not be discoverable. So this is the same 404 a
     * nonexistent slug produces, and the two are asserted together because a
     * distinguishable one is the same leak wearing a different status code.
     */
    public function test_a_token_from_another_organisation_gets_the_same_404_as_a_missing_project(): void
    {
        $this->publish('v1', 'openword');

        $stranger = $this->searchAs($this->mintInAnotherOrganisation());
        $missing = $this->getJson(
            '/api/v3/projects/no-such-project-'.bin2hex(random_bytes(3)).'/search?q=openword',
            ['Authorization' => 'Bearer '.$this->token],
        );

        $stranger->assertStatus(404);
        $missing->assertStatus(404);
        $this->assertSame($missing->json(), $stranger->json(), 'the two answers are indistinguishable');
    }

    /**
     * 🛑 The rung, both halves.
     *
     * A `members` version is readable through the API — that is what makes the
     * mapping from a role-bearing token to §12.3's `members` worth having. A
     * `restricted` version is not, because `restricted` is a rung **above**
     * `members` in §12.3's lattice and nothing about holding `project.view`
     * reaches it.
     *
     * Asserted in one test on purpose: either assertion alone passes for a
     * trivial implementation. "Members readable" alone passes for a controller
     * that authorises everything; "restricted refused" alone passes for one
     * that authorises nothing.
     */
    public function test_the_api_reads_members_but_not_restricted(): void
    {
        $open = $this->fixture->version('v1');
        $members = $this->fixture->version('v-members', visibility: 'members');
        $restricted = $this->fixture->version('v-restricted', visibility: 'restricted');

        $this->fixture->publish($open, $this->page('openword'));
        $this->fixture->publish($members, $this->page('membersword'));
        $this->fixture->publish($restricted, $this->page('restrictedword'));
        $this->fixture->channels(default: $open, stable: $members, latest: $restricted);

        app(Indexer::class)->indexProject($this->fixture->project);

        $this->assertNotSame(
            [],
            $this->searchAs($this->token, 'membersword')->json('results'),
            'a members version is readable by a token whose holder holds a role',
        );

        $this->assertSame(
            [],
            $this->searchAs($this->token, 'restrictedword')->json('results'),
            'a restricted version is a rung above members and the token does not reach it',
        );

        /*
         * 🛑 And the restricted document really is in the index — otherwise the
         * refusal above would be a missing row rather than a decision. Nothing
         * in the product can read it as this reader, so the assertion is made
         * against the index itself.
         */
        $this->context->spanAllOrganisations();

        $this->assertSame(
            1,
            DB::table('search_documents')->where('content', 'like', '%restrictedword%')->count(),
            'the restricted document was indexed; the empty result was authorisation',
        );

        $this->context->forget();
    }

    /**
     * 🛑 The API escapes its answer the same way the reader's endpoint does.
     *
     * §17 names the round-trip for the reader's endpoint, and an API consumer
     * that renders a result in a web page is exactly the consumer who would
     * otherwise be handed the escaping obligation. One encoder, both surfaces.
     */
    public function test_a_script_query_round_trips_escaped(): void
    {
        $hostile = '<script>alert("1")</script>';

        $response = $this->searchAs($this->token, $hostile);

        $response->assertOk();

        $body = (string) $response->getContent();

        $this->assertStringNotContainsString('<script', $body);
        $this->assertStringNotContainsString('<', $body);
        $this->assertSame($hostile, $response->json('query'));
    }

    /** 🛑 §9.3.2: the answer depends on the token, so no shared cache may hold it. */
    public function test_the_answer_is_never_publicly_cacheable(): void
    {
        $control = (string) $this->searchAs($this->token)->headers->get('Cache-Control');

        $this->assertStringContainsString('private', $control);
        $this->assertStringNotContainsString('public', $control);
        $this->assertStringContainsString('no-store', $control);
    }

    // ----------------------------------------------------------- machinery

    /** @return TestResponse<Response> */
    /**
     * 🛑 RM-413: with every place for a search taken, the API answers 503
     * `search.busy` with `Retry-After`, never an empty list that says nothing
     * matched. On a store of this test's own, because the tests' Valkey is
     * shared by every test process.
     */
    public function test_a_search_with_every_place_taken_answers_503(): void
    {
        $this->publish('v1', 'openword');

        config([
            'cache.default' => 'array',
            'docup.search.concurrency' => ['places' => 1, 'wait_ms' => 0],
        ]);
        $place = Cache::lock(SearchPlaces::LOCK_PREFIX.'0', SearchPlaces::HOLD_SECONDS);
        $this->assertTrue($place->get());

        $busy = $this->searchAs($this->token);

        $busy->assertStatus(503);
        $this->assertSame('search.busy', $busy->json('error'));
        $this->assertSame(SearchRejection::Busy->reason(), $busy->json('message'));
        $this->assertSame((string) SearchPlaces::RETRY_AFTER_SECONDS, $busy->headers->get('Retry-After'));
        $this->assertStringContainsString('no-store', (string) $busy->headers->get('Cache-Control'));

        $place->release();

        $this->assertNotSame([], $this->searchAs($this->token)->assertOk()->json('results'), 'a freed place answers again');
    }

    /** @return TestResponse<Response> */
    private function searchAs(string $token, string $query = 'openword'): TestResponse
    {
        $this->context->forget();

        return $this->getJson($this->url($query), ['Authorization' => 'Bearer '.$token]);
    }

    private function url(string $query = 'openword'): string
    {
        return '/api/v3/projects/'.$this->fixture->project->slug.'/search?'
            .http_build_query([SearchContract::QUERY => $query]);
    }

    /** One published, indexed version carrying one distinctive term. */
    private function publish(string $slug, string $term): void
    {
        $version = $this->fixture->version($slug);

        $this->fixture->publish($version, $this->page($term));
        $this->fixture->channels(default: $version, stable: $version, latest: $version);

        app(Indexer::class)->indexProject($this->fixture->project);
    }

    /**
     * A token in the fixture's organisation, held by somebody with a role.
     *
     * 🛑 The role assignment matters as much as the capability.
     * {@see RequireTokenCapability} checks the token's
     * grant *and* `RoleResolver::capabilitiesFor()` on the holder, so a token
     * minted for a user with no role is refused — which is the property that
     * makes revoking somebody's role close their tokens too.
     *
     * @param  list<Capability>  $capabilities
     */
    private function mint(array $capabilities): string
    {
        $this->context->for($this->fixture->organisation->id);

        $user = User::factory()->create();

        DB::table('role_assignments')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => $this->fixture->organisation->id,
            'subject_type' => 'user',
            'subject_id' => $user->id,
            'role' => Role::OrgAdmin->value,
            'scope_type' => 'organisation',
            'scope_id' => $this->fixture->organisation->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        [, $plaintext] = app(ApiTokens::class)->mint(
            $user,
            $this->fixture->organisation,
            'search '.bin2hex(random_bytes(3)),
            $capabilities,
        );

        return (string) $plaintext;
    }

    /** A perfectly valid token belonging to somebody else entirely. */
    private function mintInAnotherOrganisation(): string
    {
        $this->context->spanAllOrganisations();

        $other = Organisation::query()->create([
            'name' => 'Someone Else',
            'slug' => 'stranger-'.bin2hex(random_bytes(4)),
        ]);

        /*
         * 🛑 Tracked, because this class commits. An untracked organisation
         * here survives the run and the next test to assert over a whole table
         * fails in a file that has nothing to do with search — which is how
         * six of these were found. The trait's property says what it cost.
         */
        $this->trackSearchOrganisation((string) $other->id);

        $this->context->for($other->id);

        $user = User::factory()->create();

        DB::table('role_assignments')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => $other->id,
            'subject_type' => 'user',
            'subject_id' => $user->id,
            'role' => Role::OrgAdmin->value,
            'scope_type' => 'organisation',
            'scope_id' => $other->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        [, $plaintext] = app(ApiTokens::class)->mint(
            $user,
            $other,
            'stranger',
            [Capability::ProjectView],
        );

        $this->context->forget();

        return (string) $plaintext;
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
