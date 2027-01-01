<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Providers;

use App\Access\AccessLeaf;
use App\Access\ReaderPolicies;
use App\Artifacts\Publisher;
use App\Auth\OrganisationContext;
use App\Auth\Providers\Bindings;
use App\Auth\Providers\BindingState;
use App\Auth\Providers\Oidc\OidcRejection;
use App\Auth\Providers\ReaderCredentials;
use App\Auth\Providers\Saml\SamlRejection;
use App\Egress\DnsResolver;
use App\Egress\Transport;
use App\Http\Controllers\Readers\AuthStartController;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Models\ReaderIdentity;
use App\Models\User;
use App\Readers\ReaderSso;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\ArchiveWriter;
use Tests\Support\FakeDnsResolver;
use Tests\Support\FakeTransport;
use Tests\Support\HostileSamlResponses;
use Tests\Support\OidcTokens;
use Tests\TestCase;

/**
 * 🛑 §17's Phase 25 exit criterion, in full.
 *
 * > "Five projects on one installation — public, password, OIDC, SAML,
 * > token-only — demonstrated in one browser session."
 *
 * `TwoRealmLoginTest` proved two OIDC realms coexist. This is the harder
 * version of the same claim: five projects, five **different** driver types,
 * one installation, one jar.
 *
 * ## 🛑 Why the negative assertions are the test
 *
 * Five projects each admitting their own reader would pass with an
 * `EffectiveAccess` that said yes to everybody. What makes this criterion worth
 * requiring is that each credential reaches **exactly one** project: the OIDC
 * reader's session does not open the SAML project, the reader token does not
 * open the password project, and none of them is needed for the public one.
 *
 * Two independent mechanisms produce that, and the test does not distinguish
 * them because an operator does not care which held:
 *
 * 1. §8.12.10's session is **per origin** — every reader cookie is `__Host-`
 *    prefixed with no `Domain` (§12.4), so a browser physically cannot send
 *    one host's session to another.
 * 2. §8.12.7's rules name a **binding**, so a reader vouched for by one
 *    provider does not satisfy a rule naming a different one even on the same
 *    origin.
 *
 * ## 🛑 What "one browser session" means here
 *
 * One jar, holding several origins' cookies side by side — which is what a
 * browser has. A jar that shared cookies across hosts would be modelling
 * something no browser does, and `TwoRealmLoginTest` records what happened when
 * an earlier version tried it: the cross-talk assertion failed against a
 * product that was behaving correctly.
 *
 * It drives {@see AuthStartController} through `/_/auth/start` for every
 * provider and names it here, so a change to the controller runs this file in
 * §9.4's mutation gate.
 */
final class FiveProviderSessionTest extends TestCase
{
    use DatabaseTransactions;

    private OrganisationContext $context;

    private Organisation $organisation;

    private User $operator;

    private FakeTransport $transport;

    private HostileSamlResponses $idp;

    private OidcTokens $oidcProvider;

    private string $fixtures;

    private string $oidcIssuer;

    /**
     * The five projects, keyed by the driver that guards each.
     *
     * @var array<string, array{project: Project, host: string, binding: ?string, type: ?string}>
     */
    private array $sites = [];

    /** The reader token for the `reader_token` project. */
    private string $readerToken = '';

    /** @var array<string, array<string, string>> per-origin, as a browser is */
    private array $cookies = [];

    private const string PASSWORD = 'correct horse battery staple';

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('artifacts');
        Cache::flush();

        $this->fixtures = sys_get_temp_dir().'/docup-fiveprov-'.getmypid();

        if (! is_dir($this->fixtures)) {
            mkdir($this->fixtures, 0o755, true);
        }

        $this->idp = new HostileSamlResponses;
        $this->oidcProvider = new OidcTokens(kid: 'five-key');
        $this->oidcIssuer = 'https://five.idp.example.test/realms/five';

        $this->context = app(OrganisationContext::class);
        $this->context->spanAllOrganisations();

        $this->organisation = Organisation::query()->create([
            'name' => 'Five Provider Co',
            'slug' => 'five-'.bin2hex(random_bytes(4)),
        ]);

        $this->context->for($this->organisation->id);

        $this->operator = User::query()->create([
            'name' => 'Operator',
            'email' => 'five-'.bin2hex(random_bytes(4)).'@example.test',
            'password' => 'x',
        ]);

        /*
         * 🛑 The real `HardenedEgressClient` with only the transport and the
         * resolver swapped, as `TwoRealmLoginTest` does: §8.3.9's scheme
         * allowlist, resolve-then-pin, port policy and redirect refusal all
         * still run. The SAML project needs none of this — its trust anchor is
         * a configured certificate, so there is nothing to fetch — which is
         * itself one of the differences this test exercises.
         */
        $this->transport = new FakeTransport;

        $this->transport->json($this->oidcIssuer.'/.well-known/openid-configuration', [
            'issuer' => $this->oidcIssuer,
            'authorization_endpoint' => $this->oidcIssuer.'/protocol/openid-connect/auth',
            'token_endpoint' => $this->oidcIssuer.'/protocol/openid-connect/token',
            'jwks_uri' => $this->oidcIssuer.'/protocol/openid-connect/certs',
            'id_token_signing_alg_values_supported' => ['RS256'],
            'code_challenge_methods_supported' => ['S256'],
        ]);

