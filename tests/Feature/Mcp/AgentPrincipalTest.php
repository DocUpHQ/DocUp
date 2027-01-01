<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Access\AccessLeaf;
use App\Access\ReaderPolicies;
use App\Auth\OrganisationContext;
use App\Auth\Providers\Bindings;
use App\Auth\Providers\BindingState;
use App\Auth\Providers\Federation\GroupMappings;
use App\Auth\Role;
use App\Auth\RoleAssignments;
use App\Auth\Scope;
use App\Egress\DnsResolver;
use App\Egress\Transport;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use App\OAuth\AgentConsent;
use App\OAuth\AuthorizationCodes;
use App\OAuth\AuthorizationRequest;
use App\OAuth\ClientDirectory;
use App\OAuth\ConnectedAgents;
use App\OAuth\ConsentScreen;
use App\OAuth\EnterpriseAuthorization;
use App\OAuth\IdentityAssertions;
use App\OAuth\PendingAuthorization;
use App\OAuth\PendingAuthorizations;
use App\OAuth\SignInPages;
use App\Readers\ReaderCookies;
use App\Readers\ReaderGroups;
use App\Search\Indexer;
use App\Support\Uuid;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\PendingCommand;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\OAuth\ClientApprovalTest;
use Tests\Support\AbuseCorpus;
use Tests\Support\CommitsSearchDocuments;
use Tests\Support\FakeDnsResolver;
use Tests\Support\FakeOAuthClients;
use Tests\Support\FakeTransport;
use Tests\Support\HostileSamlResponses;
use Tests\Support\McpReaderTokens;
use Tests\Support\OidcTokens;
use Tests\Support\SearchFixture;
use Tests\TestCase;

/**
 * 🛑 §8.24.8 (RM-361): connecting an agent establishes the same reader a
 * documentation origin would, through the organisation's own bindings, and
 * the agent reads exactly what that reader may.
 *
 * Every step is the real one, from `/oauth/authorize` to an MCP call, driven
 * through the real routes. Two things are stood in: the identity providers'
 * own pages (a fake egress transport for OIDC, a signed assertion for SAML)
 * and the consent screen, which agrees as soon as it is asked:
 * {@see ClientApprovalTest} drives the real one.
 */
final class AgentPrincipalTest extends TestCase
{
    use CommitsSearchDocuments;
    use McpReaderTokens;

    private const string PASSWORD = 'open-sesame-for-agents';

    /** The dashboard origin the suite booted with: the host check and the issuer both read it. */
    private string $host;

    private SearchFixture $fixture;

    private SearchFixture $sibling;

    private string $verifier;

    private FakeTransport $transport;

    private OidcTokens $provider;

    private HostileSamlResponses $saml;

    private string $realm;

    /** @var array<string, string> raw 16-byte binding ids by driver */
    private array $bindings = [];

