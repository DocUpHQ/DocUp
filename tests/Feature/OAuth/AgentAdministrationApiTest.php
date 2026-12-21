<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\OAuth;

use App\Auth\ApiTokens;
use App\Auth\Capability;
use App\Auth\OrganisationContext;
use App\Auth\Role;
use App\Mcp\McpSettings;
use App\Models\Organisation;
use App\Models\User;
use App\OAuth\ClientApprovals;
use App\OAuth\ConnectedAgents;
use App\OAuth\OAuthClient;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\AgentClients;
use Tests\Support\OAuthFixture;
use Tests\TestCase;

/**
 * 🛑 §8.24.13 and §8.19.1: what an administrator does on the page, a token
 * and the shell do too, through the same services and into the same audit
 * chain; and nobody reaches another organisation's.
 */
final class AgentAdministrationApiTest extends TestCase
{
    use AgentClients;
    use DatabaseTransactions;
    use OAuthFixture;

    private const string API = '/api/v3/organisation/';

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepareAgentClients();
    }

    public function test_the_api_sets_the_policy_and_decides_requests(): void
    {
        $token = $this->token($this->member(Role::OrgAdmin));
        app(ClientApprovals::class)->request($this->organisation, new OAuthClient(self::AGENT, 'Example Agent', [self::REDIRECT]));

        $this->withToken($token)->getJson(self::API.'agent-client-policy')->assertOk()->assertExactJson(['data' => ['client_policy' => 'approved', 'grant_days' => 30]]);
        $this->withToken($token)->putJson(self::API.'agent-client-policy', ['client_policy' => 'any', 'grant_days' => 7])->assertOk()->assertJsonPath('data.grant_days', 7);
        $this->withToken($token)->putJson(self::API.'agent-client-policy', ['client_policy' => 'any', 'grant_days' => 91])->assertStatus(422);
        $this->withToken($token)->putJson(self::API.'agent-client-policy', ['client_policy' => 'none'])->assertStatus(422);

        $id = (string) $this->withToken($token)->getJson(self::API.'agent-approvals')->assertOk()->assertJsonPath('data.0.state', 'pending')->json('data.0.id');
        $this->withToken($token)->putJson(self::API.'agent-approvals/'.$id, ['decision' => 'approve'])->assertOk()->assertJsonPath('data.state', 'approved');
        $this->withToken($token)->putJson(self::API.'agent-approvals/'.$id, ['decision' => 'maybe'])->assertStatus(422);
        $this->assertTrue(app(ClientApprovals::class)->admits(self::AGENT, $this->organisation));

        $payload = (string) DB::table('audit_events')->where('action', 'organisation.agent_client_policy_updated')->where('organisation_id', $this->organisation->id)->value('payload');
        $this->assertStringContainsString('approved', $payload);
    }

    public function test_the_api_registers_and_removes_a_client_and_shows_its_secret_once(): void
    {
        $token = $this->token($this->member(Role::OrgAdmin));

        $made = $this->withToken($token)->postJson(self::API.'agent-clients', ['name' => 'Build bot', 'redirect_uris' => [self::REDIRECT], 'confidential' => true])->assertCreated();
        $this->assertStringStartsWith('docup_ocs_', (string) $made->json('secret'));
        $list = $this->withToken($token)->getJson(self::API.'agent-clients')->assertOk();
        $this->assertStringNotContainsString((string) $made->json('secret'), (string) $list->getContent());
        $this->assertSame($made->json('data'), $list->json('data.0'));

        $this->withToken($token)->postJson(self::API.'agent-clients', ['name' => 'Bad', 'redirect_uris' => ['http://agent.example.test/cb']])->assertStatus(422);
        $this->withToken($token)->deleteJson(self::API.'agent-clients/'.$made->json('data.id'))->assertNoContent();
        $this->withToken($token)->deleteJson(self::API.'agent-clients/'.$made->json('data.id'))->assertNotFound();
    }

    public function test_the_api_lists_and_ends_connections_and_stops_at_its_own_organisation(): void
    {
        $reader = $this->member();
        $agent = $this->connect($reader)['access_token'];
        $elsewhere = $this->token($this->administratorOf($this->otherOrganisation), $this->otherOrganisation);

        $id = app(ConnectedAgents::class)->ofOrganisation($this->organisation)[0]['id'];
        $this->withToken($elsewhere)->getJson(self::API.'agent-connections')->assertOk()->assertExactJson(['data' => []]);
        $this->withToken($elsewhere)->deleteJson(self::API.'agent-connections/'.$id)->assertNotFound();
        $this->mcp($agent)->assertOk();

        $token = $this->token($this->member(Role::OrgAdmin));
        $this->withToken($token)->getJson(self::API.'agent-connections')->assertOk()
            ->assertJsonPath('data.0.reader', $reader->name)
            ->assertJsonPath('data.0.client', 'Example Agent')
            ->assertJsonPath('data.0.host', 'agent.example.test');
        $this->withToken($token)->deleteJson(self::API.'agent-connections/'.$id)->assertNoContent();
        $this->mcp($agent)->assertStatus(401);
    }

    public function test_a_token_without_the_capability_sees_no_connection_and_changes_nothing(): void
    {
        $token = $this->token($this->member(Role::OrgAdmin), capabilities: [Capability::OrganisationView]);

        $this->withToken($token)->getJson(self::API.'agent-client-policy')->assertOk();

        foreach ([['GET', 'agent-connections'], ['GET', 'agent-approvals'], ['PUT', 'agent-client-policy'], ['POST', 'agent-clients']] as [$method, $path]) {
            $this->assertContains($this->withToken($token)->json($method, self::API.$path)->getStatusCode(), [403, 404], $path);
        }
    }

    public function test_the_shell_does_what_the_page_does(): void
    {
        $administrator = $this->member(Role::OrgAdmin);
        $slug = $this->organisation->slug;
        $as = ['organisation' => $slug, '--as' => $administrator->email, '--json' => true];

        $this->assertSame(1, Artisan::call('docup:agents:clients', ['organisation' => $slug, '--policy' => 'any']), '🛑 a change names who made it');
        $this->assertSame(0, Artisan::call('docup:agents:clients', $as + ['--policy' => 'any', '--days' => '14', '--register' => 'Build bot', '--redirect' => [self::REDIRECT], '--confidential' => true]));
        $shown = $this->shown();
        $this->assertSame(['any', 14], [$shown['client_policy'], $shown['grant_days']]);
        $this->assertIsString($shown['secret']);
        $this->assertStringStartsWith('docup_ocs_', $shown['secret']);

        $registered = DB::table('oauth_clients')->where('organisation_id', $this->organisation->id)->value('id_text');
        $this->assertSame(0, Artisan::call('docup:agents:clients', $as + ['--remove' => $registered]));
        $this->assertSame([], $this->shown()['clients']);
        $this->assertSame(1, Artisan::call('docup:agents:clients', $as + ['--approve' => '0190a6b2-0000-7000-8000-000000000000']));
        $this->assertSame(1, Artisan::call('docup:agents:clients', $as + ['--days' => '0']));
    }

    public function test_the_shell_turns_mcp_off_for_everybody_at_the_next_request(): void
    {
        $agent = $this->connect($this->member())['access_token'];
        $this->mcp($agent)->assertOk();

        $this->assertSame(0, Artisan::call('docup:mcp', ['--enabled' => 'off', '--json' => true]));
        $this->assertFalse($this->shown()['enabled']);
        $this->mcp($agent)->assertNotFound();

        $this->assertSame(0, Artisan::call('docup:mcp', ['--enabled' => 'on', '--origin' => ['https://App.example.com/']]));
        $this->mcp($agent)->assertOk();
        $this->assertSame(['https://app.example.com'], app(McpSettings::class)->current()['origins']);

        foreach ([['--origin' => ['http://app.example.com']], ['--origin' => ['https://app.example.com/path']], ['--origin' => ['*']], ['--enabled' => 'maybe'], ['--block' => 'localhost']] as $refused) {
            $this->assertSame(1, Artisan::call('docup:mcp', $refused), (string) json_encode($refused));
        }

        $this->assertSame(0, Artisan::call('docup:mcp', ['--block' => 'agent.example.test']));
        $this->mcp($agent)->assertStatus(401);
        $this->assertTrue(DB::table('audit_events')->where('action', 'installation.mcp_settings_updated')->exists());
    }

    /** @return array<string, mixed> the last command's JSON */
    private function shown(): array
    {
        $shown = json_decode(Artisan::output(), true);
        $this->assertIsArray($shown);

        return $shown;
    }

    private function administratorOf(Organisation $organisation): User
    {
        $mine = $this->organisation;
        $this->organisation = $organisation;
        $user = $this->member(Role::OrgAdmin);
        $this->organisation = $mine;

        return $user;
    }

    /** @param  list<Capability>  $capabilities */
    private function token(User $user, ?Organisation $organisation = null, array $capabilities = [Capability::OrganisationView, Capability::OrganisationUpdate]): string
    {
        $organisation ??= $this->organisation;
        app(OrganisationContext::class)->for($organisation->id);
        [, $plain] = app(ApiTokens::class)->mint(user: $user, organisation: $organisation, name: 'agents', capabilities: $capabilities);
        app(OrganisationContext::class)->forget();

        return $plain;
    }
}