        $this->transport->json(
            $this->oidcIssuer.'/protocol/openid-connect/certs',
            $this->oidcProvider->jwks(),
        );

        $this->app->instance(Transport::class, $this->transport);
        $this->app->instance(DnsResolver::class, (new FakeDnsResolver)
            ->stable('five.idp.example.test', ['93.184.216.34']));

        $this->sites['public'] = $this->publicSite();
        $this->sites['password'] = $this->guardedSite('password', 'the client portal', [], [
            'password_hash' => Hash::make(self::PASSWORD),
        ]);
        $this->sites['oidc'] = $this->guardedSite('oidc', 'the realm', [
            'issuer' => $this->oidcIssuer,
            'client_id' => 'client-five',
            'provisioning' => 'create_reader',
        ], ['client_secret' => 'secret-for-five']);
        $this->sites['saml'] = $this->guardedSite('saml', 'the idp', [
            'idp_entity_id' => HostileSamlResponses::ISSUER,
            'sso_url' => 'https://idp.example.test/realms/acme/protocol/saml',
            'certificate' => $this->idp->certificate(),
            'provisioning' => 'create_reader',
        ]);
        $this->sites['token'] = $this->guardedSite('reader_token', 'the CI token');

        $this->readerToken = $this->issueToken(
            $this->sites['token']['project'],
            (string) $this->sites['token']['binding'],
        );