    protected function setUp(): void
    {
        parent::setUp();

        // The corpus job renders these pages with no built front end.
        $this->withoutVite();

        Storage::fake('artifacts');
        Cache::flush();
        $app = (string) getenv('DOCUP_APP_HOST');
        $this->host = 'https://'.$app;
        config(['docup.mcp.enabled' => true, 'docup.mcp.anonymous' => false, 'docup.origins.app' => $app]);

        $this->verifier = rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');
        $this->realm = 'https://agents.idp.example.test/realms/agents';
        $this->provider = new OidcTokens(kid: 'agents-key');
        $this->saml = new HostileSamlResponses;

        $this->fixture = $this->searchFixture('agprin');
        $this->sibling = $this->fixture->sibling('agpris');

        foreach (['Fixture' => $this->fixture, 'Sibling' => $this->sibling] as $name => $fixture) {
            $version = $fixture->version('v1', 'members');
            $fixture->publish($version, ['html/index.html' => '<html><body><main><h1>'.$name.' home</h1><p>Members of '.$name.' only.</p></main></body></html>']);
            $fixture->channels(default: $version, stable: $version, latest: $version);
        }

        DB::table('organisations')->where('id', $this->fixture->organisation->id)->update(['agent_access' => 'opt_out']);

        foreach ([$this->fixture, $this->sibling] as $fixture) {
            app(Indexer::class)->indexProject(Project::withoutGlobalScopes()->findOrFail($fixture->project->id));
        }

        $this->fakeTheIdentityProvider();
        $this->bindings = [
            'oidc' => $this->organisationBinding('oidc', 'The realm', ['issuer' => $this->realm, 'client_id' => 'agents-client', 'provisioning' => 'create_reader'], ['client_secret' => 'test-only-client-secret']),
            'saml' => $this->organisationBinding('saml', 'The SAML provider', ['idp_entity_id' => HostileSamlResponses::ISSUER, 'sso_url' => 'https://idp.example.test/saml', 'certificate' => $this->saml->certificate(), 'provisioning' => 'create_reader']),
            'password' => $this->organisationBinding('password', 'The partner portal', [], ['password_hash' => Hash::make(self::PASSWORD)]),
        ];

        $this->app->instance(ClientDirectory::class, new FakeOAuthClients);
        $this->app->bind(AgentConsent::class, static fn (): AgentConsent => new class implements AgentConsent
        {
            public function ask(Request $request, PendingAuthorization $pending, AuthorizationRequest $authorization): Response
            {
                $url = app(PendingAuthorizations::class)->issue($pending, $authorization, app(AuthorizationCodes::class));

                return $url === null ? SignInPages::expired() : new RedirectResponse($url);
            }
        });

        app(OrganisationContext::class)->forget();
    }

    protected function tearDown(): void
    {
        $organisations = [$this->fixture->organisation->id];

        foreach (['oauth_tokens', 'oauth_authorization_codes', 'oauth_grants', 'oidc_authorisation_requests', 'saml_auth_requests', 'oauth_pending_authorizations', 'docs_sessions', 'reader_credentials'] as $table) {
            DB::table($table)->whereIn('organisation_id', $organisations)->delete();
        }

        // A used assertion names no organisation, on purpose, so there is nothing to select by.
        DB::table('id_jag_replays')->delete();
        DB::table('reader_identities')->whereIn('binding_id', array_values($this->bindings))->delete();
        $this->cleanUpCommittedSearchData();

        parent::tearDown();
    }

    public function test_the_sign_in_page_offers_docup_and_the_organisations_own_bindings(): void
    {
        $projectOwn = $this->projectBinding('oidc', ['issuer' => $this->realm, 'client_id' => 'project-client', 'provisioning' => 'create_reader'], ['client_secret' => 'test-only']);
        $elsewhere = Organisation::query()->create(['name' => 'Elsewhere', 'slug' => 'agprin-else-'.bin2hex(random_bytes(3))]);
        $this->trackSearchOrganisation($elsewhere->id);
        $foreign = $this->organisationBinding('password', 'Another organisation', [], ['password_hash' => Hash::make('x')], $elsewhere->id);

        $this->beginAuthorization();

        $page = $this->get($this->host.'/oauth/authorize/sign-in')->assertOk();
        $page->assertInertia(fn (AssertableInertia $inertia) => $inertia
            ->component('OAuth/AgentSignIn')
            ->where('organisation', $this->fixture->organisation->name)
            ->has('choices', 4)
            ->where('choices.0.kind', 'docup'));

        /** @var list<array{kind: string, name: string, href: string}> $choices */
        $choices = $page->viewData('page')['props']['choices'];
        $this->assertEqualsCanonicalizing(['docup', 'oidc', 'saml', 'password'], array_column($choices, 'kind'));
        $this->assertStringNotContainsString(Uuid::toText($projectOwn), (string) json_encode($choices), '🛑 a project binding vouches for one project, and a grant reaches the organisation');
        $this->assertStringNotContainsString(Uuid::toText($foreign), (string) json_encode($choices));

        // 🛑 And naming one anyway starts nothing.
        foreach ([$projectOwn, $foreign] as $binding) {
            $this->get($this->host.'/_/auth/oidc/start?agent='.Uuid::toText($binding))->assertNotFound();
            $this->get($this->host.'/_/auth/password?agent='.Uuid::toText($binding))->assertNotFound();
        }
    }

