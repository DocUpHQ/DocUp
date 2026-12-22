<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\OAuth;

use App\Auth\ApiTokens;
use App\Auth\Capability;
use App\Auth\OrganisationContext;
use App\Auth\Providers\Bindings;
use App\Auth\Providers\BindingState;
use App\Auth\Role;
use App\Metrics\Exposition;
use App\Models\Organisation;
use App\Models\User;
use App\OAuth\AssertionReplays;
use App\OAuth\ClientBlocks;
use App\OAuth\ConnectedAgents;
use App\OAuth\EnterpriseAuthorization;
use App\OAuth\IdentityAssertions;
use App\OAuth\RegisteredClients;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\AbuseCorpus;
use Tests\Support\AgentClients;
use Tests\Support\OAuthFixture;
use Tests\Support\OidcTokens;
use Tests\TestCase;

/**
 * 🛑 §8.24.12: an ID-JAG from the organisation's identity provider buys one
 * access token, and nothing else that looks like one does.
 *
 * The client directory, the approval policy, discovery, the key set and the
 * signature are all real, over a fake egress transport. The signer is a
 * fixture because no released Keycloak issues an ID-JAG (§18.35).
 */
final class IdJagGrantTest extends TestCase
{
    use AgentClients;
    use DatabaseTransactions;
    use OAuthFixture;

    private const string REALM = 'https://login.idp.example.test/realms/acme';

    private OidcTokens $provider;

