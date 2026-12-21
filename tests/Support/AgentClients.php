<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Support;

use App\Auth\Role;
use App\Auth\RoleAssignments;
use App\Auth\Scope;
use App\Egress\DnsResolver;
use App\Egress\Transport;
use App\Models\User;
use App\OAuth\AuthorizationPrompt;
use App\OAuth\ClientDirectory;
use App\OAuth\Clients;
use App\OAuth\SignInPrompt;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * §8.24.11 with nothing stood in but the client's own web server: the real
 * directory, sign-in and consent, over a fake egress transport. Used with
 * {@see OAuthFixture}, whose two stand-ins it takes back out.
 */
trait AgentClients
{
    protected const string AGENT = 'https://agent.example.test/client.json';

    protected FakeTransport $transport;

    protected FakeDnsResolver $dns;

    /** Named so that Laravel does not also call it: a trait's `setUp<Trait>` runs by itself. */
    protected function prepareAgentClients(): void
    {
        $this->withoutVite();
        $this->transport = new FakeTransport;
        $this->dns = (new FakeDnsResolver)->stable('agent.example.test', ['93.184.216.34']);
        $this->app->instance(Transport::class, $this->transport);
        $this->app->instance(DnsResolver::class, $this->dns);
        // After the network: activating the fixture's binding builds the egress client.
        $this->setUpOAuth();
        $this->app->bind(ClientDirectory::class, Clients::class);
        $this->app->bind(AuthorizationPrompt::class, SignInPrompt::class);
        $this->publish();
    }

    /**
     * Serve the client's metadata document, with any field changed or removed (null).
     *
     * @param  array<string, mixed>  $overrides
     */
    protected function publish(array $overrides = [], string $url = self::AGENT): void
    {
        $this->transport->json($url, array_filter($overrides + [
            'client_id' => $url,
            'client_name' => 'Example Agent',
            'redirect_uris' => [self::REDIRECT, 'http://127.0.0.1/callback'],
            'token_endpoint_auth_method' => 'none',
        ], static fn (mixed $value): bool => $value !== null));
    }

    protected function member(Role $role = Role::OrgMember): User
    {
        $user = User::factory()->create();
        app(RoleAssignments::class)->grant(user: $user, role: $role, scope: Scope::Organisation, scopeId: $this->organisation->id, organisationId: $this->organisation->id, source: 'manual');

        return $user;
    }

    /**
     * Sign a reader in for the agent and arrive at the consent step.
     *
     * @param  array<string, string|null>  $overrides
     * @return TestResponse<Response>
     */
    protected function reachConsent(User $reader, array $overrides = []): TestResponse
    {
        $this->authorize($overrides + ['client_id' => self::AGENT])->assertRedirect('/oauth/authorize/sign-in');
        $claimed = $this->actingAs($reader)->get('/oauth/authorize/docup')->assertRedirect();
        $this->get((string) $claimed->headers->get('Location'))->assertRedirect('/oauth/authorize/consent');

        return $this->get('/oauth/authorize/consent');
    }

    /** @return TestResponse<Response> */
    protected function decide(string $decision): TestResponse
    {
        return $this->post('/oauth/authorize/consent', ['decision' => $decision]);
    }

    /** Approve the client for the organisation, as its administrator's decision leaves it. */
    protected function approve(string $client = self::AGENT): void
    {
        DB::table('oauth_client_approvals')->where('organisation_id', $this->organisation->id)->where('client', $client)->update(['state' => 'approved']);
    }

    /**
     * A connected agent's first tokens, consented to by this reader.
     *
     * @return array{access_token: string, refresh_token: string}
     */
    protected function connect(User $reader): array
    {
        DB::table('organisations')->where('id', $this->organisation->id)->update(['agent_client_policy' => 'any']);
        $this->reachConsent($reader)->assertOk();
        $response = $this->exchange($this->redirectQuery($this->decide('allow'))['code'], ['client_id' => self::AGENT])->assertOk();

        return ['access_token' => (string) $response->json('access_token'), 'refresh_token' => (string) $response->json('refresh_token')];
    }
}