    public function test_a_member_through_docup_sign_in_reads_members_content(): void
    {
        $member = $this->member($this->fixture->organisation);
        $token = $this->connectAsDocUpUser($member);

        $this->assertReads($token, $this->fixture, 'Members of Fixture only.');

        $grant = DB::table('oauth_grants')->where('user_id', $member->id)->sole();
        $this->assertNull($grant->binding_id, 'a DocUp user signs in with the dashboard session, not a binding');
        $this->assertSame($this->fixture->organisation->id, $grant->organisation_id);

        // 🛑 Not a DocUp user's roles: somebody with none reads nothing a stranger could not.
        $this->newBrowser();
        $this->assertRefused($this->connectAsDocUpUser(User::factory()->create()), $this->fixture);
    }

    public function test_a_docup_user_who_must_enrol_a_second_factor_is_held_first(): void
    {
        // §8.13.4: the organisation enforces MFA, and an administrator's role requires it.
        DB::table('organisations')->where('id', $this->fixture->organisation->id)->update(['mfa_required' => true]);
        $owner = User::factory()->create();
        app(RoleAssignments::class)->grant(user: $owner, role: Role::OrgAdmin, scope: Scope::Organisation, scopeId: $this->fixture->organisation->id, organisationId: $this->fixture->organisation->id, source: 'manual');

        $this->beginAuthorization();
        $held = $this->actingAs($owner)->get($this->host.'/oauth/authorize/docup');

        $this->assertStringContainsString('/account/two-factor', (string) $held->headers->get('Location'), '§8.13.4 applies to connecting an agent');
        $this->assertNull(DB::table('oauth_pending_authorizations')->value('signed_in_at'), 'and nobody was signed in');
    }

    public function test_a_reader_through_the_organisations_oidc_binding_reads_what_their_rules_allow_and_nothing_else(): void
    {
        $this->admit($this->fixture, 'oidc');
        $token = $this->connectThroughOidc('reader-one');

        $this->assertReads($token, $this->fixture, 'Members of Fixture only.');
        $this->assertRefused($token, $this->sibling, 'a rule on one project is not a rule on another');

        $grant = DB::table('oauth_grants')->where('organisation_id', $this->fixture->organisation->id)->sole();
        $this->assertSame($this->bindings['oidc'], $grant->binding_id);
        $this->assertNotNull($grant->reader_identity_id);
        $this->assertSame('The realm', app(ConnectedAgents::class)->ofOrganisation($this->fixture->organisation)[0]['binding'], '§8.24.13: shown by the binding they came through');
        $this->assertNull($grant->user_id);
        $this->assertLessThanOrEqual(86_400, strtotime((string) $grant->expires_at) - time(), '🛑 §8.24.10: a provider reader\'s grant ends with the session they would hold');
    }

    /**
     * 🛑 §8.24.12: an identity provider's word gets an agent in, and each
     * project's rules still say what it reads.
     */
    public function test_an_agent_connected_by_the_identity_provider_reads_what_its_readers_rules_allow_and_nothing_else(): void
    {
        $this->admit($this->fixture, 'oidc');
        app(EnterpriseAuthorization::class)->configure($this->fixture->organisation, $this->bindings['oidc'], null);

        $token = $this->connectByAssertion('reader-four');
        $this->assertReads($token, $this->fixture, 'Members of Fixture only.');
        $this->assertRefused($token, $this->sibling, 'a rule on one project is not a rule on another');
    }

