<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Access\PolicySimulator;
use App\Access\ReaderPolicies;
use App\Access\SimulatedIdentity;
use App\Api\Presenter;
use App\Auth\OrganisationContext;
use App\Mcp\AgentSimulation;
use App\Models\Project;
use App\Models\User;
use App\Support\Uuid;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\CommitsSearchDocuments;
use Tests\Support\SearchFixture;
use Tests\TestCase;

/**
 * 🛑 §8.12.25's "as an agent" (§8.24.7): for one identity and one URL, the
 * simulator shows exposure first and then the reader's own decision, and the
 * agent's verdict is never wider than the reader's.
 *
 * Each state is reached by changing one setting from the one before it, so a
 * test that passed with the wrong state first would fail here.
 */
final class AgentSimulationTest extends TestCase
{
    use CommitsSearchDocuments;

    private SearchFixture $fixture;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('artifacts');
        Cache::flush();
        config(['docup.mcp.enabled' => true, 'docup.mcp.anonymous' => true]);

        $this->fixture = $this->searchFixture('mcpsim');
        $version = $this->fixture->version('v1');
        $this->fixture->publish($version, [
            'html/index.html' => '<html><body><main><h1>Home</h1></main></body></html>',
            'html/internal/secret.html' => '<html><body><main><h1>Secret</h1></main></body></html>',
        ]);
        $this->fixture->channels(default: $version, stable: $version, latest: $version);

        $context = app(OrganisationContext::class);
        $context->for($this->fixture->organisation->id);
        $project = Project::query()->findOrFail($this->fixture->project->id);
        $policies = app(ReaderPolicies::class);
        $policies->createFor($project);
        $policies->addRule($project, label: 'internal', allow: true, requirement: ['leaf' => 'binding', 'driver' => 'oidc'], pathPatterns: ['/internal'], position: 10);
        $policies->addRule($project, label: 'public', allow: true, requirement: ['leaf' => 'public'], publicCacheMode: true, position: 20);
        $context->forget();
        Cache::flush();
    }

    protected function tearDown(): void
    {
        $this->cleanUpCommittedSearchData();

        parent::tearDown();
    }

    public function test_exposure_comes_first_then_the_readers_decision(): void
    {
        $this->assertSame('unexposed', $this->state('/en/v1/index.html'), 'agent access defaults to off');

        $this->settings(organisation: 'opt_in', project: 'inherit');
        $this->assertSame('unexposed', $this->state('/en/v1/index.html'), 'opt_in exposes only what is marked exposed');

        $this->settings(organisation: 'opt_in', project: 'exposed');
        $this->assertSame('allowed', $this->state('/en/v1/index.html'));

        $this->settings(organisation: 'opt_out', project: 'inherit');
        $this->assertSame('allowed', $this->state('/en/v1/index.html'));
        $this->assertSame('denied', $this->state('/en/v1/internal/secret.html'), 'the path rule refuses the reader, so the agent too');

        $this->settings(organisation: 'opt_out', project: 'hidden');
        $this->assertSame('unexposed', $this->state('/en/v1/index.html'));
    }

    public function test_no_agent_acts_as_a_member_or_anonymously_without_the_switch(): void
    {
        $this->settings(organisation: 'opt_out', project: 'inherit');

        $member = User::factory()->create();
        DB::table('role_assignments')->insert([
            'id' => Uuid::v7(), 'organisation_id' => $this->fixture->organisation->id, 'subject_type' => 'user', 'subject_id' => $member->id,
            'scope_type' => 'organisation', 'scope_id' => $this->fixture->organisation->id, 'role' => 'org_admin', 'source' => 'manual', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->assertSame('not_a_principal', $this->state('/en/v1/index.html', SimulatedIdentity::member($member->id)));

        config(['docup.mcp.anonymous' => false]);
        $this->assertSame('not_a_principal', $this->state('/en/v1/index.html'));

        config(['docup.mcp.enabled' => false]);
        $this->assertSame('off', $this->state('/en/v1/index.html'));
    }

    public function test_the_presented_answer_carries_the_agent_view(): void
    {
        $this->settings(organisation: 'opt_out', project: 'inherit');
        $answer = app(PolicySimulator::class)->simulate($this->fixture->project, SimulatedIdentity::anonymous(), $this->fixture->host, '/en/v1/index.html');

        $presented = Presenter::policySimulation($answer, app(AgentSimulation::class)->view($answer));

        $this->assertSame(['state' => 'allowed', 'organisation_access' => 'opt_out', 'project_exposure' => 'inherit', 'exposed' => true, 'allowed' => true], $presented['agent']);
        $this->assertNull(Presenter::policySimulation($answer)['agent']);

        $unresolved = app(PolicySimulator::class)->simulate($this->fixture->project, SimulatedIdentity::anonymous(), $this->fixture->host, '/no-such-language/x/');
        $this->assertNull(app(AgentSimulation::class)->view($unresolved), 'a URL that reached no version has nothing to expose');
    }

    private function state(string $path, ?SimulatedIdentity $identity = null): ?string
    {
        app(OrganisationContext::class)->forget();
        $answer = app(PolicySimulator::class)->simulate($this->fixture->project, $identity ?? SimulatedIdentity::anonymous(), $this->fixture->host, $path);

        return app(AgentSimulation::class)->view($answer)?->state;
    }

    private function settings(string $organisation, string $project): void
    {
        DB::table('organisations')->where('id', $this->fixture->organisation->id)->update(['agent_access' => $organisation]);
        DB::table('projects')->where('id', $this->fixture->project->id)->update(['agent_exposure' => $project]);
    }
}
