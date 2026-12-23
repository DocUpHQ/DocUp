<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Oidc;

use App\Auth\ApiTokens;
use App\Auth\Capability;
use App\Auth\OrganisationContext;
use App\Auth\Providers\BindingRefused;
use App\Auth\Providers\Bindings;
use App\Auth\Providers\BindingState;
use App\Auth\Providers\Oidc\OidcTestLogin;
use App\Auth\Role;
use App\Auth\SessionStamps;
use App\Egress\DnsResolver;
use App\Egress\Transport;
use App\Http\Controllers\Readers\OidcCallbackController;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\PendingCommand;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\FakeDnsResolver;
use Tests\Support\FakeTransport;
use Tests\Support\OidcTokens;
use Tests\TestCase;

/**
 * 🛑 §8.12.19's human test login for an OIDC binding (RM-2 C-01).
 *
 * `verifying → active` needs a passed probe **and** a human test login, and
 * once nothing could record the second. These tests drive the
 * flow end to end against a stubbed provider — the same discovery, token
 * endpoint and ID-token verification a reader's sign-in faces — and prove
 * where it ends: a recorded verification, and no reader identity or session.
 *
 * CI's Keycloak job proves the same flow against a real provider
 * (`deploy/verify-oidc.sh`).
 *
 * It drives {@see OidcCallbackController} through its route and names it here,
 * because `mutation-scope.php` finds a changed class's tests by name
 * (§9.4). Without the name, a change to the controller would not run this
 * file under the mutation gate.
 */
final class BindingTestLoginTest extends TestCase
{
    use DatabaseTransactions;

    private const string ISSUER = 'https://acme.idp.example.test/realms/acme';

    private OrganisationContext $context;

    private Organisation $organisation;

    private Project $project;

    private User $operator;

    private FakeTransport $transport;

    private OidcTokens $provider;

    private string $bindingId;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();

        $this->context = app(OrganisationContext::class);
        $this->context->spanAllOrganisations();

        $this->organisation = Organisation::query()->create([
            'name' => 'Test Login Co',
            'slug' => 'tlogin-'.bin2hex(random_bytes(4)),
        ]);

        $this->operator = User::query()->create([
            'name' => 'Operator',
            'email' => 'tlogin-'.bin2hex(random_bytes(4)).'@example.test',
            'password' => 'x',
        ]);

        DB::table('role_assignments')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => null,
            'subject_type' => 'user',
            'subject_id' => $this->operator->id,
            'scope_type' => 'installation',
            'scope_id' => null,
            'role' => Role::InstallationOwner->value,
            'source' => 'manual',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->transport = new FakeTransport;
        $this->app->instance(Transport::class, $this->transport);
        $this->app->instance(DnsResolver::class, (new FakeDnsResolver)
            ->stable('acme.idp.example.test', ['93.184.216.34']));

        $this->provider = new OidcTokens(kid: 'acme-key');
        $this->transport->json(self::ISSUER.'/.well-known/openid-configuration', [
            'issuer' => self::ISSUER,
            'authorization_endpoint' => self::ISSUER.'/protocol/openid-connect/auth',
            'token_endpoint' => self::ISSUER.'/protocol/openid-connect/token',
            'jwks_uri' => self::ISSUER.'/protocol/openid-connect/certs',
            'id_token_signing_alg_values_supported' => ['RS256'],
            'code_challenge_methods_supported' => ['S256'],
        ]);
        $this->transport->json(self::ISSUER.'/protocol/openid-connect/certs', $this->provider->jwks());

        $this->context->for($this->organisation->id);

        $this->project = Project::query()->create([
            'slug' => 'tlogin-'.bin2hex(random_bytes(3)),
            'name' => 'Test Login',
            'visibility' => 'public',
        ]);

        $bindings = app(Bindings::class);
        $this->bindingId = $bindings->create(
            scopeType: 'project',
            scopeId: $this->project->id,
            type: 'oidc',
            name: 'acme realm',
            config: [
                'issuer' => self::ISSUER,
                'client_id' => 'client-acme',
                'provisioning' => 'create_reader',
            ],
            secrets: ['client_secret' => 'secret-for-acme'],
            organisationId: $this->organisation->id,
        );
        $bindings->transition($this->bindingId, BindingState::Verifying);
        $bindings->probe($this->bindingId);

