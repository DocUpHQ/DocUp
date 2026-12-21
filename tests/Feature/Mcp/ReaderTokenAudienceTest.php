<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Auth\OrganisationContext;
use App\Auth\Providers\BindingRefused;
use App\Auth\Providers\ReaderCredentials;
use App\Models\Project;
use App\Search\Indexer;
use App\Support\Uuid;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\PendingCommand;
use Tests\Support\AbuseCorpus;
use Tests\Support\CommitsSearchDocuments;
use Tests\Support\McpReaderTokens;
use Tests\Support\SearchFixture;
use Tests\TestCase;

/**
 * 🛑 §8.24.8 (RM-361): a reader token reaches the MCP endpoint only when its
 * issuer chose so, only for its own project, and each MCP request is a use.
 */
final class ReaderTokenAudienceTest extends TestCase
{
    use CommitsSearchDocuments;
    use McpReaderTokens;

    private SearchFixture $fixture;

    private SearchFixture $sibling;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('artifacts');
        Cache::flush();
        config(['docup.mcp.enabled' => true, 'docup.mcp.anonymous' => false]);

        $this->fixture = $this->searchFixture('mcpaud');
        $this->sibling = $this->fixture->sibling('mcpaus');

        foreach ([$this->fixture, $this->sibling] as $fixture) {
            $version = $fixture->version('v1', 'members');
            $fixture->publish($version, ['html/index.html' => '<html><body><main><h1>Home</h1><p>Members only.</p></main></body></html>']);
            $fixture->channels(default: $version, stable: $version, latest: $version);
        }

        DB::table('organisations')->where('id', $this->fixture->organisation->id)->update(['agent_access' => 'opt_out']);

        foreach ([$this->fixture, $this->sibling] as $fixture) {
            app(Indexer::class)->indexProject(Project::withoutGlobalScopes()->findOrFail($fixture->project->id));
        }
    }

    protected function tearDown(): void
    {
        DB::table('reader_credentials')->whereIn('organisation_id', DB::table('organisations')->where('slug', 'like', 'mcpaud-%')->pluck('id'))->delete();
        $this->cleanUpCommittedSearchData();

        parent::tearDown();
    }

    public function test_a_token_is_for_documentation_only_unless_its_issuer_chooses_agents(): void
    {
        [$plainId] = $this->readerToken($this->fixture, forAgents: false);
        [$agentId] = $this->readerToken($this->fixture, forAgents: true);

        $this->assertSame('docs', DB::table('reader_credentials')->where('id', $plainId)->value('audiences'));
        $this->assertSame('docs,mcp', DB::table('reader_credentials')->where('id', $agentId)->value('audiences'));

        $audited = DB::table('audit_events')->where('action', 'reader.credential.issued')->where('subject_id', $agentId)->value('payload');
        $this->assertStringContainsString('docs,mcp', (string) $audited, 'the choice is in the audit chain');
    }

    /** 🛑 mcp-010: a `docs`-only token is refused at the endpoint. */
    public function test_a_docs_only_token_is_refused(): void
    {
        [, $secret] = $this->readerToken($this->fixture, forAgents: false);

        $refused = $this->mcpTool($this->fixture, $secret, 'list_projects', [])->assertStatus(401);
        $this->assertStringContainsString('error="'.AbuseCorpus::expect('mcp-010').'"', (string) $refused->headers->get('WWW-Authenticate'));
    }

    /** 🛑 mcp-011: an `mcp` token reaches its own project and no other. */
    public function test_an_mcp_token_reaches_its_own_project_only(): void
    {
        [, $secret] = $this->readerToken($this->fixture);

        $projects = $this->mcpTool($this->fixture, $secret, 'list_projects', [])->assertOk()->json('result.structuredContent.projects');
        $this->assertSame([$this->fixture->project->slug], array_column($projects, 'slug'));

        $other = $this->mcpTool($this->fixture, $secret, 'fetch', ['id' => 'docup://'.$this->fixture->organisation->slug.'/'.$this->sibling->project->slug.'/en/v1/index.html']);
        $this->assertSame((int) AbuseCorpus::expect('mcp-011'), $other->json('error.code'));
    }

    public function test_each_mcp_request_is_a_use(): void
    {
        [$id, $secret] = $this->readerToken($this->fixture, maxUses: 2);

        $this->mcpTool($this->fixture, $secret, 'list_projects', [])->assertOk();
        $this->mcpTool($this->fixture, $secret, 'list_projects', [])->assertOk();
        $this->mcpTool($this->fixture, $secret, 'list_projects', [])->assertStatus(401);

        $this->assertSame(2, (int) DB::table('reader_credentials')->where('id', $id)->value('uses'));
    }

    public function test_a_share_link_cannot_be_for_agents(): void
    {
        $this->expectException(BindingRefused::class);

        app(OrganisationContext::class)->for($this->fixture->organisation->id);
        app(ReaderCredentials::class)->issue(
            project: Project::query()->findOrFail($this->fixture->project->id),
            bindingId: random_bytes(16),
            kind: 'shared_link',
            label: 'a link',
            expiresAt: time() + 3600,
            forAgents: true,
        );
    }

    public function test_the_cli_issues_a_token_for_agents_only_when_asked(): void
    {
        [, , $binding] = $this->readerToken($this->fixture);

        $command = $this->artisan('docup:share-links:issue', [
            'project' => $this->fixture->project->id_text ?? $this->fixture->project->slug,
            'binding' => Uuid::toText($binding),
            'label' => 'ci agent',
            '--reader-token' => true,
            '--for-agents' => true,
        ]);
        $this->assertInstanceOf(PendingCommand::class, $command);
        // A PendingCommand held in a variable runs only when told to.
        $command->run();

        $this->assertSame('docs,mcp', DB::table('reader_credentials')->where('label', 'ci agent')->value('audiences'));
    }
}
