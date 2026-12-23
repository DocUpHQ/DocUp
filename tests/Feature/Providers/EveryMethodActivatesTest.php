<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Providers;

use App\Auth\OrganisationContext;
use App\Auth\Providers\DriverRegistry;
use App\Auth\Providers\Saml\AuthnRequest;
use App\Auth\Role;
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
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\ClientCertificates;
use Tests\Support\HostileSamlResponses;
use Tests\TestCase;

/**
 * 🛑 §8.12.19 (RM-437): every sign-in method DocUp has can be taken from `draft`
 * to `active` with the commands an operator has.
 *
 * Six of the eleven could not. The state machine wants a human test login and
 * only two classes could record one, so a SAML, LDAP, client-certificate,
 * trusted-header, network or portal binding waited in `verifying` for ever. Every
 * suite passed, because each called `recordTestLogin()` itself or wrote `active`
 * to the row. So 🛑 nothing in this file does either.
 *
 * `oidc` has its own proof, in `BindingTestLoginTest`, and the three methods with
 * a credential have theirs in `CredentialTestLoginTest`.
 */
final class EveryMethodActivatesTest extends TestCase
{
    use DatabaseTransactions;

    private const string PROXY = '172.20.0.9';

    private const array PROVEN_ELSEWHERE = ['oidc', 'shared_link', 'reader_token', 'password'];

    private User $operator;

    private string $host;

    /** What the last command printed. Reading Artisan's own copy empties it. */
    private string $output = '';

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();

        config([
            'docup.edge.trusted_proxies' => '172.20.0.0/16',
            'docup.auth.permitted_types' => DriverRegistry::types(),
            'docup.auth.asserted_identity.subject_header' => 'X-Auth-Request-User',
            'docup.auth.asserted_identity.secret_header' => 'X-DocUp-Assertion',
            'docup.auth.client_certificate.header' => 'X-Client-Cert',
            'docup.auth.client_certificate.format' => 'escaped_pem',
            'docup.auth.client_certificate.verdict_header' => 'X-Client-Verify',
            'docup.auth.client_certificate.verdict_success' => 'SUCCESS',
        ]);