    /**
     * 🛑 §8.24.12: groups count for an agent only when its provider vouched for
     * them just now. An organisation's agents reconnect with no sign-in, so
     * those on record could be from months ago.
     */
    public function test_the_groups_on_record_do_not_count_for_an_agent_whose_provider_did_not_name_them(): void
    {
        $mapped = $this->bindings['oidc'];
        $config = json_decode((string) DB::table('auth_provider_bindings')->where('id', $mapped)->value('config'), true);
        DB::table('auth_provider_bindings')->where('id', $mapped)->update(['config' => json_encode(['provisioning' => 'create_reader_and_map_groups'] + $config)]);
        $context = app(OrganisationContext::class);
        $context->for($this->fixture->organisation->id);
        app(GroupMappings::class)->add($mapped, 'organisation', $this->fixture->organisation->id, 'docs-writers', 'group', 'writers');
        $context->forget();
        app(EnterpriseAuthorization::class)->configure($this->fixture->organisation, $mapped, null);
        $recorded = static fn (): mixed => DB::table('reader_identities')->where('binding_id', $mapped)->value('reader_groups');
        $writers = json_encode([ReaderGroups::qualify($this->fixture->organisation->id, 'writers')]);

        // Named: §12.3's members rung, as at a sign-in.
        $named = $this->connectByAssertion('reader-five', ['groups' => ['docs-writers', 'unmapped']]);
        $this->assertReads($named, $this->sibling, 'Members of Sibling only.');
        $this->assertSame($writers, $recorded());

        // Not named: this connection reads as somebody in no group, and nobody else's changes.
        $silent = $this->connectByAssertion('reader-five');
        $this->assertRefused($silent, $this->sibling, 'the provider said nothing about groups');
        $this->assertSame($writers, $recorded(), '🛑 the reader\'s own session still relies on these');
        $this->assertReads($named, $this->sibling, 'Members of Sibling only.');

        // Named as none: removed, and every connection of theirs reads so.
        $this->connectByAssertion('reader-five', ['groups' => []]);
        $this->assertSame('[]', $recorded());
        $this->assertRefused($named, $this->sibling);
    }

    public function test_the_readers_groups_and_deprovisioning_are_read_on_every_request(): void
    {
        // §12.3's members rung is reached by a group, so the sibling needs no rule. The groups
        // are what §8.13.7's reconciliation writes; here only their reading is under test.
        $token = $this->connectThroughOidc('reader-two');
        $this->assertRefused($token, $this->sibling, 'no group, and no rule names this reader');

        $binding = $this->bindings['oidc'];
        $groups = static fn (?string $json): int => DB::table('reader_identities')->where('binding_id', $binding)->update(['reader_groups' => $json]);
        $groups((string) json_encode([ReaderGroups::qualify($this->fixture->organisation->id, 'writers')]));
        $this->assertReads($token, $this->sibling, 'Members of Sibling only.');

        $groups(null);
        $this->assertRefused($token, $this->sibling, '🛑 §10.8: a group removed changes the next answer, with no epoch to bump');

        DB::table('reader_identities')->where('binding_id', $this->bindings['oidc'])->update(['deprovisioned_at' => now()]);
        $this->mcpTool($this->fixture, $token, 'list_projects', [])->assertStatus(401);
    }