    /** Raw 16 bytes. */
    private string $idp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepareAgentClients();
        // Inside this test's transaction: a suite that commits may have left some behind.
        DB::table('id_jag_replays')->delete();
        $this->provider = new OidcTokens(kid: 'acme-key');
        $this->dns->stable('login.idp.example.test', ['93.184.216.34']);
        $this->serveRealm(self::REALM, $this->provider);
        $this->idp = $this->oidcBinding($this->organisation, 'Acme SSO');
        DB::table('organisations')->where('id', $this->organisation->id)->update(['agent_client_policy' => 'any']);
        $this->organisation->refresh();
        $this->trust($this->idp);
    }

    public function test_an_assertion_buys_one_access_token_with_nobody_asked(): void
    {
        $body = $this->present($this->assertion())->assertOk()->assertHeader('Cache-Control', 'no-store, private')->json();

        $this->assertEqualsCanonicalizing(['access_token', 'token_type', 'expires_in', 'scope'], array_keys($body), '🛑 no refresh token: the provider is asked again');
        $this->assertSame(['Bearer', 'docs:read'], [$body['token_type'], $body['scope']]);
        $this->assertGreaterThan(3500, $body['expires_in']);
        $this->mcp((string) $body['access_token'])->assertOk();

        $grant = DB::table('oauth_grants')->where('organisation_id', $this->organisation->id)->sole();
        $this->assertSame([self::AGENT, $this->resource(), 'identity_provider', $this->idp], [$grant->client, $grant->resource, $grant->agreed_by, $grant->binding_id]);
        $this->assertNull($grant->user_id);
        $this->assertLessThanOrEqual(3600, strtotime((string) $grant->expires_at) - time(), '🛑 it ends with its one token');
        $this->assertSame(0, DB::table('oauth_tokens')->where('grant_id', $grant->id)->where('kind', 'refresh')->count());
        $this->assertTrue(DB::table('audit_events')->where('action', 'oauth.grant_issued')->where('reason_code', 'assertion_exchanged')->where('organisation_id', $this->organisation->id)->exists());
        $this->assertSame('identity_provider', app(ConnectedAgents::class)->ofOrganisation($this->organisation)[0]['agreed_by']);
    }

    /** The same person is the same reader each time, and through a browser sign-in too. */
    public function test_the_subject_names_one_reader_identity(): void
    {
        $this->present($this->assertion())->assertOk();
        $this->present($this->assertion())->assertOk();
        $this->present($this->assertion(['sub' => 'somebody-else']))->assertOk();

        $this->assertSame(2, DB::table('reader_identities')->where('binding_id', $this->idp)->count());
        $this->assertSame(3, DB::table('oauth_grants')->where('organisation_id', $this->organisation->id)->count());
    }

    /**
     * What the draft allows and the common libraries send.
     *
     * @param  array<string, mixed>  $claims
     * @param  array<string, mixed>  $headers
     * @param  array<string, string>  $parameters
     */
    #[DataProvider('acceptable')]
    public function test_these_are_accepted(array $claims, array $headers = [], array $parameters = []): void
    {
        $this->present($this->assertion(self::filled($claims, $this), $headers), self::filled($parameters, $this))->assertOk();
    }

    /** @return iterable<string, array{0: array<string, mixed>, 1?: array<string, mixed>, 2?: array<string, string>}> */
    public static function acceptable(): iterable
    {
        yield 'one audience as a list' => [['aud' => ['{issuer}']]];
        yield 'one resource as a list' => [['resource' => ['{resource}']]];
        yield 'several resources, and a request that says which' => [['resource' => ['https://elsewhere.example.test/mcp', '{resource}']], [], ['resource' => '{resource}']];
        yield 'more scopes than ours' => [['scope' => 'chat.read docs:read']];
        yield 'a media type written in full' => [[], ['typ' => 'application/OAuth-ID-JAG+jwt']];
        yield 'the scope asked for as well' => [[], [], ['scope' => 'docs:read']];
        yield 'a clock two minutes slow' => [['iat' => 'now-400', 'exp' => 'now-100']];
        yield 'a clock two minutes fast' => [['iat' => 'now+100', 'exp' => 'now+400']];
        yield 'many groups' => [['groups' => array_map(static fn (int $i): string => 'department-with-a-long-name-'.$i, range(1, 200))]];
    }

    /**
     * 🛑 Each refused alike to the client, and by its own reason to the organisation.
     *
     * @param  array<string, mixed>  $claims
     * @param  array<string, mixed>  $headers
     * @param  array<string, string>  $parameters
     */
    #[DataProvider('refusals')]
    public function test_these_are_refused(string $reason, array $claims, array $headers = [], array $parameters = []): void
    {
        $response = $this->present($this->assertion(self::filled($claims, $this), $headers), self::filled($parameters, $this));

        $response->assertStatus(400)->assertExactJson(['error' => 'invalid_grant', 'error_description' => 'The grant is not valid.']);
        $this->assertSame(0, DB::table('oauth_grants')->where('organisation_id', $this->organisation->id)->count());
        $this->assertSame(0, DB::table('reader_identities')->where('binding_id', $this->idp)->count());
        $this->assertSame(0, DB::table('id_jag_replays')->count(), 'a refused assertion is not used up');
        $this->assertRefusalAudited($reason);
    }

    /** @return iterable<string, array{0: string, 1: array<string, mixed>, 2?: array<string, mixed>, 3?: array<string, string>}> */
    public static function refusals(): iterable
    {
        yield 'another authorization server' => ['oidc.audience_mismatch', ['aud' => 'https://other.example.test']];
        yield 'ours and another server' => ['oidc.audience_mismatch', ['aud' => ['{issuer}', 'https://other.example.test']]];
        yield 'our issuer with a trailing slash' => ['oidc.audience_mismatch', ['aud' => '{issuer}/']];
        yield 'no audience' => ['oidc.audience_mismatch', ['aud' => null]];
        yield 'an unknown issuer' => ['oidc.issuer_mismatch', ['iss' => 'https://login.idp.example.test/realms/other']];
        yield 'no issuer' => ['oidc.issuer_mismatch', ['iss' => null]];
        yield 'expired' => ['oidc.token_expired', ['iat' => 'now-500', 'exp' => 'now-200']];
        yield 'issued in the future' => ['oidc.token_expired', ['iat' => 'now+200', 'exp' => 'now+400']];
        yield 'no expiry' => ['oidc.token_expired', ['exp' => null]];
        yield 'an expiry of zero' => ['oidc.token_expired', ['exp' => 0]];
        yield 'no time of issue' => ['oidc.token_expired', ['iat' => null]];
        yield 'good for more than five minutes' => ['oidc.lifetime_too_long', ['exp' => 'now+330']];
        yield 'issued to another client' => ['oidc.client_mismatch', ['client_id' => 'https://other.example.test/client.json']];
        yield 'issued to no client' => ['oidc.client_mismatch', ['client_id' => null]];
        yield 'for another endpoint' => ['oidc.resource_mismatch', ['resource' => 'https://other.example.test/mcp/x'], [], ['resource' => '{resource}']];
        yield 'for no endpoint' => ['oidc.resource_mismatch', ['resource' => null], [], ['resource' => '{resource}']];
        yield 'no scope' => ['oidc.scope_missing', ['scope' => null]];
        yield 'another scope' => ['oidc.scope_missing', ['scope' => 'docs:readers chat.read']];
        yield 'no jti' => ['oidc.token_malformed', ['jti' => null]];
        yield 'an empty jti' => ['oidc.token_malformed', ['jti' => '']];
        yield 'no subject, with an email' => ['oidc.subject_missing', ['sub' => null, 'email' => 'ada@example.com']];
        yield 'an ordinary token of the provider\'s' => ['oidc.assertion_type_mismatch', [], ['typ' => 'JWT']];
        yield 'an issuer with several tenants' => ['oidc.tenant_unsupported', ['tenant' => 'acme']];
        yield 'bound to a key' => ['oidc.proof_required', ['cnf' => ['jkt' => 'abc']]];
    }

    /** 🛑 oauth-009. */
    public function test_a_replayed_assertion_is_refused_and_its_address_kept(): void
    {
        $assertion = $this->assertion(['jti' => 'once']);
        $token = (string) $this->present($assertion)->assertOk()->json('access_token');

        $this->present($assertion)->assertStatus(400)->assertJsonPath('error', AbuseCorpus::expect('oauth-009'));
        $this->assertRefusalAudited('oidc.assertion_replayed');
        $this->assertTrue(DB::table('security_events')->where('event', 'oidc.assertion_replayed')->where('organisation_id', $this->organisation->id)->exists());
        $this->mcp($token)->assertOk();

        // The same jti in a different assertion is still the same jti.
        $this->present($this->assertion(['jti' => 'once', 'sub' => 'another']))->assertStatus(400);
        $this->assertSame(1, DB::table('oauth_grants')->where('organisation_id', $this->organisation->id)->count());
    }

    /** 🛑 oauth-010 and oauth-012, by the outcome the corpus names. */
    public function test_an_assertion_meant_for_others_is_refused(): void
    {
        foreach (['https://other.example.test', [$this->issuer(), 'https://other.example.test']] as $audience) {
            $this->present($this->assertion(['aud' => $audience]))->assertStatus(400)->assertJsonPath('error', AbuseCorpus::expect('oauth-010'));
        }

        $this->present($this->assertion(['tenant' => 'another-company']))->assertStatus(400)->assertJsonPath('error', AbuseCorpus::expect('oauth-012'));
    }

    /** 🛑 oauth-011: §8.12.1, `email` MUST NEVER be used for linking or lookup. */
    public function test_an_email_address_links_nobody(): void
    {
        $member = $this->member();
        $this->present($this->assertion(['sub' => 'the-real-reader', 'email' => $member->email]))->assertOk();
        $real = DB::table('reader_identities')->where('binding_id', $this->idp)->sole();

        $this->present($this->assertion(['sub' => 'an-impostor', 'email' => $member->email, 'email_verified' => true, 'preferred_username' => $member->email]))->assertOk();

        $impostor = DB::table('reader_identities')->where('binding_id', $this->idp)->where('id', '!=', $real->id)->sole();
        $this->assertSame('separate identity', AbuseCorpus::expect('oauth-011'));
        $this->assertNotSame($real->subject_hash, $impostor->subject_hash);
        $this->assertSame(0, DB::table('oauth_grants')->where('user_id', $member->id)->count(), 'nor to the DocUp user of that address');

        foreach (['reader_identities', 'oauth_grants', 'id_jag_replays'] as $table) {
            foreach (DB::table($table)->get() as $row) {
                $this->assertStringNotContainsString($member->email, implode(' ', array_map(strval(...), (array) $row)), $table);
            }
        }

        $this->assertStringNotContainsString($member->email, DB::table('audit_events')->where('organisation_id', $this->organisation->id)->pluck('payload')->implode(' '));
    }

    public function test_a_signature_that_is_not_the_providers_is_refused(): void
    {
        $forger = new OidcTokens(kid: 'acme-key');
        $this->present($forger->assertion(self::REALM, $this->issuer(), self::AGENT, $this->resource()))->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
        $this->assertRefusalAudited('oidc.signature_invalid');

        $claims = ['iss' => self::REALM, 'sub' => 'x', 'aud' => $this->issuer(), 'client_id' => self::AGENT, 'resource' => $this->resource(), 'scope' => 'docs:read', 'jti' => 'n', 'iat' => time(), 'exp' => time() + 60];
        $this->present(OidcTokens::unsignedToken($claims))->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
        $this->assertRefusalAudited('oidc.algorithm_not_allowed');

        foreach (['', 'nonsense', 'a.b', 'a.b.c', 'a.'.base64_encode('{"resource":7}').'.c', 'a.'.base64_encode('[]').'.c'] as $nonsense) {
            $this->present($nonsense)->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
        }
    }

    public function test_it_is_off_until_an_administrator_names_a_provider(): void
    {
        $this->trust(null);
        $before = DB::table('audit_events')->count();

        $this->present($this->assertion())->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
        $this->assertSame(0, DB::table('oauth_grants')->count());
        $this->assertSame($before, DB::table('audit_events')->count(), 'nothing went wrong, so nothing is recorded');

        // 🛑 And another organisation's choice is not this one's.
        $theirs = $this->oidcBinding($this->otherOrganisation, 'Other SSO');
        app(EnterpriseAuthorization::class)->configure($this->otherOrganisation, $theirs, null);
        $this->present($this->assertion())->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
    }

    /** 🛑 §10.8: a binding that stops being active admits nobody, and stops who it admitted. */
    public function test_a_disabled_binding_stops_new_tokens_and_old_ones(): void
    {
        $token = (string) $this->present($this->assertion())->assertOk()->json('access_token');
        DB::table('auth_provider_bindings')->where('id', $this->idp)->update(['state' => BindingState::Disabled->value]);

        $this->mcp($token)->assertStatus(401);
        $this->present($this->assertion())->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
        $view = app(EnterpriseAuthorization::class)->view($this->organisation);
        $this->assertSame([Uuid::toText($this->idp), false], [$view['binding_id'], $view['active']]);
    }

    /** 🛑 Only an OIDC binding of this organisation or of the installation can be chosen. */
    public function test_a_provider_that_is_not_the_organisations_cannot_be_chosen(): void
    {
        $settings = app(EnterpriseAuthorization::class);
        $this->assertSame([Uuid::toText($this->idp)], array_column($settings->view($this->organisation)['choices'], 'id'));

        foreach ([$this->bindingId, $this->oidcBinding($this->otherOrganisation, 'Theirs'), random_bytes(16)] as $refused) {
            try {
                $settings->configure($this->organisation, $refused, null);
                $this->fail('a binding that is not a choice was accepted');
            } catch (\InvalidArgumentException) {
                $this->assertSame($this->idp, DB::table('organisations')->where('id', $this->organisation->id)->value('agent_idp_binding_id'));
            }
        }
    }

    public function test_changing_the_provider_ends_what_it_agreed_to_and_no_more(): void
    {
        $byProvider = (string) $this->present($this->assertion())->assertOk()->json('access_token');
        $byReader = $this->connect($this->member())['access_token'];

        $settings = app(EnterpriseAuthorization::class);
        $events = DB::table('audit_events')->where('action', 'organisation.agent_idp_updated')->count();
        $settings->configure($this->organisation, $this->idp, null);
        $this->mcp($byProvider)->assertOk();
        $this->assertSame($events, DB::table('audit_events')->where('action', 'organisation.agent_idp_updated')->count(), 'choosing what is chosen changes nothing');

        $administrator = User::factory()->create();
        $settings->configure($this->organisation, null, $administrator->id);

        $this->mcp($byProvider)->assertStatus(401);
        $this->mcp($byReader)->assertOk();
        $event = DB::table('audit_events')->where('action', 'organisation.agent_idp_updated')->orderByDesc('id')->first();
        $this->assertNotNull($event);
        $this->assertSame([$administrator->id, 'changed_by_administrator'], [$event->actor_id, $event->reason_code]);
        $this->assertStringContainsString(Uuid::toText($this->idp), (string) $event->payload);
        $this->assertSame('identity_provider_changed', DB::table('oauth_grants')->where('agreed_by', 'identity_provider')->value('revoked_reason'));
    }

    /**
     * 🛑 §8.24.11's client policy still applies. With no consent screen this is
     * where the administrators are asked, and only on the provider's word.
     */
    public function test_an_unapproved_application_is_refused_and_put_to_the_administrators(): void
    {
        DB::table('organisations')->where('id', $this->organisation->id)->update(['agent_client_policy' => 'approved']);

        // Nothing a stranger can send reaches the administrators' list.
        $this->present($this->assertion(['aud' => 'https://other.example.test']))->assertStatus(400);
        $this->assertSame(0, DB::table('oauth_client_approvals')->count());

        $assertion = $this->assertion();
        $this->present($assertion)->assertStatus(400)->assertJsonPath('error', 'unauthorized_client');
        $this->assertSame('pending', DB::table('oauth_client_approvals')->where('client', self::AGENT)->value('state'));
        $this->assertSame(0, DB::table('oauth_grants')->count());

        $this->approve();
        $token = (string) $this->present($assertion)->assertOk()->json('access_token');

        DB::table('oauth_client_approvals')->update(['state' => 'refused']);
        $this->mcp($token)->assertStatus(401);
        $this->present($this->assertion())->assertStatus(400)->assertJsonPath('error', 'unauthorized_client');
        $this->assertSame('refused', DB::table('oauth_client_approvals')->value('state'), 'asking again does not undo a refusal');

        DB::table('oauth_client_approvals')->delete();
        app(ClientBlocks::class)->block('agent.example.test', null);
        $this->present($this->assertion())->assertStatus(401)->assertJsonPath('error', 'invalid_client');
    }

    /** 🛑 draft-04 §9.1: a confidential client must prove it is itself, whatever its assertion says. */
    public function test_a_confidential_client_must_authenticate(): void
    {
        $client = app(RegisteredClients::class)->create($this->organisation, 'Build bot', [self::REDIRECT], true, null);
        $assertion = $this->provider->assertion(self::REALM, $this->issuer(), $client['client']->id, $this->resource());
        $basic = static fn (string $secret): array => ['Authorization' => 'Basic '.base64_encode(urlencode($client['client']->id).':'.urlencode($secret))];

        $this->present($assertion, ['client_id' => $client['client']->id])->assertStatus(401)->assertJsonPath('error', 'invalid_client');
        $this->form('/oauth/token', ['grant_type' => IdentityAssertions::GRANT_TYPE, 'assertion' => $assertion], $basic('wrong'))->assertStatus(401);
        $this->form('/oauth/token', ['grant_type' => IdentityAssertions::GRANT_TYPE, 'assertion' => $assertion], $basic((string) $client['secret']))->assertOk();
    }

    /** The provider being down says nothing about the assertion, which must still be good afterwards. */
    public function test_a_provider_that_cannot_be_reached_is_an_outage_and_not_a_refusal(): void
    {
        $assertion = $this->assertion();
        Cache::flush();
        $this->transport->raw(self::REALM.'/.well-known/openid-configuration', '', 503);
        $this->present($assertion)->assertStatus(503)->assertJsonPath('error', 'temporarily_unavailable');

        $this->serveRealm(self::REALM, $this->provider);
        Cache::flush();
        $this->present($assertion)->assertOk();
    }

    public function test_the_bindings_own_provisioning_still_decides_who_is_let_in(): void
    {
        $closed = $this->oidcBinding($this->organisation, 'Invited only', ['provisioning' => 'disabled']);
        $this->trust($closed);

        $this->present($this->assertion())->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
        $this->assertRefusalAudited('oidc.provisioning_disabled', $closed);
        $this->assertSame(0, DB::table('reader_identities')->where('binding_id', $closed)->count());

        $this->trust($this->idp);
        $token = (string) $this->present($this->assertion())->assertOk()->json('access_token');
        DB::table('reader_identities')->where('binding_id', $this->idp)->update(['deprovisioned_at' => now()]);
        $this->mcp($token)->assertStatus(401);
        $this->present($this->assertion())->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
    }

    public function test_the_request_may_name_the_endpoint_but_not_another(): void
    {
        $this->present($this->assertion(), ['resource' => 'https://other.example.test/mcp/x'])->assertStatus(400)->assertJsonPath('error', 'invalid_target');
        $this->present($this->assertion(['resource' => 'https://other.example.test/mcp/x']))->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
        $this->present($this->assertion(['resource' => [$this->resource(), $this->resource($this->otherOrganisation)]]))->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
        $this->present($this->assertion(), ['scope' => 'docs:write'])->assertStatus(400)->assertJsonPath('error', 'invalid_scope');
        $this->present($this->assertion().str_repeat('a', 16_384))->assertStatus(400)->assertJsonPath('error', 'invalid_request');

        DB::table('organisations')->where('id', $this->organisation->id)->update(['agent_access' => 'off']);
        $this->present($this->assertion())->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
    }

    public function test_a_used_assertion_is_forgotten_only_once_it_would_be_refused_anyway(): void
    {
        $replays = app(AssertionReplays::class);
        $this->assertTrue($replays->spend('https://a.example.test', 'one', time() - 60));
        $this->assertTrue($replays->spend('https://b.example.test', 'one', time() - 60), 'a jti is unique only to its issuer');
        $this->assertTrue($replays->spend('https://a.example.test', 'old', time() - 130));

        $this->assertSame(0, Artisan::call('docup:readers:maintain', ['--no-rotate' => true]));
        $this->assertStringContainsString('agent_assertions_swept=1', Artisan::output());
        $this->assertFalse($replays->spend('https://a.example.test', 'one', time() - 60), '🛑 still inside the clock skew');
    }

    public function test_tokens_are_counted_under_their_own_label(): void
    {
        $this->present($this->assertion())->assertOk();
        $this->present($this->assertion(['aud' => 'https://other.example.test']))->assertStatus(400);

        $metrics = app(Exposition::class)->render();
        $this->assertStringContainsString('docup_oauth_tokens_total{grant_type="jwt_bearer",outcome="issued"} 1', $metrics);
        $this->assertStringContainsString('docup_oauth_tokens_total{grant_type="jwt_bearer",outcome="refused"} 1', $metrics);
    }

    /** §8.24.13: "Each has its API and CLI equivalent", and all three write one setting. */
    public function test_the_page_the_api_and_the_shell_set_the_same_thing(): void
    {
        $this->trust(null);
        $id = Uuid::toText($this->idp);
        $stored = fn (): mixed => DB::table('organisations')->where('id', $this->organisation->id)->value('agent_idp_binding_id');
        $administrator = $this->member(Role::OrgAdmin);
        $base = '/o/'.$this->organisation->slug.'/agents';

        // The page.
        $this->actingAs($administrator)->get($base)->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('identity_provider.binding_id', null)
            ->where('identity_provider.active', false)
            ->where('identity_provider.choices', [['id' => $id, 'name' => 'Acme SSO', 'issuer' => self::REALM]])
            ->where('identity_provider.audience', $this->issuer())
            ->where('identity_provider.resource', $this->resource())
            ->where('identity_provider.scope', 'docs:read'));
        $this->from($base)->put($base.'/identity-provider', ['binding_id' => $id])->assertRedirect($base)->assertSessionHas('agents_status', 'identity_provider');
        $this->assertSame($this->idp, $stored());

        foreach ([Uuid::toText($this->bindingId), 'nonsense'] as $refused) {
            $this->from($base)->put($base.'/identity-provider', ['binding_id' => $refused])->assertSessionHasErrors('binding_id');
        }

        $this->from($base)->put($base.'/identity-provider', [])->assertSessionHasErrors('binding_id');
        $this->assertSame($this->idp, $stored(), 'leaving it out is not turning it off');
        $this->from($base)->put($base.'/identity-provider', ['binding_id' => null])->assertRedirect($base);
        $this->assertNull($stored());
        $this->actingAs($this->member())->put($base.'/identity-provider', ['binding_id' => $id])->assertNotFound();
        $this->assertNull($stored());

        // The API.
        $address = 'http://localhost/api/v3/organisation/agent-identity-provider';
        $token = $this->apiToken($administrator, [Capability::OrganisationView, Capability::OrganisationUpdate]);
        $this->withToken($token)->putJson($address, ['binding_id' => $id])->assertOk()->assertJsonPath('data.active', true);
        $this->withToken($token)->getJson($address)->assertOk()->assertExactJson(['data' => ['binding_id' => $id, 'active' => true, 'choices' => [['id' => $id, 'name' => 'Acme SSO', 'issuer' => self::REALM]]]]);
        $this->withToken($token)->putJson($address, ['binding_id' => Uuid::toText($this->bindingId)])->assertStatus(422);
        $this->withToken($token)->putJson($address, ['binding_id' => null])->assertOk()->assertJsonPath('data.binding_id', null);
        $reading = $this->apiToken($administrator, [Capability::OrganisationView]);

        foreach (['GET', 'PUT'] as $method) {
            $this->assertContains($this->withToken($reading)->json($method, $address, ['binding_id' => $id])->getStatusCode(), [403, 404], $method);
        }

        $this->assertNull($stored());

        // The shell.
        $as = ['organisation' => $this->organisation->slug, '--as' => $administrator->email, '--json' => true];
        $this->assertSame(0, Artisan::call('docup:agents:clients', $as + ['--identity-provider' => $id]));
        $this->assertStringContainsString('"active": true', Artisan::output());
        $this->assertSame($this->idp, $stored());
        $this->assertSame(1, Artisan::call('docup:agents:clients', $as + ['--identity-provider' => 'Acme SSO']));
        $this->assertSame(1, Artisan::call('docup:agents:clients', $as + ['--identity-provider' => Uuid::toText($this->bindingId)]));
        $this->assertSame($this->idp, $stored());
        $this->assertSame(0, Artisan::call('docup:agents:clients', $as + ['--identity-provider' => 'none']));
        $this->assertNull($stored());
    }

    /** @param  list<Capability>  $capabilities */
    private function apiToken(User $user, array $capabilities): string
    {
        app(OrganisationContext::class)->for($this->organisation->id);
        [, $plain] = app(ApiTokens::class)->mint(user: $user, organisation: $this->organisation, name: 'agents', capabilities: $capabilities);
        app(OrganisationContext::class)->forget();

        return $plain;
    }

    /**
     * @param  array<string, mixed>  $claims
     * @param  array<string, mixed>  $headers
     */
    private function assertion(array $claims = [], array $headers = []): string
    {
        return $this->provider->assertion(self::REALM, $this->issuer(), self::AGENT, $this->resource(), $claims, $headers);
    }

    /**
     * As MCP's extension shows the request: no `resource` beside the assertion.
     *
     * @param  array<string, string>  $parameters
     * @return TestResponse<Response>
     */
    private function present(string $assertion, array $parameters = []): TestResponse
    {
        return $this->form('/oauth/token', $parameters + ['grant_type' => IdentityAssertions::GRANT_TYPE, 'assertion' => $assertion, 'client_id' => self::AGENT]);
    }

    /**
     * A data provider runs before there is an organisation, so it writes these for it,
     * and minutes before the test in a long run, so it writes times as offsets.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private static function filled(array $values, self $test): array
    {
        array_walk_recursive($values, static function (mixed &$value) use ($test): void {
            $value = match (true) {
                ! is_string($value) => $value,
                preg_match('/^now([+-]\d+)$/', $value, $offset) === 1 => time() + (int) $offset[1],
                default => strtr($value, ['{issuer}' => $test->issuer(), '{resource}' => $test->resource()]),
            };
        });

        return $values;
    }

    private function trust(?string $binding): void
    {
        app(EnterpriseAuthorization::class)->configure($this->organisation, $binding, null);
    }

    private function assertRefusalAudited(string $reason, ?string $binding = null): void
    {
        $event = DB::table('audit_events')->where('organisation_id', $this->organisation->id)->where('action', 'like', 'oidc.%')->orderByDesc('id')->first();

        $this->assertNotNull($event, 'the refusal left no event');
        $this->assertSame([$reason.'.refused', $reason, $binding ?? $this->idp], [$event->action, $event->reason_code, $event->subject_id]);
        $this->assertSame('id_jag', json_decode((string) $event->payload, true)['flow'] ?? null);
    }

    private function serveRealm(string $issuer, OidcTokens $provider): void
    {
        $this->transport->json($issuer.'/.well-known/openid-configuration', [
            'issuer' => $issuer,
            'authorization_endpoint' => $issuer.'/auth',
            'token_endpoint' => $issuer.'/token',
            'jwks_uri' => $issuer.'/certs',
            'id_token_signing_alg_values_supported' => ['RS256'],
            'code_challenge_methods_supported' => ['S256'],
        ]);
        $this->transport->json($issuer.'/certs', $provider->jwks());
    }

    /** @param  array<string, string>  $config */
    private function oidcBinding(Organisation $organisation, string $name, array $config = []): string
    {
        $context = app(OrganisationContext::class);
        $context->spanAllOrganisations();
        $bindings = app(Bindings::class);
        $id = $bindings->create(
            scopeType: 'organisation', scopeId: $organisation->id, type: 'oidc', name: $name,
            config: $config + ['issuer' => self::REALM, 'client_id' => 'docup', 'provisioning' => 'create_reader'],
            secrets: ['client_secret' => 'test-only-client-secret'], organisationId: $organisation->id,
        );
        $bindings->transition($id, BindingState::Verifying);
        $bindings->probe($id);
        $bindings->recordTestLogin($id, User::factory()->create()->id);
        $bindings->transition($id, BindingState::Active);
        $context->forget();

        return $id;
    }
}
