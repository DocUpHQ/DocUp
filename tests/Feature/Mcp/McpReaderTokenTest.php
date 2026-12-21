<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Access\ReaderPolicies;
use App\Auth\OrganisationContext;
use App\Auth\Providers\Bindings;
use App\Auth\Providers\BindingState;
use App\Auth\Providers\ReaderCredentials;
use App\Mcp\Protocol;
use App\Models\Project;
use App\Models\User;
use App\Search\Indexer;
use App\Support\Uuid;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\AbuseCorpus;
use Tests\Support\CommitsSearchDocuments;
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

        [$this->credentialId, $this->secret] = $this->token($this->fixture);
        DB::table('reader_credentials')->where('id', $this->credentialId)->update(['audiences' => 'docs,mcp']);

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

        $fetched = $this->tool($this->fixture, $this->secret, 'fetch', ['id' => 'docup://'.$this->fixture->organisation->slug.'/'.$this->fixture->project->slug.'/en/v1/index.html']);

        $this->assertSame(200, $fetched->getStatusCode(), (string) $fetched->getContent());
        $this->assertStringContainsString('Quillword for members.', (string) $fetched->json('result.structuredContent.markdown'));
    }

    public function test_a_token_with_only_the_docs_audience_is_not_a_credential_here(): void
    {
        DB::table('reader_credentials')->where('id', $this->credentialId)->update(['audiences' => 'docs']);

        $refused = $this->tool($this->fixture, $this->secret, 'list_projects', []);

        $this->assertSame(401, $refused->getStatusCode());
        $this->assertStringContainsString('error="invalid_token"', (string) $refused->headers->get('WWW-Authenticate'));
    }

    /** 🛑 mcp-004: a token is bound to its own organisation's endpoint. */
    public function test_another_organisations_endpoint_refuses_the_token(): void
    {
        $other = $this->searchFixture('mcpoth');
        DB::table('organisations')->where('id', $other->organisation->id)->update(['agent_access' => 'opt_out']);

        $refused = $this->tool($other, $this->secret, 'list_projects', []);

        $this->assertSame(401, $refused->getStatusCode());
        $this->assertStringContainsString('error="'.AbuseCorpus::expect('mcp-004').'"', (string) $refused->headers->get('WWW-Authenticate'));
    }

    /** 🛑 mcp-009: a revoked token is refused on the very next request (§10.8: no positive cache). */
    public function test_a_revoked_token_is_refused_on_the_next_request(): void
    {
        $this->assertSame(200, $this->tool($this->fixture, $this->secret, 'list_projects', [])->getStatusCode());

        app(ReaderCredentials::class)->revoke($this->credentialId, 'test');

        $refused = $this->tool($this->fixture, $this->secret, 'list_projects', []);
        $this->assertSame(401, $refused->getStatusCode());
        $this->assertStringContainsString('error="'.AbuseCorpus::expect('mcp-009').'"', (string) $refused->headers->get('WWW-Authenticate'));
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return TestResponse<Response>
     */
    private function tool(SearchFixture $fixture, string $token, string $name, array $arguments): TestResponse
    {
        app(OrganisationContext::class)->forget();

        return $this->call('POST', '/mcp/'.$fixture->organisation->slug, [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_AUTHORIZATION' => 'Bearer '.$token,
            'HTTP_MCP_PROTOCOL_VERSION' => Protocol::LATEST,
            'HTTP_MCP_METHOD' => 'tools/call',
            'HTTP_MCP_NAME' => $name,
        ], (string) json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => [
            'name' => $name,
            'arguments' => $arguments === [] ? new \stdClass : $arguments,
            '_meta' => [Protocol::META_PROTOCOL_VERSION => Protocol::LATEST],
        ]]));
    }

    /**
     * An active project-scoped reader-token binding admitted by the project's
     * policy, and one token issued against it.
     *
     * @return array{0: string, 1: string} the credential id (raw) and its secret
     */
    private function token(SearchFixture $fixture): array
    {
        $context = app(OrganisationContext::class);
        $context->spanAllOrganisations();
        $operator = User::factory()->create();
        $bindings = app(Bindings::class);

        $binding = $bindings->create(
            scopeType: 'project',
            scopeId: $fixture->project->id,
            type: 'reader_token',
            name: 'agents',
            organisationId: $fixture->organisation->id,
            shareable: false,
        );
        $bindings->transition($binding, BindingState::Verifying);
        $bindings->probe($binding);
        $bindings->recordTestLogin($binding, $operator->id);
        $bindings->transition($binding, BindingState::Active);

        $context->for($fixture->organisation->id);
        $project = Project::query()->findOrFail($fixture->project->id);
        $policies = app(ReaderPolicies::class);
        $policies->createFor($project);
        // §12.3 reaches the restricted rung only for a rule naming the version.
        $policies->addRule($project, label: 'tokens', allow: true, requirement: ['leaf' => 'bearer', 'binding_id' => Uuid::toText($binding)], versionSlugs: ['v1'], actorId: $operator->id);

        $issued = app(ReaderCredentials::class)->issue(project: $project, bindingId: $binding, kind: 'reader_token', label: 'agent');
        $context->forget();
        Cache::flush();

        return [$issued['id'], $issued['secret']];
    }
}