        $context = app(OrganisationContext::class);
        $context->spanAllOrganisations();
        $this->operator = User::factory()->create();
        DB::table('role_assignments')->insert([
            'id' => Uuid::v7(), 'organisation_id' => null, 'subject_type' => 'user', 'subject_id' => $this->operator->id,
            'scope_type' => 'installation', 'scope_id' => null, 'role' => Role::InstallationOwner->value, 'source' => 'manual',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $organisation = Organisation::query()->create(['name' => 'Every Co', 'slug' => 'every-'.bin2hex(random_bytes(4))]);
        $context->for($organisation->id);
        $project = Project::query()->create(['slug' => 'every-'.bin2hex(random_bytes(3)), 'name' => 'Every', 'visibility' => 'members']);

        $this->host = $project->slug.'.docs.example.test';
        $domain = Uuid::v7();
        DB::table('domains')->insert([
            'id' => $domain, 'organisation_id' => $organisation->id, 'host' => $this->host, 'kind' => 'custom', 'state' => 'active',
            'verified_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('domain_mounts')->insert([
            'id' => Uuid::v7(), 'organisation_id' => $organisation->id, 'domain_id' => $domain, 'project_id' => $project->id, 'path_prefix' => '',
            'mode' => 'canonical', 'mount_exposure' => 'inherit', 'position' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $context->forget();
    }

    protected function tearDown(): void
    {
        app(OrganisationContext::class)->forget();

        parent::tearDown();
    }

    /** 🛑 A driver added later is on one of the two lists, or this fails. */
    public function test_every_registered_method_is_proven_somewhere(): void
    {
        $here = ['saml', 'ldap', 'mtls', 'header_trust', 'ip_allowlist', 'portal_session', 'public'];

        $this->assertEqualsCanonicalizing(DriverRegistry::types(), [...$here, ...self::PROVEN_ELSEWHERE]);
    }

    /** @return array<string, array{0: string, 1: list<string>, 2: array<string, string>, 3: array<string, string>}> */
    public static function settledAtOnce(): array
    {
        return [
            'an IP allowlist, with an address it lets in' => ['ip_allowlist', ['ranges=["192.0.2.0/24"]'], ['--address' => '192.0.2.7'], ['--address' => '198.51.100.7']],
            'a DocUp account' => ['portal_session', [], [], []],
            'everybody' => ['public', [], [], []],
        ];
    }

    /**
     * @param  list<string>  $config
     * @param  array<string, string>  $right
     * @param  array<string, string>  $wrong
     */
    #[DataProvider('settledAtOnce')]
    public function test_a_method_checked_at_once_becomes_active(string $type, array $config, array $right, array $wrong): void
    {
        $binding = $this->verifying($type, $config);
        $this->assertSame(1, $this->auth('transition', ['binding' => $binding, 'state' => 'active']), 'not before a test login');

        if ($wrong !== []) {
            $this->assertSame(1, $this->tryIt($binding, $wrong));
            $this->assertStringContainsString('binding.test_login_failed', $this->output);
        }

        $this->assertSame(0, $this->tryIt($binding, $right), $this->output);
        $this->assertBecomesActive($binding);
    }

    /** RM-809: no guide named the setting an allowlist needs, so nobody could make one from the guide. */
    public function test_the_allowlist_in_the_guide_works_as_printed(): void
    {
        $guide = (string) file_get_contents(base_path('docs/operator/docs/providers.md'));
        $this->assertSame(1, preg_match('/ip_allowlist "[^"]+"[^\']+\'(ranges=[^\']+)\'/', $guide, $config));
        $this->assertSame(1, preg_match('/--address=([0-9.]+)/', $guide, $address));

        $binding = $this->verifying('ip_allowlist', [$config[1] ?? '']);
        $this->assertSame(0, $this->tryIt($binding, ['--address' => $address[1] ?? '']), $this->output);
        $this->assertBecomesActive($binding);
    }

    /** The provider's own answer, at the one address a reader's comes to. */
    public function test_a_saml_method_becomes_active(): void
    {
        $idp = new HostileSamlResponses;
        $binding = $this->verifying('saml', [
            'idp_entity_id='.HostileSamlResponses::ISSUER,
            'sso_url=https://idp.example.test/realms/acme/protocol/saml',
            'certificate='.$idp->certificateBody(),
        ]);

        // RM-809: what to compare with the provider's own settings, as saml.md says.
        $this->auth('probe', ['binding' => $binding]);
        $this->assertStringContainsString('ACS URL: '.AuthnRequest::acsUrl(), $this->output);
        $this->assertStringContainsString('Entity ID: '.AuthnRequest::entityId(), $this->output);

        // 🛑 A response that fails any of a reader's checks proves nothing.
        [$relayState, $requestId] = $this->samlRequest($binding);
        $this->assertStringContainsString('binding-test-login-failed', $this->acs($idp->wrong_audience($requestId), $relayState));
        $this->assertNull($this->verifiedBy($binding));

        [$relayState, $requestId] = $this->samlRequest($binding);
        $this->assertStringContainsString('binding-test-login-passed', $this->acs($idp->valid($requestId), $relayState));
        $this->assertStringContainsString('binding-test-login-failed', $this->acs($idp->valid($requestId), $relayState), 'an answer is used once');

        $this->assertSame(0, DB::table('reader_identities')->where('binding_id', Uuid::toBytes($binding))->count(), 'a test makes no reader');
        $this->assertBecomesActive($binding);
    }

    /** @return array<string, array{0: string, 1: list<string>, 2: array<string, string>}> */
    public static function settledAtTheEdge(): array
    {
        return [
            'a header a trusted proxy adds' => ['header_trust', ['subject_format=email'], ['X-Auth-Request-User' => 'dana@example.test', 'X-DocUp-Assertion' => 'the-proxys-own-secret']],
            'a client certificate' => ['mtls', ['issuer_dn='.ClientCertificates::ISSUER_DN, 'subject_attribute=common_name'], ['X-Client-Verify' => 'SUCCESS']],
        ];
    }

    /**
     * 🛑 A real request to a documentation address, decided by the driver: the
     * same link opened without the proxy, or without the certificate, does not pass.
     *
     * @param  list<string>  $config
     * @param  array<string, string>  $headers
     */
    #[DataProvider('settledAtTheEdge')]
    public function test_a_method_only_the_edge_can_vouch_for_becomes_active(string $type, array $config, array $headers): void
    {
        $binding = $this->verifying($type, $config, secret: $type === 'header_trust' ? 'the-proxys-own-secret' : null);
        $headers += $type === 'mtls' ? ['X-Client-Cert' => ClientCertificates::asEscapedPem(ClientCertificates::leaf())] : [];

        $this->assertSame(0, $this->tryIt($binding, ['--host' => $this->host, '--json' => true]), $this->output);
        $url = (string) (json_decode($this->output, true)['url'] ?? '');
        $this->assertStringStartsWith('https://'.$this->host.'/_/auth/test-login?token=', $url);

        $this->assertSame(403, $this->open($url, $headers, from: '203.0.113.9')->getStatusCode(), '🛑 the same headers, not through the proxy');
        $this->assertSame(403, $this->open($url, [], from: self::PROXY)->getStatusCode(), 'through the proxy, with nothing vouched for');
        $this->assertNull($this->verifiedBy($binding));

        $passed = $this->open($url, $headers, from: self::PROXY);
        $this->assertSame(200, $passed->getStatusCode());
        $this->assertSame([], $passed->headers->getCookies(), '🛑 it signs nobody in');
        $this->assertSame(404, $this->open($url, $headers, from: self::PROXY)->getStatusCode(), 'the link works once');
        $this->assertSame(404, $this->open('https://'.$this->host.'/_/auth/test-login?token=docup_test_login_x', $headers, from: self::PROXY)->getStatusCode());

        $this->assertBecomesActive($binding);
    }

    public function test_a_link_for_a_host_that_is_not_live_is_refused(): void
    {
        $binding = $this->verifying('header_trust', ['subject_format=email'], secret: 'the-proxys-own-secret');

        $this->assertSame(1, $this->tryIt($binding, ['--host' => 'nowhere.example.test']));
        $this->assertStringContainsString('binding.test_login_unavailable', $this->output);
    }

    /**
     * The directory decides, and its reason is the operator's to read. One that
     * accepts is proven in `LdapDirectoryTest`, against a real directory.
     */
    public function test_a_directory_that_does_not_answer_proves_nothing(): void
    {
        $binding = $this->directory('ldaps://127.0.0.1:1');
        DB::table('auth_provider_bindings')->where('id', Uuid::toBytes($binding))->update(['probe' => json_encode(['passed' => true])]);

        $pending = $this->artisan('docup:auth:test-login', ['binding' => $binding, '--as' => $this->operator->email, '--username' => 'dana', '--password' => true]);
        $this->assertInstanceOf(PendingCommand::class, $pending);
        $pending->expectsQuestion('password', 'dana-password-for-tests-only')->expectsOutputToContain('binding.test_login_failed')->assertFailed()->run();

        $this->assertNull($this->verifiedBy($binding));
    }

    // ------------------------------------------------------------- the operator

    /** @param  list<string>  $config */
    private function verifying(string $type, array $config, ?string $secret = null): string
    {
        $arguments = ['project' => 'installation', 'type' => $type, 'name' => 'a '.$type, '--scope' => 'installation', '--config' => $config];

        if ($secret === null) {
            $this->assertSame(0, $this->auth('create', $arguments), $this->output);
        } else {
            $pending = $this->artisan('docup:auth:create', $arguments + ['--secret' => ['assertion_secret']]);
            $this->assertInstanceOf(PendingCommand::class, $pending);
            $pending->expectsQuestion('assertion_secret', $secret)->assertSuccessful()->run();
        }

        $binding = Uuid::toText((string) DB::table('auth_provider_bindings')->where('name', 'a '.$type)->value('id'));
        $this->assertSame(0, $this->auth('transition', ['binding' => $binding, 'state' => 'verifying']), $this->output);

        if ($type !== 'ldap') {
            $this->assertSame(0, $this->auth('probe', ['binding' => $binding, '--check' => true]), $this->output);
        }

        return $binding;
    }

    private function directory(string $uri): string
    {
        $pending = $this->artisan('docup:auth:create', [
            'project' => 'installation', 'type' => 'ldap', 'name' => 'a ldap', '--scope' => 'installation', '--secret' => ['bind_password'],
            '--config' => [
                'uri='.$uri, 'base_dn=dc=docup,dc=test', 'user_filter=(&(objectClass=inetOrgPerson)(uid={username}))',
                'bind_dn=cn=svc-docup,dc=docup,dc=test', 'subject_attribute=uid', 'provisioning=create_reader',
            ],
        ]);
        $this->assertInstanceOf(PendingCommand::class, $pending);
        $pending->expectsQuestion('bind_password', 'svc-password-for-tests-only')->assertSuccessful()->run();

        $binding = Uuid::toText((string) DB::table('auth_provider_bindings')->where('name', 'a ldap')->value('id'));
        $this->assertSame(0, $this->auth('transition', ['binding' => $binding, 'state' => 'verifying']));

        return $binding;
    }

    /** @param  array<string, mixed>  $arguments */
    private function auth(string $command, array $arguments): int
    {
        $exit = Artisan::call('docup:auth:'.$command, $arguments);
        $this->output = Artisan::output();

        return $exit;
    }

    /** @param  array<string, string|bool>  $options */
    private function tryIt(string $binding, array $options): int
    {
        return $this->auth('test-login', ['binding' => $binding, '--as' => $this->operator->email] + $options);
    }

    private function verifiedBy(string $binding): ?string
    {
        $id = DB::table('auth_provider_bindings')->where('id', Uuid::toBytes($binding))->value('verified_by');

        return is_string($id) ? $id : null;
    }

    private function assertBecomesActive(string $binding): void
    {
        $this->assertSame($this->operator->id, $this->verifiedBy($binding), 'the test login is in the operator\'s name');
        $this->assertSame(0, $this->auth('transition', ['binding' => $binding, 'state' => 'active']), $this->output);
        $this->assertSame('active', DB::table('auth_provider_bindings')->where('id', Uuid::toBytes($binding))->value('state'));
    }

    /** @return array{0: string, 1: string} the relay state sent, and the request's id */
    private function samlRequest(string $binding): array
    {
        $this->assertSame(0, $this->tryIt($binding, ['--json' => true]), $this->output);
        parse_str((string) parse_url((string) (json_decode($this->output, true)['url'] ?? ''), PHP_URL_QUERY), $sent);
        $this->assertIsString($sent['RelayState'] ?? null);
        $this->assertIsString($sent['SAMLRequest'] ?? null);
        $this->assertSame(1, preg_match('/\bID="([^"]+)"/', (string) gzinflate((string) base64_decode($sent['SAMLRequest'], true)), $id));

        return [$sent['RelayState'], $id[1] ?? ''];
    }

    private function acs(string $xml, string $relayState): string
    {
        $dashboard = config('docup.origins.app');

        return (string) $this->app->handle(Request::create(
            'https://'.(is_string($dashboard) && $dashboard !== '' ? $dashboard : 'docup.localhost').'/_/auth/saml/acs',
            'POST',
            ['SAMLResponse' => base64_encode($xml), 'RelayState' => $relayState],
            server: ['REMOTE_ADDR' => '127.0.0.1'],
        ))->headers->get('Location');
    }

    /**
     * @param  array<string, string>  $headers
     * @return TestResponse<Response>
     */
    private function open(string $url, array $headers, string $from): TestResponse
    {
        $request = Request::create($url, 'GET', server: ['REMOTE_ADDR' => $from]);

        foreach ($headers as $name => $value) {
            $request->headers->set($name, $value);
        }

        return TestResponse::fromBaseResponse($this->app->handle($request));
    }
}
