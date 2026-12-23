<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Auth\Providers\ReaderCredentials;
use App\Models\Project;
use App\Search\Indexer;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\AbuseCorpus;
use Tests\Support\CommitsSearchDocuments;
use Tests\Support\McpReaderTokens;
use Tests\Support\SearchFixture;
use Tests\TestCase;

/**
 * 🛑 §8.24.8's reader-token principal: "A reader token (§8.12.16), which
 * reaches its own project only, whose audience includes `mcp`, satisfying
 * `{bearer}`. Existing tokens carry the `docs` audience only."
 *
 * A members-only project whose policy admits the token's binding, read
 * through the MCP endpoint with the token as `Authorization: Bearer`.
 */
final class McpReaderTokenTest extends TestCase
{
    use CommitsSearchDocuments;
    use McpReaderTokens;

    private SearchFixture $fixture;

    private string $secret;

    private string $credentialId;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('artifacts');
        Cache::flush();
        config(['docup.mcp.enabled' => true, 'docup.mcp.anonymous' => false]);

        $this->fixture = $this->searchFixture('mcptok');
        $version = $this->fixture->version('v1', 'members');
        $this->fixture->publish($version, ['html/index.html' => '<html><body><main><h1 id="home">Home</h1><p>Quillword for members.</p></main></body></html>']);
        $this->fixture->channels(default: $version, stable: $version, latest: $version);
        DB::table('organisations')->where('id', $this->fixture->organisation->id)->update(['agent_access' => 'opt_out']);

        [$this->credentialId, $this->secret] = $this->readerToken($this->fixture);

        app(Indexer::class)->indexProject(Project::withoutGlobalScopes()->findOrFail($this->fixture->project->id));
    }

    protected function tearDown(): void
    {
        // A credential restricts deleting its binding, which the organisation's deletion cascades to.
        DB::table('reader_credentials')->whereIn('organisation_id', DB::table('organisations')->where('slug', 'like', 'mcptok-%')->orWhere('slug', 'like', 'mcpoth-%')->pluck('id'))->delete();
        $this->cleanUpCommittedSearchData();

        parent::tearDown();
    }

    public function test_a_token_with_the_mcp_audience_reads_its_own_private_project(): void
    {

        $fetched = $this->mcpTool($this->fixture, $this->secret, 'fetch', ['id' => 'docup://'.$this->fixture->organisation->slug.'/'.$this->fixture->project->slug.'/en/v1/index.html']);

        $this->assertSame(200, $fetched->getStatusCode(), (string) $fetched->getContent());
        $this->assertStringContainsString('Quillword for members.', (string) $fetched->json('result.structuredContent.markdown'));
    }

    public function test_a_token_with_only_the_docs_audience_is_not_a_credential_here(): void
    {
        DB::table('reader_credentials')->where('id', $this->credentialId)->update(['audiences' => 'docs']);

        $refused = $this->mcpTool($this->fixture, $this->secret, 'list_projects', []);

        $this->assertSame(401, $refused->getStatusCode());
        $this->assertStringContainsString('error="invalid_token"', (string) $refused->headers->get('WWW-Authenticate'));
    }

    /** 🛑 mcp-004: a token is bound to its own organisation's endpoint. */
    public function test_another_organisations_endpoint_refuses_the_token(): void
    {
        $other = $this->searchFixture('mcpoth');
        DB::table('organisations')->where('id', $other->organisation->id)->update(['agent_access' => 'opt_out']);

        $refused = $this->mcpTool($other, $this->secret, 'list_projects', []);

        $this->assertSame(401, $refused->getStatusCode());
        $this->assertStringContainsString('error="'.AbuseCorpus::expect('mcp-004').'"', (string) $refused->headers->get('WWW-Authenticate'));
    }

    /** 🛑 mcp-009: a revoked token is refused on the very next request (§10.8: no positive cache). */
    public function test_a_revoked_token_is_refused_on_the_next_request(): void
    {
        $this->assertSame(200, $this->mcpTool($this->fixture, $this->secret, 'list_projects', [])->getStatusCode());

        app(ReaderCredentials::class)->revoke($this->credentialId, 'test');

        $refused = $this->mcpTool($this->fixture, $this->secret, 'list_projects', []);
        $this->assertSame(401, $refused->getStatusCode());
        $this->assertStringContainsString('error="'.AbuseCorpus::expect('mcp-009').'"', (string) $refused->headers->get('WWW-Authenticate'));
    }
}
