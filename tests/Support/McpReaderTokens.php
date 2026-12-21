<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Support;

use App\Access\ReaderPolicies;
use App\Auth\OrganisationContext;
use App\Auth\Providers\Bindings;
use App\Auth\Providers\BindingState;
use App\Auth\Providers\ReaderCredentials;
use App\Mcp\Protocol;
use App\Models\Project;
use App\Models\User;
use App\Support\Uuid;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * §8.24.8's reader-token principal for tests: an active project-scoped
 * reader-token binding, a policy rule admitting it for `v1`, and one token
 * issued through the real {@see ReaderCredentials::issue()}.
 */
trait McpReaderTokens
{
    /**
     * @return array{0: string, 1: string, 2: string} the credential id and the binding id (raw), and the secret between them
     */
    protected function readerToken(SearchFixture $fixture, bool $forAgents = true, ?int $maxUses = null): array
    {
        $context = app(OrganisationContext::class);
        $context->spanAllOrganisations();
        $operator = User::factory()->create();
        $bindings = app(Bindings::class);

        $binding = $bindings->create(
            scopeType: 'project',
            scopeId: $fixture->project->id,
            type: 'reader_token',
            name: 'agents '.bin2hex(random_bytes(2)),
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
        // One policy per project: a second token on the same project adds a rule to it.
        if (! DB::table('reader_policies')->where('project_id', $project->id)->exists()) {
            $policies->createFor($project);
        }
        // §12.3 reaches the restricted rung only for a rule naming the version.
        $policies->addRule($project, label: 'tokens', allow: true, requirement: ['leaf' => 'bearer', 'binding_id' => Uuid::toText($binding)], versionSlugs: ['v1'], actorId: $operator->id);

        $issued = app(ReaderCredentials::class)->issue(project: $project, bindingId: $binding, kind: 'reader_token', label: 'agent', maxUses: $maxUses, forAgents: $forAgents);
        $context->forget();
        Cache::flush();

        return [$issued['id'], $issued['secret'], $binding];
    }

    /**
     * One MCP tool call with a bearer token.
     *
     * @param  array<string, mixed>  $arguments
     * @return TestResponse<Response>
     */
    protected function mcpTool(SearchFixture $fixture, ?string $token, string $name, array $arguments): TestResponse
    {
        app(OrganisationContext::class)->forget();
        $server = [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_MCP_PROTOCOL_VERSION' => Protocol::LATEST,
            'HTTP_MCP_METHOD' => 'tools/call',
            'HTTP_MCP_NAME' => $name,
        ];

        if ($token !== null) {
            $server['HTTP_AUTHORIZATION'] = 'Bearer '.$token;
        }

        return $this->call('POST', '/mcp/'.$fixture->organisation->slug, [], [], [], $server, (string) json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => [
            'name' => $name,
            'arguments' => $arguments === [] ? new \stdClass : $arguments,
            '_meta' => [Protocol::META_PROTOCOL_VERSION => Protocol::LATEST],
        ]]));
    }
}
