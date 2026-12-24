<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\OAuth;

use App\Auth\Role;
use App\Auth\RoleAssignments;
use App\Auth\Scope;
use App\Models\User;
use App\OAuth\ClientApprovals;
use App\OAuth\ConnectedAgents;
use App\OAuth\OAuthClient;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Tests\Support\AgentClients;
use Tests\Support\OAuthFixture;
use Tests\TestCase;

/**
 * 🛑 §8.24.13: a person ends their own connections, an administrator any in
 * the organisation, an installation owner anything; and nobody else's page
 * shows them or ends them.
 */
final class ConnectedAppsPageTest extends TestCase
{
    use AgentClients;
    use DatabaseTransactions;
    use OAuthFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepareAgentClients();
    }

    public function test_a_person_sees_and_ends_their_own_connections_only(): void
    {
        $reader = $this->member();
        $token = $this->connect($reader)['access_token'];
        $id = app(ConnectedAgents::class)->ofUser($reader->id)[0]['id'];

        $this->actingAs($reader)->get('/account')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Account/Show')
            ->has('agents', 1)
            ->where('agents.0.client', 'Example Agent')
            ->where('agents.0.host', 'agent.example.test')
            ->where('agents.0.organisation', 'OAuth Co'));

        $other = $this->member();
        $this->actingAs($other)->get('/account')->assertInertia(fn (AssertableInertia $page) => $page->has('agents', 0));
        $this->actingAs($other)->delete('/account/agents/'.$id)->assertNotFound();
        $this->mcp($token)->assertOk();

        $this->actingAs($reader)->from('/account')->delete('/account/agents/'.$id)->assertRedirect('/account');
        $this->mcp($token)->assertStatus(401);
        $this->actingAs($reader)->delete('/account/agents/'.$id)->assertNotFound();

        $event = DB::table('audit_events')->where('action', 'oauth.grant_revoked')->where('organisation_id', $this->organisation->id)->sole();
        $this->assertSame($reader->id, $event->actor_id, 'the chain names who ended it');
    }

    public function test_an_administrator_decides_registers_and_disconnects_on_the_page(): void
    {
        $token = $this->connect($this->member())['access_token'];
        app(ClientApprovals::class)->request($this->organisation, new OAuthClient('https://other.example.test/a.json', 'Other', [self::REDIRECT]));
        $administrator = $this->member(Role::OrgAdmin);
        $base = '/o/'.$this->organisation->slug.'/agents';

        $page = $this->actingAs($administrator)->get($base)->assertOk();
        $page->assertInertia(fn (AssertableInertia $inertia) => $inertia
            ->has('approvals', 1)
            ->has('connections', 1)
            ->has('clients', 0)
            ->where('policy.grant_days_max', 90)
            ->missingFlash('registered'));
        /** @var array{approvals: list<array{id: string}>, connections: list<array{id: string}>} $props */
        $props = $page->viewData('page')['props'];

        $this->put($base.'/approvals/'.$props['approvals'][0]['id'], ['decision' => 'refuse'])->assertRedirect();
        $this->assertSame('refused', DB::table('oauth_client_approvals')->where('organisation_id', $this->organisation->id)->value('state'));

        $this->put($base.'/policy', ['client_policy' => 'any', 'grant_days' => 5])->assertRedirect();
        $this->assertSame(5, (int) DB::table('organisations')->where('id', $this->organisation->id)->value('agent_grant_days'));

        $this->from($base)->post($base.'/clients', ['name' => 'Build bot', 'redirect_uris' => self::REDIRECT."\n", 'confidential' => true])->assertRedirect($base);
        $this->get($base)->assertInertia(fn (AssertableInertia $inertia) => $inertia->hasFlash('registered.name', 'Build bot')->missing('registered')->has('clients', 1));
        $this->get($base)->assertInertia(fn (AssertableInertia $inertia) => $inertia->missingFlash('registered'));
        $this->from($base)->post($base.'/clients', ['name' => 'Bad', 'redirect_uris' => 'javascript:alert(1)', 'confidential' => false])->assertSessionHasErrors('redirect_uris');

        $this->delete($base.'/connections/'.$props['connections'][0]['id'])->assertRedirect();
        $this->mcp($token)->assertStatus(401);
    }

    public function test_a_member_who_is_not_an_administrator_finds_no_page(): void
    {
        $member = $this->member();
        $base = '/o/'.$this->organisation->slug.'/agents';

        $this->actingAs($member)->get($base)->assertNotFound();
        $this->actingAs($member)->put($base.'/policy', ['client_policy' => 'any', 'grant_days' => 5])->assertNotFound();
        $this->actingAs($member)->post($base.'/clients', ['name' => 'x', 'redirect_uris' => self::REDIRECT, 'confidential' => false])->assertNotFound();
        $this->assertSame('approved', DB::table('organisations')->where('id', $this->organisation->id)->value('agent_client_policy'));
    }

    public function test_an_installation_owner_sets_mcp_and_blocks_and_nobody_else_can(): void
    {
        $token = $this->connect($this->member())['access_token'];
        $owner = User::factory()->create();
        app(RoleAssignments::class)->grant(user: $owner, role: Role::InstallationOwner, scope: Scope::Installation, scopeId: null, organisationId: null, source: 'manual');

        $this->actingAs($this->member(Role::OrgAdmin))->get('/installation/mcp')->assertNotFound();
        $this->actingAs($owner)->get('/installation/mcp')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Installation/Mcp')
            ->where('settings.enabled', true)
            ->has('blocks', 0));

        $this->from('/installation/mcp')->put('/installation/mcp', ['enabled' => true, 'anonymous' => false, 'origins' => 'nonsense'])->assertSessionHasErrors('origins');
        $this->from('/installation/mcp')->post('/installation/mcp/blocks', ['value' => 'not a host'])->assertSessionHasErrors('value');

        $this->post('/installation/mcp/blocks', ['value' => self::AGENT])->assertRedirect();
        $this->mcp($token)->assertStatus(401);

        $page = $this->actingAs($owner)->get('/installation/mcp');
        /** @var list<array{id: string}> $blocks */
        $blocks = $page->viewData('page')['props']['blocks'];
        $this->delete('/installation/mcp/blocks/'.$blocks[0]['id'])->assertRedirect();
        $this->delete('/installation/mcp/blocks/'.$blocks[0]['id'])->assertNotFound();

        $this->put('/installation/mcp', ['enabled' => false, 'anonymous' => false, 'origins' => ''])->assertRedirect();
        $this->authorize(['client_id' => self::AGENT])->assertStatus(400);
    }
}