        $this->context->forget();
    }

    protected function tearDown(): void
    {
        $this->context->forget();

        parent::tearDown();
    }

    /**
     * 🛑 The whole requirement: without a test login `active` is refused;
     * after one it is permitted, the operator is recorded as the verifier,
     * and signing in to test the binding provisioned no reader.
     */
    public function test_a_test_login_records_the_operator_and_unlocks_activation(): void
    {
        $this->assertActivationRefused();

        $started = $this->begin();
        $this->stubTokenEndpoint($this->provider->idToken(self::ISSUER, 'client-acme', $started['nonce']));

        $this->assertSame('binding-test-login-passed', $this->land($started['state']));

        $row = DB::table('auth_provider_bindings')->where('id', $this->bindingId)->first(['verified_by', 'verified_at']);
        $this->assertNotNull($row);
        $this->assertSame($this->operator->id, $row->verified_by);
        $this->assertNotNull($row->verified_at);

        $this->assertSame(
            0,
            DB::table('reader_identities')->where('binding_id', $this->bindingId)->count(),
            '🛑 a test login must not provision a reader identity',
        );
        $this->assertTrue(
            DB::table('audit_events')
                ->where('action', 'authz.binding.test_login')
                ->where('organisation_id', $this->organisation->id)
                ->exists(),
            'the verification belongs on the organisation\'s own audit chain',
        );

        $this->context->acrossAllOrganisations(
            fn () => app(Bindings::class)->transition($this->bindingId, BindingState::Active),
        );
        $this->assertSame(
            'active',
            DB::table('auth_provider_bindings')->where('id', $this->bindingId)->value('state'),
        );
    }

    /** 🛑 §8.12.18: the state is single-use, for a test login as for a reader. */
    public function test_a_test_login_completes_once(): void
    {
        $started = $this->begin();
        $this->stubTokenEndpoint($this->provider->idToken(self::ISSUER, 'client-acme', $started['nonce']));

        $this->assertSame('binding-test-login-passed', $this->land($started['state']));

        DB::table('auth_provider_bindings')->where('id', $this->bindingId)->update(['verified_by' => null, 'verified_at' => null]);

        $this->assertSame('binding-test-login-failed', $this->land($started['state']));
        $this->assertNull(DB::table('auth_provider_bindings')->where('id', $this->bindingId)->value('verified_at'));
    }

    /** 🛑 A token that answers another request is not a test login of this one. */
    public function test_a_token_for_another_nonce_verifies_nothing(): void
    {
        $started = $this->begin();
        $this->stubTokenEndpoint($this->provider->idToken(self::ISSUER, 'client-acme', 'a-nonce-nobody-asked-for'));

        $this->assertSame('binding-test-login-failed', $this->land($started['state']));
        $this->assertNull(DB::table('auth_provider_bindings')->where('id', $this->bindingId)->value('verified_at'));
        $this->assertActivationRefused();
    }

    /** A draft has not been probed; a test login proves a binding in `verifying` only. */
    public function test_a_binding_outside_verifying_cannot_be_test_logged_in(): void
    {
        $this->context->acrossAllOrganisations(
            fn () => app(Bindings::class)->transition($this->bindingId, BindingState::Draft),
        );

        $this->expectException(BindingRefused::class);

        $this->context->acrossAllOrganisations(
            fn () => app(OidcTestLogin::class)->begin($this->bindingId, $this->operator),
        );
    }

    /**
     * Over the API: the token starts it and answers the provider URL; the
     * person who opens it finishes it on the shared callback.
     */
    public function test_the_api_starts_a_test_login_that_a_person_finishes(): void
    {
        $this->context->for($this->organisation->id);
        [, $token] = app(ApiTokens::class)->mint(
            user: $this->operator,
            organisation: $this->organisation,
            name: 'tlogin',
            capabilities: [Capability::OrganisationView, Capability::ProjectView, Capability::ProjectVisibilityUpdate],
        );
        $this->context->forget();

        $started = $this->withToken((string) $token)
            ->postJson('/api/v3/projects/'.$this->project->uuid.'/bindings/'.Uuid::toText($this->bindingId).'/test-login')
            ->assertCreated()
            ->assertJsonPath('data.state', 'verifying');

        $url = (string) $started->json('test_login.url');
        $this->assertStringStartsWith(self::ISSUER.'/protocol/openid-connect/auth?', $url);

        $sent = self::queryOf($url);
        $this->assertSame('S256', $sent['code_challenge_method'] ?? null, '🛑 §8.12.18: PKCE, as a reader gets');
        $this->stubTokenEndpoint($this->provider->idToken(self::ISSUER, 'client-acme', $sent['nonce'] ?? ''));

        $this->assertSame('binding-test-login-passed', $this->land($sent['state'] ?? ''));
        $this->assertSame(
            $this->operator->id,
            DB::table('auth_provider_bindings')->where('id', $this->bindingId)->value('verified_by'),
        );
    }

    /** The CLI starts it the same way; the person who opens the URL finishes it. */
    public function test_the_cli_starts_a_test_login_that_a_person_finishes(): void
    {
        $this->assertSame(0, Artisan::call('docup:auth:test-login', [
            'binding' => Uuid::toText($this->bindingId),
            '--as' => $this->operator->email,
            '--json' => true,
        ]));
        $started = json_decode(Artisan::output(), true);
        $this->assertIsArray($started);

        $sent = self::queryOf((string) ($started['url'] ?? ''));
        $this->stubTokenEndpoint($this->provider->idToken(self::ISSUER, 'client-acme', $sent['nonce'] ?? ''));

        $this->assertSame('binding-test-login-passed', $this->land($sent['state'] ?? ''));

        $this->command('docup:auth:transition', ['binding' => Uuid::toText($this->bindingId), 'state' => 'active'])
            ->assertSuccessful();
        $this->assertSame('active', DB::table('auth_provider_bindings')->where('id', $this->bindingId)->value('state'));
    }

    /**
     * The dashboard's button: the operator is sent to the provider and, once
     * signed in, brought back to the Access screen they started from.
     */
    public function test_the_dashboard_starts_a_test_login_and_returns_to_the_access_screen(): void
    {
        $access = '/o/'.$this->organisation->slug.'/projects/'.$this->project->slug.'/access';

        $started = $this->actingAs($this->operator)
            ->withSession(SessionStamps::fresh())
            ->post($access.'/bindings/'.Uuid::toText($this->bindingId).'/test-login');

        $location = (string) $started->headers->get('Location');
        $this->assertStringStartsWith(self::ISSUER.'/protocol/openid-connect/auth?', $location);

        $sent = self::queryOf($location);
        $this->stubTokenEndpoint($this->provider->idToken(self::ISSUER, 'client-acme', $sent['nonce'] ?? ''));

        $back = $this->visit('/_/auth/oidc/callback/'.Uuid::toText($this->bindingId), ['code' => 'the-code', 'state' => $sent['state'] ?? '']);
        $this->assertSame($access.'?status=binding-test-login-passed', $back->headers->get('Location'));
        $this->assertSame($this->operator->id, DB::table('auth_provider_bindings')->where('id', $this->bindingId)->value('verified_by'));
    }

    /**
     * RM-705: a failed test login lands back on the project's Access page,
     * as a passed one does. The return path came out of the exchange that
     * failed, so a failure always went to the dashboard instead.
     */
    public function test_a_failed_test_login_returns_to_the_access_page(): void
    {
        $access = '/o/'.$this->organisation->slug.'/projects/'.$this->project->slug.'/access';

        $started = $this->actingAs($this->operator)
            ->withSession(SessionStamps::fresh())
            ->post($access.'/bindings/'.Uuid::toText($this->bindingId).'/test-login');
        $sent = self::queryOf((string) $started->headers->get('Location'));
        $this->stubTokenEndpoint($this->provider->idToken(self::ISSUER, 'client-acme', 'a-nonce-nobody-asked-for'));

        $back = $this->visit('/_/auth/oidc/callback/'.Uuid::toText($this->bindingId), ['code' => 'the-code', 'state' => $sent['state'] ?? '']);

        $this->assertSame($access.'?status=binding-test-login-failed', $back->headers->get('Location'));
    }

    /** 🛑 A test login faces the same check a reader does: a code from elsewhere is sent to nobody (RM-439). */
    public function test_an_answer_at_another_address_is_not_a_test_login(): void
    {
        $started = $this->begin();

        $landed = $this->visit('/_/auth/oidc/callback', ['code' => 'the-code', 'state' => $started['state']]);

        $this->assertStringContainsString('binding-test-login-failed', (string) $landed->headers->get('Location'));
        $this->assertSame(0, $this->transport->callsFor(self::ISSUER.'/protocol/openid-connect/token'));
    }

    /**
     * §8.12.3's one provider for the whole installation belongs to no
     * organisation, and its test login failed for that alone (RM-437).
     */
    public function test_a_provider_for_the_whole_installation_can_be_tested(): void
    {
        DB::table('auth_provider_bindings')->where('id', $this->bindingId)->update(['organisation_id' => null, 'scope_type' => 'installation', 'scope_id' => null]);

        $started = $this->begin();
        $this->stubTokenEndpoint($this->provider->idToken(self::ISSUER, 'client-acme', $started['nonce']));

        $this->assertSame('binding-test-login-passed', $this->land($started['state']));
    }

    /** An allowlist is tested with an address it should let in: the caller's own, or one they name (RM-437). */
    public function test_the_api_tests_an_allowlist_with_an_address(): void
    {
        $this->context->for($this->organisation->id);
        $bindings = app(Bindings::class);
        $allowlist = $bindings->create(
            scopeType: 'project',
            scopeId: $this->project->id,
            type: 'ip_allowlist',
            name: 'the office',
            config: ['ranges' => ['192.0.2.0/24']],
            organisationId: $this->organisation->id,
        );
        $bindings->transition($allowlist, BindingState::Verifying);
        [, $token] = app(ApiTokens::class)->mint(
            user: $this->operator,
            organisation: $this->organisation,
            name: 'tlogin',
            capabilities: [Capability::OrganisationView, Capability::ProjectView, Capability::ProjectVisibilityUpdate],
        );
        $this->context->forget();
        $url = '/api/v3/projects/'.$this->project->uuid.'/bindings/'.Uuid::toText($allowlist).'/test-login';

        $this->withToken((string) $token)->postJson($url)->assertStatus(422)->assertJsonPath('error', 'binding.test_login_failed');
        $this->withToken((string) $token)->postJson($url, ['address' => 'the office'])->assertStatus(422);
        $this->withToken((string) $token)->postJson($url, ['address' => '192.0.2.9'])->assertCreated()->assertJsonPath('test_login.completed', true);
    }

    /** @return array{state: string, nonce: string} */
    private function begin(): array
    {
        $started = $this->context->acrossAllOrganisations(
            fn (): array => app(OidcTestLogin::class)->begin($this->bindingId, $this->operator),
        );

        $sent = self::queryOf($started['url']);

        return ['state' => $sent['state'] ?? '', 'nonce' => $sent['nonce'] ?? ''];
    }

    /** The status the shared callback redirected to the dashboard with. */
    private function land(string $state): string
    {
        $response = $this->visit('/_/auth/oidc/callback/'.Uuid::toText($this->bindingId), ['code' => 'the-code', 'state' => $state]);
        $this->assertSame(302, $response->getStatusCode());

        return self::queryOf((string) $response->headers->get('Location'))['status'] ?? '';
    }

    private function assertActivationRefused(): void
    {
        try {
            $this->context->acrossAllOrganisations(
                fn () => app(Bindings::class)->transition($this->bindingId, BindingState::Active),
            );
            $this->fail('🛑 §8.12.19: verifying → active without a test login must be refused');
        } catch (BindingRefused) {
            $this->assertSame(
                'verifying',
                DB::table('auth_provider_bindings')->where('id', $this->bindingId)->value('state'),
            );
        }
    }

    private function stubTokenEndpoint(string $idToken): void
    {
        $this->transport->json(self::ISSUER.'/protocol/openid-connect/token', [
            'access_token' => 'test-access-token',
            'token_type' => 'Bearer',
            'id_token' => $idToken,
        ]);
    }

    /**
     * @param  array<string, string>  $query
     * @return TestResponse<Response>
     */
    private function visit(string $path, array $query): TestResponse
    {
        $host = config('docup.origins.app');
        $host = is_string($host) && $host !== '' ? $host : 'docup.localhost';

        $request = Request::create(
            'https://'.$host.$path.'?'.http_build_query($query),
            'GET',
            [],
            [],
            [],
            ['REMOTE_ADDR' => '127.0.0.1'],
        );

        return TestResponse::fromBaseResponse($this->app->handle($request));
    }

    /** @return array<string, string> */
    private static function queryOf(string $url): array
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $parsed);

        $out = [];

        foreach ($parsed as $name => $value) {
            if (is_string($value)) {
                $out[(string) $name] = $value;
            }
        }

        return $out;
    }

    /**
     * `$this->artisan()`, narrowed: it answers an int only when output mocking
     * is off, which it never is here.
     *
     * @param  array<string, mixed>  $parameters
     */
    private function command(string $name, array $parameters = []): PendingCommand
    {
        $pending = $this->artisan($name, $parameters);
        $this->assertInstanceOf(PendingCommand::class, $pending);

        return $pending;
    }
}