        Cache::flush();
        $this->context->forget();
    }

    protected function tearDown(): void
    {
        $this->context->forget();

        if (is_dir($this->fixtures)) {
            foreach ((array) glob($this->fixtures.'/*') as $file) {
                if (is_string($file)) {
                    @unlink($file);
                }
            }

            @rmdir($this->fixtures);
        }

        parent::tearDown();
    }

    // ------------------------------------------------- the exit criterion

    /**
     * 🛑 Five projects, five driver types, one browser session.
     *
     * Walked in order, and each step asserts the project is **shut** before the
     * credential arrives. A project that was open all along would satisfy every
     * positive assertion in this test, which is exactly the failure §8.12.23's
     * "404, never 403" default exists to make loud.
     */
    public function test_five_providers_serve_five_projects_in_one_session(): void
    {
        /*
         * 1. 🛑 **Public.** No credential, no cookie, no rule — and it serves.
         *
         * First deliberately: it is the control for everything below. If the
         * harness cannot read a project that is genuinely open, the four 404s
         * that follow prove nothing about authentication.
         */
        $this->read('public')->assertOk();

        /*
         * 2. **Password.** Shut; a wrong password on the credential page opens
         * no session; the right one, typed once, opens it (RM-818: never from
         * the address).
         */
        $this->assertNotFound($this->read('password'));
        $this->assertFalse($this->signInWithPassword('wrong'), 'a wrong password opened a session');
        $this->assertNotFound($this->read('password'));
        $this->assertTrue($this->signInWithPassword(self::PASSWORD));
        $this->read('password')->assertOk();

        /* 3. **OIDC.** Shut, then the full exchange, then open. */
        $this->assertNotFound($this->read('oidc'));
        $this->signInWithOidc('reader-at-five');
        $this->read('oidc')->assertOk();

        /* 4. **SAML.** Shut, then the full assertion flow, then open. */
        $this->assertNotFound($this->read('saml'));
        $this->signInWithSaml();
        $this->read('saml')->assertOk();

        /* 5. **Token-only.** Shut, then open with the bearer token. */
        $this->assertNotFound($this->read('token'));
        $this->read('token', bearer: $this->readerToken)->assertOk();

        /*
         * 🛑 And the state established along the way is still good. Walking
         * forwards could pass while each step quietly invalidated the last —
         * one `Cache::flush()` in the wrong place, a shared cookie name, an
         * epoch bumped installation-wide — so the two sessions are re-read
         * after everything else has happened.
         */
        $this->read('public')->assertOk();
        $this->read('oidc')->assertOk();
        $this->read('saml')->assertOk();
    }

    /**
     * 🛑 And no credential reaches a project it was not issued for.
     *
     * The half of the criterion that is not about five logins succeeding. Run as
     * its own test so a failure names the leak rather than the walkthrough.
     */
    public function test_no_credential_reaches_another_project(): void
    {
        /*
         * 🛑 The stateless credentials first, while **no** session exists.
         *
         * Asserted here rather than after the sign-ins, because a session on an
         * origin legitimately opens that origin's project — so presenting a
         * useless token alongside a valid session proves nothing about the
         * token. The claim is "this credential admits nobody anywhere else",
         * and the only place it can be made is where nothing else admits them.
         */
        $this->assertNotFound(
            $this->read('password', bearer: $this->readerToken),
            'a reader token opened a password-guarded project',
        );
        $this->assertNotFound(
            $this->read('oidc', bearer: $this->readerToken),
            'a reader token opened an IdP-guarded project',
        );
        $this->assertNotFound(
            $this->read('saml', bearer: $this->readerToken),
            'a reader token opened a SAML-guarded project',
        );

        /* And one project's password session opens no other. */
        $this->assertTrue($this->signInWithPassword(self::PASSWORD));
        $this->assertNotFound(
            $this->readCarrying('token', 'password'),
            "a password session opened a different project's version",
        );

        // Forgotten again, so the checks below start from exactly one credential.
        unset($this->cookies[$this->sites['password']['host']]);

        /*
         * 🛑 One sign-in at a time, and the leak is asserted **before** the
         * second one. Checking after both would assert nothing: once a reader
         * has signed in at both providers, both projects are legitimately open
         * — which is the whole point of "one browser session" — so the only
         * moment that can catch cross-talk is while exactly one credential
         * exists.
         */
        $this->signInWithOidc('reader-at-five');

        $this->read('oidc')->assertOk();
        $this->assertNotFound($this->read('saml'), 'the OIDC session opened the SAML project');

        $this->assertNotFound($this->read('password'), 'the OIDC session opened the password project');

        /*
         * 🛑 Those two reads carried no OIDC cookie at all, because the jar
         * sends a host only its own, as a browser does. A hostile reader is
         * not a browser and can copy the cookie to another host, so the OIDC
         * host's cookies are replayed at the other two: it is the rule
         * naming a binding, and the session being bound to its domain, that
         * must refuse them (RM-764, B61-4).
         */
        $this->assertNotFound($this->readCarrying('saml', 'oidc'), "the OIDC host's cookie opened the SAML project");
        $this->assertNotFound($this->readCarrying('password', 'oidc'), "the OIDC host's cookie opened the password project");

        /* Now the SAML reader signs in, in the same jar, and both are open. */
        $this->signInWithSaml();

        $this->read('saml')->assertOk();
        $this->read('oidc')->assertOk();

    }

    /**
     * 🛑 Each project's own rule names its own binding, and nothing wider.
     *
     * Asserted on the configuration rather than through a request, because it
     * is the premise the two tests above rest on: if two projects shared a
     * binding, their mutual refusal would be proving only the per-origin
     * session and the criterion's "five providers" would be four.
     */
    public function test_each_project_is_guarded_by_its_own_binding(): void
    {
        $bindings = [];

        foreach ($this->sites as $key => $site) {
            if ($site['binding'] === null || $site['type'] === null) {
                continue;
            }

            $this->assertNotContains(
                $site['binding'],
                $bindings,
                'the '.$key.' project shares a binding with another',
            );

            $bindings[] = $site['binding'];

            /*
             * 🛑 The stored type, read back. A fixture that *said* `saml` and
             * created `password` would make every assertion in this file pass
             * while testing four drivers.
             */
            $this->assertSame(
                $site['type'],
                (string) DB::table('auth_provider_bindings')
                    ->where('id', $site['binding'])
                    ->value('type'),
            );
        }

        $this->assertSame(
            ['password', 'oidc', 'saml', 'reader_token'],
            array_values(array_filter(array_column($this->sites, 'type'))),
            '🛑 §17: the five are public, password, OIDC, SAML and token-only',
        );

        $this->assertCount(4, $bindings, 'four guarded projects plus one public one');
    }

    /**
     * 🛑 §8.12.18 and §8.12.23 (RM-168): both protocols' starts share one
     * preamble, `ReaderSso::start()`, and each refuses with the same 404,
     * before any exchange row is written, what the server cannot vouch for.
     *
     * The protocol cases are the ones a shared preamble could get wrong. The
     * binding is the project's, so a SAML start for the OIDC-guarded project
     * finds no SAML binding and conducts no login, and the reverse.
     */
    public function test_a_start_refuses_what_it_cannot_vouch_for(): void
    {
        $oidc = $this->startQuery('oidc');
        $saml = $this->startQuery('saml');
        $before = $this->exchangeRows();

        $refused = [
            'a SAML start for the OIDC-guarded project' => ['/_/auth/saml/start', $oidc],
            'an OIDC start for the SAML-guarded project' => ['/_/auth/oidc/start', $saml],
            'a malformed challenge' => ['/_/auth/oidc/start', ['challenge' => 'too-short'] + $oidc],
            'a domain that does not exist' => ['/_/auth/saml/start', ['domain' => '0190a6b2-0000-7000-8000-000000000000'] + $saml],
            'a domain that is not an id' => ['/_/auth/oidc/start', ['domain' => $this->sites['oidc']['host']] + $oidc],
            'no domain' => ['/_/auth/oidc/start', array_diff_key($oidc, ['domain' => true])],
            'no challenge' => ['/_/auth/saml/start', array_diff_key($saml, ['challenge' => true])],
            /*
             * 🛑 §8.12.23: a value given as a list is read as no value, and
             * refused as one. It is not cast to "Array" and answered with a
             * 500.
             */
            'a domain given as a list' => ['/_/auth/oidc/start', ['domain' => [$oidc['domain'] ?? '']] + $oidc],
            'a challenge given as a list' => ['/_/auth/saml/start', ['challenge' => [$saml['challenge'] ?? '']] + $saml],
        ];

        foreach ($refused as $case => [$path, $query]) {
            $this->assertSame(404, $this->visit($this->dashboard(), $path, $query)->getStatusCode(), '🛑 '.$case);
        }

        $this->assertSame($before, $this->exchangeRows(), '🛑 a refused start writes no exchange');

        /*
         * 🛑 And beneath each protocol's configuration check. A binding of
         * the wrong type lacks `issuer` or `sso_url`, so the controllers
         * would refuse it anyway and the cases above cannot tell whether
         * the shared preamble filtered by type. This asks it directly.
         */
        $sso = $this->app->make(ReaderSso::class);

        $this->assertNull($sso->start(Request::create('/', 'GET', $oidc), 'saml'), '🛑 the OIDC project has no SAML binding');
        $this->assertNull($sso->start(Request::create('/', 'GET', $saml), 'oidc'), '🛑 the SAML project has no OIDC binding');
        $control = $sso->start(Request::create('/', 'GET', $oidc), 'oidc');
        $this->assertNotNull($control, 'the control');

        /* 🛑 And it keeps the page the reader started from, not the root. */
        $this->assertSame('/en/v1/', $control->returnPath);

        /*
         * 🛑 A domain removed between the start and the callback hands off
         * nothing. A handoff is minted for a domain, and there is none.
         */
        $this->assertNull($sso->handOff(
            new ReaderIdentity,
            (string) Uuid::tryToBytes('0190a6b2-0000-7000-8000-000000000000'),
            $this->sites['oidc']['project']->id,
            str_repeat('c', 43),
            '/en/v1/',
        ));

        $this->assertSame(302, $this->visit($this->dashboard(), '/_/auth/oidc/start', $oidc)->getStatusCode(), 'the control');

        /*
         * A return path given as a list is read as none, as an absent one is:
         * the start goes ahead and returns the reader to the root.
         */
        $this->assertSame(
            302,
            $this->visit($this->dashboard(), '/_/auth/oidc/start', ['return' => ['/en/v1/']] + $oidc)->getStatusCode(),
            '🛑 a return path given as a list',
        );
    }

    /**
     * 🛑 §8.12.23: a binding without what its protocol needs to start (an
     * OIDC issuer and client id, a SAML sign-on URL) refuses the start with
     * the same 404 and writes no exchange. Either half of an OIDC client
     * missing refuses it: a start needs both.
     */
    public function test_a_binding_missing_what_its_start_needs_is_refused(): void
    {
        $oidc = $this->startQuery('oidc');
        $saml = $this->startQuery('saml');
        $before = $this->exchangeRows();

        $cases = [
            'an OIDC binding without its client id' => ['oidc', ['issuer' => $this->oidcIssuer], '/_/auth/oidc/start', $oidc],
            'an OIDC binding without its issuer' => ['oidc', ['client_id' => 'client-five'], '/_/auth/oidc/start', $oidc],
            'a SAML binding without its sign-on URL' => ['saml', ['idp_entity_id' => HostileSamlResponses::ISSUER], '/_/auth/saml/start', $saml],
        ];

        foreach ($cases as $case => [$site, $config, $path, $query]) {
            $this->configure($site, $config);

            $this->assertSame(404, $this->visit($this->dashboard(), $path, $query)->getStatusCode(), '🛑 '.$case);
        }

        $this->assertSame($before, $this->exchangeRows(), '🛑 a refused start writes no exchange');
    }

    /**
     * A start that fails on the provider's side is refused with the same
     * 404, and audited against its binding. The provider's side here is an
     * OIDC provider whose discovery document cannot be read, or a SAML
     * sign-on URL that is not a URL. The reader learns nothing, and the
     * operator learns which binding is broken.
     */
    /**
     * 🛑 A start names a project only through the domain's routing. A return
     * path no mount serves, or a domain that serves nothing now, names no
     * project to vouch for, so the start is refused before any exchange is
     * written.
     */
    public function test_a_start_for_a_path_or_domain_that_serves_nothing_is_refused(): void
    {
        $oidc = $this->startQuery('oidc');
        $before = $this->exchangeRows();
        $domainId = Uuid::toBytes((string) ($oidc['domain'] ?? ''));

        DB::table('domain_mounts')->where('domain_id', $domainId)->update(['path_prefix' => 'elsewhere']);
        Cache::flush();
        $this->assertSame(404, $this->visit($this->dashboard(), '/_/auth/oidc/start', $oidc)->getStatusCode(), '🛑 a return path no mount serves');

        DB::table('domain_mounts')->where('domain_id', $domainId)->update(['path_prefix' => '']);
        DB::table('domains')->where('id', $domainId)->update(['state' => 'suspended']);
        Cache::flush();
        $this->assertSame(404, $this->visit($this->dashboard(), '/_/auth/oidc/start', $oidc)->getStatusCode(), '🛑 a suspended domain');

        $this->assertSame($before, $this->exchangeRows(), '🛑 a refused start writes no exchange');
    }

    public function test_a_start_the_provider_side_cannot_serve_is_refused_and_audited(): void
    {
        $oidc = $this->startQuery('oidc');
        $saml = $this->startQuery('saml');

        $this->transport->raw($this->oidcIssuer.'/.well-known/openid-configuration', 'unavailable', 503);
        $this->configure('saml', [
            'idp_entity_id' => HostileSamlResponses::ISSUER,
            'sso_url' => 'not a url',
            'certificate' => $this->idp->certificate(),
        ]);

        $this->assertSame(404, $this->visit($this->dashboard(), '/_/auth/oidc/start', $oidc)->getStatusCode(), '🛑 a provider that cannot be discovered');
        $this->assertSame(404, $this->visit($this->dashboard(), '/_/auth/saml/start', $saml)->getStatusCode(), '🛑 a sign-on URL that is not a URL');

        $this->assertSame([$this->sites['oidc']['binding']], $this->auditedAgainst(OidcRejection::DiscoveryFailed->auditAction()));
        $this->assertSame([$this->sites['saml']['binding']], $this->auditedAgainst(SamlRejection::ConfigInvalid->auditAction()));
    }

    /**
     * A binding that names a groups scope asks the provider for it. One that
     * names none asks for `openid profile` and nothing more, because a
     * provider may refuse a scope its client was never granted.
     */
    public function test_the_groups_scope_is_asked_for_only_when_the_binding_names_one(): void
    {
        $this->assertSame('openid profile', $this->scopeAskedFor());

        $this->configure('oidc', ['issuer' => $this->oidcIssuer, 'client_id' => 'client-five', 'groups_scope' => 'groups']);

        $this->assertSame('openid profile groups', $this->scopeAskedFor());
    }

    /**
     * Replace a site's binding configuration, as an operator's edit would.
     *
     * @param  array<string, string>  $config
     */
    private function configure(string $site, array $config): void
    {
        DB::table('auth_provider_bindings')
            ->where('id', $this->sites[$site]['binding'])
            ->update(['config' => (string) json_encode($config + ['provisioning' => 'create_reader'])]);

        Cache::flush();
    }

    /**
     * The subjects of this organisation's audit events with this action.
     *
     * @return list<mixed>
     */
    private function auditedAgainst(string $action): array
    {
        return array_values(DB::table('audit_events')
            ->where('organisation_id', $this->organisation->id)
            ->where('action', $action)
            ->pluck('subject_id')
            ->all());
    }

    /** The `scope` an OIDC start asks the provider for. */
    private function scopeAskedFor(): string
    {
        $redirect = $this->visit($this->dashboard(), '/_/auth/oidc/start', $this->startQuery('oidc'));

        $this->assertSame(302, $redirect->getStatusCode());

        return self::queryOf((string) $redirect->headers->get('Location'))['scope'] ?? '';
    }

    /**
     * The query a documentation origin sends its reader to the dashboard with.
     *
     * @return array<string, string>
     */
    private function startQuery(string $site): array
    {
        $begin = $this->visit($this->sites[$site]['host'], '/_/auth/start', ['return' => '/en/v1/']);

        $this->assertSame(302, $begin->getStatusCode());

        return self::queryOf((string) $begin->headers->get('Location'));
    }

    private function exchangeRows(): int
    {
        return $this->context->acrossAllOrganisations(
            static fn (): int => DB::table('oidc_authorisation_requests')->count() + DB::table('saml_auth_requests')->count(),
        );
    }

    /**
     * 🛑 Each leg's redirect carries a single-use value: `state` and `nonce`,
     * `RelayState`, or a handoff code. A stored 302 could be replayed, so it
     * is never stored. Both protocols answer through `ReaderSso::redirect()`
     * since RM-168, and this holds all four legs to it.
     *
     * @param  TestResponse<Response>  $redirect
     */
    private function assertUnreplayable(TestResponse $redirect, string $leg): void
    {
        $this->assertStringContainsString('no-store', (string) $redirect->headers->get('Cache-Control'), $leg);
        $this->assertSame('no-referrer', $redirect->headers->get('Referrer-Policy'), $leg);
        $this->assertStringContainsString('noindex', (string) $redirect->headers->get('X-Robots-Tag'), $leg);
    }

    // ------------------------------------------------------- the two logins

    /** The whole OIDC flow, through the jar, as a browser would walk it. */
    private function signInWithOidc(string $subject): void
    {
        $host = $this->sites['oidc']['host'];

        $begin = $this->visit($host, '/_/auth/start', ['return' => '/en/v1/']);

        $this->assertSame(302, $begin->getStatusCode());

        $startUrl = (string) $begin->headers->get('Location');

        $this->assertStringContainsString('/_/auth/oidc/start', $startUrl);

        $redirect = $this->visit($this->dashboard(), '/_/auth/oidc/start', self::queryOf($startUrl));

        $this->assertSame(302, $redirect->getStatusCode());
        $this->assertUnreplayable($redirect, 'the OIDC start');

        $sent = self::queryOf((string) $redirect->headers->get('Location'));

        /*
         * 🛑 `test-access-token`, which is `OidcTokens::idToken()`'s default
         * and therefore the value its `at_hash` is computed over. Any other
         * string here makes §8.12.18's `at_hash` check refuse a token that is
         * otherwise perfect — which presents as a 404 naming nothing, because
         * §8.12.23 gives the reader no detail.
         */
        $this->transport->json($this->oidcIssuer.'/protocol/openid-connect/token', [
            'access_token' => 'test-access-token',
            'token_type' => 'Bearer',
            'id_token' => $this->oidcProvider->idToken(
                $this->oidcIssuer,
                'client-five',
                $sent['nonce'] ?? '',
                overrides: ['sub' => $subject],
            ),
        ]);

        $callback = $this->visit($this->dashboard(), (string) parse_url($sent['redirect_uri'] ?? '', PHP_URL_PATH), [
            'code' => 'the-code',
            'state' => $sent['state'] ?? '',
        ]);

        $this->assertSame(302, $callback->getStatusCode());
        $this->assertUnreplayable($callback, 'the OIDC callback');

        $this->redeem($host, (string) $callback->headers->get('Location'));
    }

    /**
     * §8.12.16's password leg, through the jar: the documentation host sends
     * the reader to the dashboard's credential page, the password is typed
     * there once, and the handoff sets the session (RM-51, RM-818).
     *
     * @return bool whether the password opened a session
     */
    private function signInWithPassword(string $password): bool
    {
        // The credential page is an Inertia page; no run of this file builds the front end.
        $this->withoutVite();

        $host = $this->sites['password']['host'];

        $begin = $this->visit($host, '/_/auth/start', ['return' => '/en/v1/']);

        $this->assertSame(302, $begin->getStatusCode());

        $formUrl = (string) $begin->headers->get('Location');

        $this->assertStringContainsString('/_/auth/password', $formUrl, '🛑 §8.12.16: a password-guarded project goes to the credential page');

        $this->assertSame(200, $this->visit($this->dashboard(), '/_/auth/password', self::queryOf($formUrl))->getStatusCode());

        $posted = $this->submit($this->dashboard(), '/_/auth/password', ['password' => $password]);
        $location = (string) $posted->headers->get('Location');

        if (! str_contains($location, 'code=')) {
            return false;
        }

        $this->redeem($host, $location);

        return true;
    }

    /**
     * The whole SAML flow, through the jar.
     *
     * 🛑 The identity provider's half is the one thing simulated: instead of a
     * real Keycloak POSTing its auto-submitted form, the fixture mints the
     * assertion and the test POSTs it. ADR 0013 measured the real provider —
     * `RelayState` round-tripped, `Destination` and the registered ACS enforced
     * — so what is left to prove here is DocUp's own two halves, and those are
     * driven through the real routes.
     *
     * The request id is read from the exchange row because only DocUp knows it;
     * a real identity provider learns it from the `SAMLRequest` DocUp just
     * sent, which is the same fact arriving by a route a test cannot take.
     */
    private function signInWithSaml(): void
    {
        $host = $this->sites['saml']['host'];

        $begin = $this->visit($host, '/_/auth/start', ['return' => '/en/v1/']);

        $this->assertSame(302, $begin->getStatusCode());

        $startUrl = (string) $begin->headers->get('Location');

        $this->assertStringContainsString(
            '/_/auth/saml/start',
            $startUrl,
            '🛑 §8.12.18: a SAML-guarded project goes to the SAML leg',
        );

        $redirect = $this->visit($this->dashboard(), '/_/auth/saml/start', self::queryOf($startUrl));

        $this->assertSame(302, $redirect->getStatusCode());
        $this->assertUnreplayable($redirect, 'the SAML start');

        $toProvider = (string) $redirect->headers->get('Location');

        $this->assertStringContainsString('SAMLRequest=', $toProvider);

        $relayState = self::queryOf($toProvider)['RelayState'] ?? '';

        $this->assertNotSame('', $relayState, 'the start leg should send a RelayState');

        $requestId = $this->context->acrossAllOrganisations(
            fn (): string => (string) DB::table('saml_auth_requests')
                ->where('binding_id', $this->sites['saml']['binding'])
                ->whereNull('consumed_at')
                ->orderByDesc('created_at')
                ->value('in_response_to'),
        );

        $this->assertNotSame('', $requestId);

        /*
         * 🛑 A unique assertion id per sign-in, because the replay cache is
         * real and shared across this test's logins. Two sign-ins reusing one
         * id would have the second refused as `AssertionReplayed` — correctly,
         * which would make this helper look broken.
         */
        $assertion = $this->idp->valid(
            $requestId,
            assertionId: 'five-'.bin2hex(random_bytes(6)),
        );

        $acs = $this->submit($this->dashboard(), '/_/auth/saml/acs', [
            'SAMLResponse' => base64_encode($assertion),
            'RelayState' => $relayState,
        ]);

        $this->assertSame(302, $acs->getStatusCode(), 'the ACS should redirect to the documentation origin');
        $this->assertUnreplayable($acs, 'the SAML ACS');

        $this->redeem($host, (string) $acs->headers->get('Location'));
    }

    /**
     * §8.12.10's last hop: the documentation origin redeems the handoff code.
     *
     * Shared by both providers, which is the design holding: each leg ends by
     * minting the same handoff code this origin was already waiting for, so
     * adding SAML was a choice of URL rather than a second session mechanism.
     */
    private function redeem(string $host, string $location): void
    {
        $parts = parse_url($location);

        $this->assertIsArray($parts);
        $this->assertSame($host, $parts['host'] ?? null, 'the handoff must return to the originating host');

        $final = $this->visit(
            $host,
            $parts['path'] ?? '/',
            ['code' => self::queryOf($location)['code'] ?? ''],
        );

        $this->assertSame(200, $final->getStatusCode(), 'the handoff should establish a session');
    }

    // ---------------------------------------------------------- fixtures

    /**
     * A project with a public version and no policy at all.
     *
     * 🛑 No rule rather than an allow-everybody rule, which is the honest shape
     * of "public": §12.3 reaches `public` without consulting a binding, so a
     * rule here would be testing the rule engine instead of the default.
     *
     * @return array{project: Project, host: string, binding: ?string, type: ?string}
     */
    private function publicSite(): array
    {
        $slug = 'public-'.bin2hex(random_bytes(3));
        $host = $slug.'.'.$this->docsApex();

        $project = Project::query()->create([
            'slug' => $slug,
            'name' => 'Public',
            'visibility' => 'public',
        ]);

        $version = $this->publishVersion($project, 'public');

        $project->forceFill(['default_version_id' => $version->id])->save();

        $this->mountOn($project, $host);

        return ['project' => $project, 'host' => $host, 'binding' => null, 'type' => null];
    }

    /**
     * A project whose `v1` is private, guarded by one binding of one type.
     *
     * @param  array<string, mixed>  $config
     * @param  array<string, string>  $secrets
     * @return array{project: Project, host: string, binding: ?string, type: ?string}
     */
    private function guardedSite(string $type, string $name, array $config = [], array $secrets = []): array
    {
        /*
         * 🛑 The slug is **derived** from the type, not the type itself.
         *
         * `reader_token` carries an underscore, which is legal in
         * `auth_provider_bindings.type` and illegal in a hostname — so a site
         * named after the driver produced `reader_token-abc.docs.…`, which the
         * routing snapshot never matched. The request 404'd before reaching
         * `EffectiveAccess` at all, and the decision log was empty: an
         * authorisation test that silently stops testing authorisation.
         */
        $slug = str_replace('_', '-', $type).'-'.bin2hex(random_bytes(3));
        $host = $slug.'.'.$this->docsApex();

        $project = Project::query()->create([
            'slug' => $slug,
            'name' => ucfirst($type),
            /*
             * 🛑 A **public project with a private version**, which is the
             * shape a reader credential is actually for: it makes every refusal
             * below a refusal of the *version* rather than of the project, so a
             * 404 cannot be the §8.2.2 tenancy default passing for an
             * authentication decision.
             */
            'visibility' => 'public',
        ]);

        $version = $this->publishVersion($project, 'members');

        $project->forceFill(['default_version_id' => $version->id])->save();

        $this->mountOn($project, $host);

        $bindings = app(Bindings::class);

        $bindingId = $bindings->create(
            scopeType: 'project',
            scopeId: $project->id,
            type: $type,
            name: $name,
            config: $config,
            secrets: $secrets,
            organisationId: $this->organisation->id,
        );

        $bindings->transition($bindingId, BindingState::Verifying);
        $bindings->probe($bindingId);
        $bindings->recordTestLogin($bindingId, $this->operator->id);
        $bindings->transition($bindingId, BindingState::Active);

        $policies = app(ReaderPolicies::class);

        $policies->createFor($project, actorId: $this->operator->id);

        /*
         * 🛑 The leaf comes from §8.12.17's table, not from this fixture.
         *
         * `AccessLeaf::forDriver()` **is** that table as a function, and
         * §8.12.7's satisfiability invariant is defined over the
         * classification — so a rule naming `reader_token` as `binding` is
         * refused at write time, which is how the first version of this fixture
         * failed. Reading the classification rather than restating it means the
         * rule cannot disagree with the driver: `password`, `oidc` and `saml`
         * are `{binding}`, `reader_token` is `{bearer}`.
         */
        $leaf = AccessLeaf::forDriver($type);

        $this->assertInstanceOf(AccessLeaf::class, $leaf, '§8.12.17 classifies every registered driver');

        /*
         * 🛑 One rule, naming this binding and this version slug.
         *
         * `versionSlugs` is not decoration: §12.3 only reaches the
         * `restricted` rung for a rule that names the resource explicitly, so a
         * rule with an empty slug list would leave the reader at
         * `authenticated` — which a `members` version refuses, and the whole
         * test would be five 404s that look like a working product.
         */
        $policies->addRule(
            project: $project,
            label: 'admit '.$name,
            allow: true,
            requirement: ['leaf' => $leaf->value, 'binding_id' => Uuid::toText($bindingId)],
            versionSlugs: ['v1'],
            actorId: $this->operator->id,
        );

        return ['project' => $project, 'host' => $host, 'binding' => $bindingId, 'type' => $type];
    }

    private function publishVersion(Project $project, string $visibility): ProjectVersion
    {
        $version = new ProjectVersion;

        $version->forceFill([
            'organisation_id' => $this->organisation->id,
            'project_id' => $project->id,
            'slug' => 'v1',
            'kind' => 'channel',
            'language' => 'en',
            'visibility' => $visibility,
        ])->save();

        $archive = (new ArchiveWriter)
            ->add('html/index.html', "<!doctype html><html><head></head><body>{$project->slug}</body></html>\n")
            ->toTarGz($this->fixtures.'/'.$project->slug.'.tar.gz');

        app(Publisher::class)->publishUpload($version, $archive);

        return $version;
    }

    private function mountOn(Project $project, string $host): void
    {
        $domainId = Uuid::v7();

        DB::table('domains')->insert([
            'id' => $domainId,
            'organisation_id' => $this->organisation->id,
            'host' => $host,
            'kind' => 'default_subdomain',
            'state' => 'active',
            'verified_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('domain_mounts')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'domain_id' => $domainId,
            'project_id' => $project->id,
            'path_prefix' => '',
            'mode' => 'canonical',
            'mount_exposure' => 'inherit',
            'position' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function issueToken(Project $project, string $bindingId): string
    {
        $this->context->for($this->organisation->id);

        $issued = app(ReaderCredentials::class)->issue(
            project: $project,
            bindingId: $bindingId,
            kind: 'reader_token',
            label: 'a token',
            versionSlugs: ['v1'],
            actorId: $this->operator->id,
        );

        $this->context->forget();

        return $issued['secret'];
    }

    // ------------------------------------------------- the shared cookie jar

    /**
     * One GET, carrying and collecting cookies like a browser.
     *
     * 🛑 Per **origin**, which is §12.4's design showing through: every reader
     * cookie is `__Host-` prefixed with no `Domain`, so there is no cookie in
     * this product a browser would send to a second host. A host-blind jar
     * would be stricter than reality and would also be wrong — one host's
     * sign-in would overwrite another's session and the cross-talk assertions
     * would fail against a correct product.
     *
     * @param  array<string, string|list<string>>  $query  a list is sent as
     *                                                     `name[0]=…`, as a hostile
     *                                                     client would send it
     * @return TestResponse<Response>
     */
    private function visit(string $host, string $path, array $query = []): TestResponse
    {
        $url = 'https://'.$host.$path.($query === [] ? '' : '?'.http_build_query($query));

        return $this->send(Request::create(
            $url,
            'GET',
            [],
            $this->cookies[$host] ?? [],
            [],
            ['REMOTE_ADDR' => '127.0.0.1'],
        ), $host);
    }

    /**
     * One POST, for the ACS — the only cross-origin form in either flow.
     *
     * 🛑 Named `submit` rather than `post` for the reason `visit` is not
     * `get`: the framework's own `TestCase::post()` is public, so a private
     * override is a fatal error rather than a failing test.
     *
     * @param  array<string, string>  $fields
     * @return TestResponse<Response>
     */
    private function submit(string $host, string $path, array $fields): TestResponse
    {
        return $this->send(Request::create(
            'https://'.$host.$path,
            'POST',
            $fields,
            $this->cookies[$host] ?? [],
            [],
            ['REMOTE_ADDR' => '127.0.0.1'],
        ), $host);
    }

    /** @return TestResponse<Response> */
    private function send(Request $request, string $host): TestResponse
    {
        $response = TestResponse::fromBaseResponse($this->app->handle($request));

        foreach ($response->baseResponse->headers->getCookies() as $cookie) {
            $value = (string) $cookie->getValue();

            /*
             * An empty value is a deletion, which is how §12.4's cookies are
             * cleared — so the jar honours it, or a revoked session would
             * appear to survive.
             */
            if ($value === '') {
                unset($this->cookies[$host][$cookie->getName()]);

                continue;
            }

            $this->cookies[$host][$cookie->getName()] = $value;
        }

        return $response;
    }

    /**
     * A read of one site carrying another site's cookies, as a hostile client could send them.
     *
     * @return TestResponse<Response>
     */
    private function readCarrying(string $site, string $cookiesOf): TestResponse
    {
        $this->assertNotSame([], $this->cookies[$this->sites[$cookiesOf]['host']] ?? [], 'the premise: there are cookies to replay');

        return TestResponse::fromBaseResponse($this->app->handle(Request::create(
            'https://'.$this->sites[$site]['host'].'/en/v1/',
            'GET',
            [],
            $this->cookies[$this->sites[$cookiesOf]['host']] ?? [],
            [],
            ['REMOTE_ADDR' => '127.0.0.1'],
        )));
    }

    /**
     * Read one site's `v1`, with its cookies and optionally a reader token.
     *
     * @return TestResponse<Response>
     */
    private function read(string $site, ?string $bearer = null): TestResponse
    {
        $host = $this->sites[$site]['host'];

        $request = Request::create(
            'https://'.$host.'/en/v1/',
            'GET',
            [],
            $this->cookies[$host] ?? [],
            [],
            ['REMOTE_ADDR' => '127.0.0.1'],
        );

        if ($bearer !== null) {
            $request->headers->set('Authorization', 'Bearer '.$bearer);
        }

        return $this->send($request, $host);
    }

    /** @param  TestResponse<Response>  $response */
    private function assertNotFound(TestResponse $response, string $message = ''): void
    {
        $this->assertSame(
            404,
            $response->getStatusCode(),
            $message === ''
                ? '🛑 §8.12.23 makes 404 the default for an unauthorised resource'
                : '🛑 '.$message,
        );
    }

    /**
     * A URL's query string as a flat map of strings.
     *
     * `parse_str` writes `string|array<mixed>` into its out-parameter, so every
     * read needs narrowing; dropping a repeated parameter is right here,
     * because one in a URL DocUp built would be a bug the assertion that wanted
     * the value reports.
     *
     * @return array<string, string>
     */
    private static function queryOf(string $url): array
    {
        $raw = parse_url($url, PHP_URL_QUERY);

        if (! is_string($raw)) {
            return [];
        }

        parse_str($raw, $parsed);

        $out = [];

        foreach ($parsed as $name => $value) {
            if (is_string($value)) {
                $out[(string) $name] = $value;
            }
        }

        return $out;
    }

    /**
     * 🛑 Read, never set. Route host constraints are compiled before `setUp`
     * runs, so overriding `docup.origins.app` would move the URLs the
     * application *builds* and not the ones it *matches*.
     */
    private function dashboard(): string
    {
        $host = config('docup.origins.app');

        return is_string($host) && $host !== '' ? $host : 'docup.localhost';
    }

    private function docsApex(): string
    {
        $apex = config('docup.origins.docs');

        return is_string($apex) && $apex !== '' ? $apex : 'docs.docup.localhost';
    }
}