    public function test_a_reader_through_the_organisations_saml_binding_reads_what_their_rules_allow(): void
    {
        $this->admit($this->fixture, 'saml');

        $this->beginAuthorization();
        $sent = self::queryOf($this->get($this->host.'/_/auth/saml/start?agent='.Uuid::toText($this->bindings['saml'])));
        $requestId = (string) DB::table('saml_auth_requests')->where('organisation_id', $this->fixture->organisation->id)->value('in_response_to');

        $acs = $this->post($this->host.'/_/auth/saml/acs', [
            'SAMLResponse' => base64_encode($this->saml->valid($requestId, assertionId: 'agents-'.bin2hex(random_bytes(6)))),
            'RelayState' => $sent['RelayState'],
        ]);

        // 🛑 The provider's form is a cross-site POST: a session started by it would replace the browser's own.
        $names = array_map(static fn ($cookie): string => $cookie->getName(), $acs->headers->getCookies());
        $this->assertNotContains(ReaderCookies::DASHBOARD, $names, 'the ACS must not reset the dashboard session that names the request');

        $token = $this->exchangeCode($this->follow($acs));
        $this->assertReads($token, $this->fixture, 'Members of Fixture only.');
        $this->assertRefused($token, $this->sibling);
    }

    public function test_a_reader_through_the_organisations_password_binding_reads_what_their_rules_allow(): void
    {
        $this->admit($this->fixture, 'password');
        $this->beginAuthorization();
        $leg = $this->host.'/_/auth/password?agent='.Uuid::toText($this->bindings['password']);

        $this->get($leg)->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Auth/ReaderSignIn')
            ->where('action', '/_/auth/password?agent='.Uuid::toText($this->bindings['password'])));

        // A wrong password goes back to the same form and signs nobody in.
        $this->post($leg, ['password' => 'not-it'])->assertRedirect($this->host.'/_/auth/password?agent='.Uuid::toText($this->bindings['password']));
        $this->assertNull(DB::table('oauth_pending_authorizations')->value('signed_in_at'));

