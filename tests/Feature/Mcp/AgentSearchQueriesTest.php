<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Console\Perf\AgentLoad;
use App\Console\Perf\AgentScale;
use App\Models\Project;
use App\Search\Indexer;
use App\Serving\RoutingSnapshotLoader;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\CommitsSearchDocuments;
use Tests\Support\McpReaderTokens;
use Tests\Support\SearchFixture;
use Tests\TestCase;

/**
 * 🛑 §9.2's agent search budget rests on this: a search over many projects
 * makes no more queries than a search over one (RM-365).
 *
 * Loaded a project at a time, 25 projects took 288 queries and most of the
 * budget. The performance job measures the time, at a release. This holds the
 * cause of it on every pull request.
 */
final class AgentSearchQueriesTest extends TestCase
{
    use CommitsSearchDocuments;
    use McpReaderTokens;

    /** @var list<SearchFixture> */
    private array $fixtures = [];

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('artifacts');
        Cache::flush();
        config(['docup.mcp.enabled' => true, 'docup.mcp.anonymous' => true]);

        $first = $this->searchFixture('asqa');
        $this->fixtures = [$first, $first->sibling('asqb'), $first->sibling('asqc'), $first->sibling('asqd')];

        foreach ($this->fixtures as $fixture) {
            $version = $fixture->version('v1');
            $fixture->publish($version, ['html/index.html' => '<html><body><main><h1 id="home">Home</h1><p>Quillword welcome.</p></main></body></html>']);
            $fixture->channels(default: $version, stable: $version, latest: $version);
            app(Indexer::class)->indexProject(Project::withoutGlobalScopes()->findOrFail($fixture->project->id));
        }

        DB::table('organisations')->where('id', $first->organisation->id)->update(['agent_access' => 'opt_in', 'agent_client_policy' => 'any']);
    }

    protected function tearDown(): void
    {
        // Committed, so removed by hand: other suites count every connection there is.
        DB::table('oauth_tokens')->whereIn('grant_id', DB::table('oauth_grants')->where('client', AgentScale::CLIENT)->pluck('id'))->delete();
        DB::table('oauth_grants')->where('client', AgentScale::CLIENT)->delete();
        DB::table('users')->where('email', 'like', 'perfagent-%@example.invalid')->delete();
        $this->cleanUpCommittedSearchData();

        parent::tearDown();
    }

    public function test_an_anonymous_search_makes_as_many_queries_for_four_projects_as_for_one(): void
    {
        $this->assertSame($this->queries(null, 1), $this->queries(null, 4));
    }

    public function test_a_connected_agents_search_makes_as_many_queries_for_four_projects_as_for_one(): void
    {
        $organisation = $this->fixtures[0]->organisation->refresh();
        $token = app(AgentLoad::class)->open($organisation, 1)[0];

        $this->assertSame($this->queries($token, 1), $this->queries($token, 4));
    }

    /** Hosts loaded together are each decided as they are alone, the refused ones included. */
    public function test_snapshots_loaded_together_equal_those_loaded_alone(): void
    {
        // Each on its own host, unlike this class's siblings, which share one.
        $alone = array_map(fn (string $label): SearchFixture => $this->searchFixture($label), ['asqe', 'asqf', 'asqg', 'asqh']);
        [$served, $suspended, $unverified, $other] = array_column($alone, 'host');
        DB::table('domains')->where('host', $suspended)->update(['state' => 'suspended']);
        DB::table('domains')->where('host', $unverified)->update(['kind' => 'custom', 'verified_at' => null]);

        $hosts = [$served, strtoupper($other), $suspended, $unverified, 'nobody.example.test', 'not a host'];
        $loader = app(RoutingSnapshotLoader::class);
        $together = $loader->loadAll($hosts);

        $this->assertSame($hosts, array_keys($together));
        $this->assertSame([true, true, false, false, false, false], array_column($together, 'servable'));

        foreach ($hosts as $host) {
            $this->assertEquals($loader->load($host), $together[$host], $host);
        }

        $this->assertSame($alone[0]->project->id, $together[$served]->mounts[0]->project->id);
        $this->assertSame($alone[3]->project->id, $together[strtoupper($other)]->mounts[0]->project->id);
        $this->assertSame([], $loader->loadAll([]));
    }

    /** How many queries one search makes with this many projects exposed, having found every one. */
    private function queries(?string $token, int $projects): int
    {
        foreach ($this->fixtures as $i => $fixture) {
            DB::table('projects')->where('id', $fixture->project->id)->update(['agent_exposure' => $i < $projects ? 'exposed' : 'hidden']);
        }

        // A first call fills what is cached between requests, as on a running installation.
        $this->mcpTool($this->fixtures[0], $token, 'search', ['query' => 'quillword'])->assertOk();

        DB::enableQueryLog();
        DB::flushQueryLog();
        $answer = $this->mcpTool($this->fixtures[0], $token, 'search', ['query' => 'quillword'])->assertOk();
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertCount($projects, array_unique(array_column((array) $answer->json('result.structuredContent.results'), 'project')));

        return $queries;
    }
}
