<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Models\Project;
use App\OAuth\OAuthLimits;
use App\Search\Indexer;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\CommitsSearchDocuments;
use Tests\Support\McpReaderTokens;
use Tests\Support\SearchFixture;
use Tests\TestCase;

/**
 * 🛑 §8.24.8's third principal: anonymous, only where an operator turned it
 * on, reaching only public content of exposed projects, and limited per
 * client address by `mcp_anonymous` (§8.24.15).
 */
final class AnonymousMcpTest extends TestCase
{
    use CommitsSearchDocuments;
    use McpReaderTokens;

    private SearchFixture $public;

    private SearchFixture $members;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('artifacts');
        Cache::flush();
        config(['docup.mcp.enabled' => true, 'docup.mcp.anonymous' => false]);

        $this->public = $this->searchFixture('mcpanon');
        $this->members = $this->public->sibling('mcpanm');

        foreach ([[$this->public, 'public'], [$this->members, 'members']] as [$fixture, $visibility]) {
            $version = $fixture->version('v1', $visibility);
            $fixture->publish($version, ['html/index.html' => '<html><body><main><h1>Home</h1><p>Plainword.</p></main></body></html>']);
            $fixture->channels(default: $version, stable: $version, latest: $version);
        }

        DB::table('organisations')->where('id', $this->public->organisation->id)->update(['agent_access' => 'opt_out']);

        foreach ([$this->public, $this->members] as $fixture) {
            app(Indexer::class)->indexProject(Project::withoutGlobalScopes()->findOrFail($fixture->project->id));
        }

        Cache::flush();
    }

    protected function tearDown(): void
    {
        $this->cleanUpCommittedSearchData();

        parent::tearDown();
    }

    public function test_with_anonymous_access_off_a_request_without_a_token_is_pointed_at_the_metadata(): void
    {
        $refused = $this->mcpTool($this->public, null, 'list_projects', [])->assertStatus(401);

        $challenge = (string) $refused->headers->get('WWW-Authenticate');
        $this->assertStringContainsString('resource_metadata="', $challenge);
        $this->assertStringContainsString('/.well-known/oauth-protected-resource/mcp/'.$this->public->organisation->slug.'"', $challenge);
        $this->assertStringNotContainsString('error=', $challenge, 'RFC 6750 §3.1: no error when nothing was presented');
    }

    public function test_with_it_on_only_public_content_comes_back(): void
    {
        config(['docup.mcp.anonymous' => true]);

        $projects = $this->mcpTool($this->public, null, 'list_projects', [])->assertOk()->json('result.structuredContent.projects');
        $this->assertSame([$this->public->project->slug], array_column($projects, 'slug'));

        $members = $this->mcpTool($this->public, null, 'fetch', ['id' => 'docup://'.$this->public->organisation->slug.'/'.$this->members->project->slug.'/en/v1/index.html']);
        $this->assertSame(-32602, $members->json('error.code'));

        $hits = $this->mcpTool($this->public, null, 'search', ['query' => 'plainword'])->assertOk()->json('result.structuredContent.results');
        $this->assertSame([$this->public->project->slug], array_values(array_unique(array_column($hits, 'project'))));
    }

    public function test_anonymous_requests_are_limited_per_address(): void
    {
        config(['docup.mcp.anonymous' => true]);

        for ($i = 0; $i < OAuthLimits::MCP_ANONYMOUS_PER_ADDRESS_PER_MINUTE; $i++) {
            $this->mcpTool($this->public, null, 'list_projects', [])->assertOk();
        }

        $refused = $this->mcpTool($this->public, null, 'list_projects', [])->assertStatus(429);
        $this->assertNotNull($refused->headers->get('Retry-After'));
    }
}