        $token = $this->exchangeCode($this->follow($this->post($leg, ['password' => self::PASSWORD])));
        $this->assertReads($token, $this->fixture, 'Members of Fixture only.');
        $this->assertRefused($token, $this->sibling);
    }

    public function test_a_project_only_its_own_binding_admits_is_reached_by_a_reader_token_and_not_by_oauth(): void
    {
        // The project's only rule names its own reader-token binding.
        [, $secret] = $this->readerToken($this->sibling);

        $this->assertRefused($this->connectThroughOidc('reader-three'), $this->sibling, '🛑 §8.24.8: only a reader token reaches it');
        $this->assertReads($secret, $this->sibling, 'Members of Sibling only.');
    }

    /** 🛑 oauth-006: the session swap a provider's login would otherwise allow. */
    public function test_a_sign_in_finished_in_another_browser_is_worth_nothing_to_either(): void
    {
        $this->admit($this->fixture, 'oidc');
        $this->beginAuthorization();
        $began = session(PendingAuthorizations::SESSION_KEY);

        $sent = self::queryOf($this->get($this->host.'/_/auth/oidc/start?agent='.Uuid::toText($this->bindings['oidc'])));

        // The victim's browser completes the provider's login from the attacker's link.
        $this->newBrowser();
        $landed = $this->oidcCallback($sent, 'the-victim');
        $refused = $this->get((string) $landed->headers->get('Location'))->assertStatus(400);
        $this->assertStringContainsString(AbuseCorpus::expect('oauth-006'), (string) $refused->getContent());

        // The attacker's browser, still holding the request, returns with the claim.
        $this->newBrowser();
        $this->withSession([PendingAuthorizations::SESSION_KEY => $began]);
        $this->get((string) $landed->headers->get('Location'))->assertStatus(400);

        $this->assertSame(0, DB::table('oauth_grants')->where('organisation_id', $this->fixture->organisation->id)->count());
    }

    public function test_a_request_is_signed_in_to_once_and_claimed_only_with_its_claim(): void
    {
        $this->beginAuthorization();
        $first = $this->actingAs($this->member($this->fixture->organisation))->get($this->host.'/oauth/authorize/docup');
        $this->actingAs(User::factory()->create())->get($this->host.'/oauth/authorize/docup')->assertStatus(400);

        $this->get($this->host.'/oauth/authorize/continue?claim=docup_oacl_'.str_repeat('A', 43))->assertStatus(400);
        $this->get($this->host.'/oauth/authorize/continue')->assertStatus(400);

        // The genuine claim still works, once.
        $this->assertArrayHasKey('code', self::queryOf($this->get((string) $first->headers->get('Location'))));
        $this->get((string) $first->headers->get('Location'))->assertStatus(400);
    }

    /** @return iterable<string, array{string}> */
    public static function legs(): iterable
    {
        yield 'the choice page' => ['/oauth/authorize/sign-in'];
        yield 'OIDC' => ['/_/auth/oidc/start?agent=0190a6b2-0000-7000-8000-000000000000'];
        yield 'SAML' => ['/_/auth/saml/start?agent=0190a6b2-0000-7000-8000-000000000000'];
        yield 'the password page' => ['/_/auth/password?agent=0190a6b2-0000-7000-8000-000000000000'];
    }

    #[DataProvider('legs')]
    public function test_no_step_runs_without_a_pending_request(string $path): void
    {
        $status = $this->get($this->host.$path)->getStatusCode();

        $this->assertContains($status, [400, 404], 'a browser that began no request has nothing to sign in to');
    }

    public function test_signing_in_issues_nothing_until_the_reader_consents(): void
    {
        $this->app->bind(AgentConsent::class, ConsentScreen::class);
        $this->beginAuthorization();
        $signedIn = $this->actingAs($this->member($this->fixture->organisation))->get($this->host.'/oauth/authorize/docup');

        $this->get((string) $signedIn->headers->get('Location'))->assertRedirect($this->host.'/oauth/authorize/consent');

        $this->assertSame(0, DB::table('oauth_authorization_codes')->where('organisation_id', $this->fixture->organisation->id)->count(), '🛑 §8.24.11: consent is never skipped');
    }

    public function test_an_abandoned_sign_in_is_swept_an_hour_after_it_expired(): void
    {
        $this->beginAuthorization();
        $this->beginAuthorization();
        $ids = DB::table('oauth_pending_authorizations')->where('organisation_id', $this->fixture->organisation->id)->pluck('id');
        $this->assertCount(2, $ids);
        DB::table('oauth_pending_authorizations')->where('id', $ids[0])->update(['expires_at' => now()->subMinutes(61)]);

        $swept = $this->artisan('docup:readers:maintain', ['--no-rotate' => true]);
        $this->assertInstanceOf(PendingCommand::class, $swept);
        $swept->expectsOutputToContain('agent_sign_ins_swept=1')->assertSuccessful()->run();

        $this->assertSame([$ids[1]], DB::table('oauth_pending_authorizations')->whereIn('id', $ids)->pluck('id')->all());
    }

    // --- the flow ------------------------------------------------------------

    /** A browser with no session: the test client keeps one session store, and one signed-in user, across requests. */
    private function newBrowser(): void
    {
        $this->flushSession();
        auth()->forgetGuards();
    }

    private function beginAuthorization(): void
    {
        $response = $this->get($this->host.'/oauth/authorize?'.http_build_query([
            'response_type' => 'code',
            'client_id' => FakeOAuthClients::PUBLIC,
            'redirect_uri' => 'https://agent.example.test/callback',
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $this->verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
            'resource' => $this->host.'/mcp/'.$this->fixture->organisation->slug,
            'scope' => 'docs:read',
            'state' => 'xyz',
        ], '', '&', PHP_QUERY_RFC3986));

        $response->assertRedirect($this->host.'/oauth/authorize/sign-in');
    }

    private function connectAsDocUpUser(User $user): string
    {
        $this->beginAuthorization();
        $signedIn = $this->actingAs($user)->get($this->host.'/oauth/authorize/docup');

        return $this->exchangeCode($this->follow($signedIn));
    }

    /** @param  array<string, mixed>  $claims */
    private function connectByAssertion(string $subject, array $claims = []): string
    {
        $assertion = $this->provider->assertion($this->realm, $this->host, FakeOAuthClients::PUBLIC, $this->host.'/mcp/'.$this->fixture->organisation->slug, ['sub' => $subject] + $claims);

        return (string) $this->post($this->host.'/oauth/token', ['grant_type' => IdentityAssertions::GRANT_TYPE, 'assertion' => $assertion, 'client_id' => FakeOAuthClients::PUBLIC], ['Content-Type' => 'application/x-www-form-urlencoded'])
            ->assertOk()
            ->json('access_token');
    }

    /** @param  array<string, mixed>  $claims */
    private function connectThroughOidc(string $subject, array $claims = []): string
    {
        $this->beginAuthorization();
        $sent = self::queryOf($this->get($this->host.'/_/auth/oidc/start?agent='.Uuid::toText($this->bindings['oidc'])));

        return $this->exchangeCode($this->follow($this->oidcCallback($sent, $subject, $claims)));
    }

    /**
     * @param  array<string, string>  $sent
     * @param  array<string, mixed>  $claims
     * @return TestResponse<Response>
     */
    private function oidcCallback(array $sent, string $subject, array $claims = []): TestResponse
    {
        $this->transport->json($this->realm.'/protocol/openid-connect/token', [
            // `test-access-token` is what OidcTokens computes its default `at_hash` over.
            'access_token' => 'test-access-token',
            'token_type' => 'Bearer',
            'id_token' => $this->provider->idToken($this->realm, 'agents-client', $sent['nonce'], overrides: ['sub' => $subject] + $claims),
        ]);

        return $this->get($this->host.'/_/auth/oidc/callback/'.Uuid::toText($this->bindings['oidc']).'?'.http_build_query(['code' => 'the-code', 'state' => $sent['state']]));
    }

    /**
     * Follow a leg's redirect to `continue`, which consents, and return the code.
     *
     * @param  TestResponse<Response>  $leg
     */
    private function follow(TestResponse $leg): string
    {
        $leg->assertRedirect();
        $answer = self::queryOf($this->get((string) $leg->headers->get('Location')));

        $this->assertArrayHasKey('code', $answer, (string) json_encode($answer));
        $this->assertSame('xyz', $answer['state']);

        return $answer['code'];
    }

    private function exchangeCode(string $code): string
    {
        $parameters = [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => 'https://agent.example.test/callback',
            'client_id' => FakeOAuthClients::PUBLIC,
            'code_verifier' => $this->verifier,
            'resource' => $this->host.'/mcp/'.$this->fixture->organisation->slug,
        ];

        return (string) $this->call('POST', $this->host.'/oauth/token', $parameters, [], [], ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'], http_build_query($parameters, '', '&', PHP_QUERY_RFC3986))
            ->assertOk()
            ->json('access_token');
    }

    // --- what an agent reads --------------------------------------------------

    private function assertReads(string $token, SearchFixture $of, string $text): void
    {
        $response = $this->mcpTool($this->fixture, $token, 'fetch', ['id' => 'docup://'.$this->fixture->organisation->slug.'/'.$of->project->slug.'/en/v1/']);

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $this->assertStringContainsString($text, (string) $response->getContent());
    }

    private function assertRefused(string $token, SearchFixture $of, string $why = ''): void
    {
        $response = $this->mcpTool($this->fixture, $token, 'fetch', ['id' => 'docup://'.$this->fixture->organisation->slug.'/'.$of->project->slug.'/en/v1/']);

        $this->assertSame(-32602, $response->json('error.code'), $why.' '.$response->getContent());
    }

    // --- fixtures -------------------------------------------------------------

    private function member(Organisation $organisation): User
    {
        $user = User::factory()->create();
        app(RoleAssignments::class)->grant(user: $user, role: Role::OrgMember, scope: Scope::Organisation, scopeId: $organisation->id, organisationId: $organisation->id, source: 'manual');

        return $user;
    }

    /**
     * A rule admitting one of the organisation's bindings, or a project's own, to `v1`.
     */
    private function admit(SearchFixture $fixture, string $binding): void
    {
        $context = app(OrganisationContext::class);
        $context->for($fixture->organisation->id);
        $project = Project::query()->findOrFail($fixture->project->id);
        $policies = app(ReaderPolicies::class);
        $bindingId = $this->bindings[$binding] ?? $binding;
        $type = (string) DB::table('auth_provider_bindings')->where('id', $bindingId)->value('type');

        if (! DB::table('reader_policies')->where('project_id', $project->id)->exists()) {
            $policies->createFor($project);
        }

        $policies->addRule($project, label: 'admit '.$type, allow: true, requirement: ['leaf' => AccessLeaf::forDriver($type)?->value, 'binding_id' => Uuid::toText($bindingId)], versionSlugs: ['v1'], actorId: User::factory()->create()->id);
        $context->forget();
        Cache::flush();
    }

    /**
     * @param  array<string, mixed>  $config
     * @param  array<string, string>  $secrets
     */
    private function organisationBinding(string $type, string $name, array $config, array $secrets = [], ?string $organisationId = null): string
    {
        $organisationId ??= $this->fixture->organisation->id;

        return $this->activate($type, $name, 'organisation', $organisationId, $organisationId, $config, $secrets);
    }

    /**
     * @param  array<string, mixed>  $config
     * @param  array<string, string>  $secrets
     */
    private function projectBinding(string $type, array $config, array $secrets): string
    {
        return $this->activate($type, 'Project own', 'project', $this->sibling->project->id, $this->sibling->organisation->id, $config, $secrets);
    }

    /**
     * @param  'organisation'|'project'  $scope
     * @param  array<string, mixed>  $config
     * @param  array<string, string>  $secrets
     */
    private function activate(string $type, string $name, string $scope, string $scopeId, string $organisationId, array $config, array $secrets): string
    {
        $context = app(OrganisationContext::class);
        $context->spanAllOrganisations();
        $bindings = app(Bindings::class);

        $id = $bindings->create(scopeType: $scope, scopeId: $scopeId, type: $type, name: $name, config: $config, secrets: $secrets, organisationId: $organisationId);
        $bindings->transition($id, BindingState::Verifying);
        $bindings->probe($id);
        $bindings->recordTestLogin($id, User::factory()->create()->id);
        $bindings->transition($id, BindingState::Active);
        $context->forget();

        return $id;
    }

    /** The real hardened egress client, with its transport and resolver stood in, as FiveProviderSessionTest does. */
    private function fakeTheIdentityProvider(): void
    {
        $this->transport = new FakeTransport;
        $this->transport->json($this->realm.'/.well-known/openid-configuration', [
            'issuer' => $this->realm,
            'authorization_endpoint' => $this->realm.'/protocol/openid-connect/auth',
            'token_endpoint' => $this->realm.'/protocol/openid-connect/token',
            'jwks_uri' => $this->realm.'/protocol/openid-connect/certs',
            'id_token_signing_alg_values_supported' => ['RS256'],
            'code_challenge_methods_supported' => ['S256'],
        ]);
        $this->transport->json($this->realm.'/protocol/openid-connect/certs', $this->provider->jwks());

        $this->app->instance(Transport::class, $this->transport);
        $this->app->instance(DnsResolver::class, (new FakeDnsResolver)->stable('agents.idp.example.test', ['93.184.216.34']));
    }

    /**
     * @param  TestResponse<Response>  $response
     * @return array<string, string>
     */
    private static function queryOf(TestResponse $response): array
    {
        $response->assertRedirect();
        parse_str((string) parse_url((string) $response->headers->get('Location'), PHP_URL_QUERY), $query);

        /** @var array<string, string> $query */
        return $query;
    }
}
