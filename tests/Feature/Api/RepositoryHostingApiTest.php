<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Auth\ApiTokens;
use App\Auth\Capability;
use App\Auth\OrganisationContext;
use App\Auth\Role;
use App\Credentials\CredentialVault;
use App\Egress\DnsResolver;
use App\Egress\Transport;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Models\Repository;
use App\Models\RepositoryCredential;
use App\Models\User;
use App\Models\VersionPreview;
use App\Models\WebhookIntegration;
use App\Support\Uuid;
use App\Webhooks\IntegrationSecrets;
use App\Webhooks\SignatureScheme;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakeDnsResolver;
use Tests\Support\FakeTransport;
use Tests\TestCase;

/**
 * Connecting an account, choosing one of its repositories and setting up the
 * webhook, as a script would (§8.3.3, §8.3.6, §8.3.7, §8.19.1; RM-39).
 */
final class RepositoryHostingApiTest extends TestCase
{
    use DatabaseTransactions;

    private const string SECRET = 'test-token-that-must-not-come-back';

    private const string LIST = 'https://api.github.com/user/repos?sort=full_name&per_page=30&page=1';

    private OrganisationContext $context;

    private User $operator;

    private FakeTransport $transport;

    protected function setUp(): void
    {
        parent::setUp();

        config(['docup.origins.app' => 'docup.example']);

        $this->context = app(OrganisationContext::class);
        $this->context->spanAllOrganisations();

        $this->operator = User::query()->create([
            'name' => 'Operator',
            'email' => 'hosting-'.bin2hex(random_bytes(4)).'@example.test',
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

        $this->context->forget();

        $this->transport = new FakeTransport;
        $this->app->instance(Transport::class, $this->transport);
        $this->app->instance(DnsResolver::class, (new FakeDnsResolver)
            ->stable('github.com', ['140.82.121.4'])
            ->stable('api.github.com', ['140.82.121.6'])
            ->stable('gitlab.com', ['172.65.251.78']));
    }

    protected function tearDown(): void
    {
        $this->context->forget();

        parent::tearDown();
    }

    /** The whole of it: an account, its repositories, one connected, and its webhook. */
    public function test_an_account_leads_to_a_connected_repository_with_a_webhook(): void
    {
        $token = $this->mintFor($this->organisation());
        $account = $this->accountFor($token);

        $this->transport->json(self::LIST, [
            ['id' => 99, 'full_name' => 'acme/handbook', 'private' => true],
            ['id' => 100, 'full_name' => 'not a name'],
        ]);

        $listed = $this->withToken($token)
            ->getJson('/api/v3/repository-credentials/'.$account.'/repositories')
            ->assertOk()
            ->assertJsonPath('left_out', 1)
            ->assertJsonPath('next_cursor', null)
            ->json('data.0');

        $hooks = 'https://api.github.com/repos/acme/handbook/hooks';
        $this->transport->json($hooks.'?per_page=100', []);
        $this->transport->json($hooks, ['id' => 1], 201);

        $repository = $this->withToken($token)->postJson('/api/v3/repositories', [
            'url' => $listed['clone_url'],
            'provider_repo_id' => $listed['provider_repo_id'],
            'credential_id' => $account,
        ])->assertCreated()
            ->assertJsonPath('data.credential_id', $account)
            // §8.3.6: "automatic where the credential permits".
            ->assertJsonPath('data.webhook_state', 'provisioned')
            ->json('data.id');

        $this->assertSame(1, $this->transport->callsFor($hooks));

        $this->withToken($token)->postJson('/api/v3/repositories/'.$repository.'/webhook')
            ->assertOk()
            ->assertJsonPath('data.state', 'provisioned')
            ->assertJsonPath('data.reason', null)
            ->assertJsonPath('secret', null);

        $this->withToken($token)->getJson('/api/v3/repositories/'.$repository)
            ->assertOk()
            ->assertJsonPath('data.webhook_state', 'provisioned');

        // Connected again, it is the same repository and nothing is sent.
        $sent = count($this->transport->requests);
        $this->withToken($token)->postJson('/api/v3/repositories', [
            'url' => $listed['clone_url'], 'credential_id' => $account,
        ])->assertCreated()->assertJsonPath('data.id', $repository);
        $this->assertCount($sent, $this->transport->requests);
    }

    /** 🛑 §8.3.3: a credential is "never returned in any API or UI response". */
    public function test_the_token_never_comes_back(): void
    {
        $token = $this->mintFor($this->organisation());

        $stored = $this->withToken($token)->postJson('/api/v3/repository-credentials', [
            'provider' => 'github', 'name' => 'Handbook', 'token' => self::SECRET, 'username' => 'docup',
        ])->assertCreated()->assertJsonPath('data.host', 'github.com');

        $listed = $this->withToken($token)->getJson('/api/v3/repository-credentials')->assertOk()->assertJsonCount(1, 'data');

        foreach ([$stored, $listed] as $response) {
            $this->assertStringNotContainsString(self::SECRET, (string) $response->getContent());
        }
    }

    /** "MUST surface the exact manual steps where it does not" (§8.3.6). */
    public function test_manual_steps_come_with_the_secret_once(): void
    {
        $token = $this->mintFor($this->organisation());

        $repository = $this->withToken($token)
            ->postJson('/api/v3/repositories', ['url' => 'https://github.com/acme/public'])
            ->assertCreated()
            ->json('data.id');

        $path = '/api/v3/repositories/'.$repository.'/webhook';

        $first = $this->withToken($token)->postJson($path)
            ->assertOk()
            ->assertJsonPath('data.state', 'manual_required')
            ->assertJsonPath('data.reason', 'hosting.no_api_token')
            ->assertJsonPath('data.events', ['push', 'pull_request'])
            ->assertJsonPath('data.content_type', 'application/json');

        $this->assertStringStartsWith('https://docup.example/_/webhook/', (string) $first->json('data.url'));
        $this->assertSame(64, strlen((string) $first->json('secret')));

        $this->withToken($token)->postJson($path)->assertOk()->assertJsonPath('secret', null);

        $renewed = $this->withToken($token)->postJson($path, ['new_secret' => true])->assertOk()->json('secret');
        $this->assertIsString($renewed);
        $this->assertNotSame($first->json('secret'), $renewed);
    }

    /**
     * 🛑 RM-590 (§13.1): a GitLab repository's webhook can use GitLab's own
     * signing token, which signs the body and the delivery id, and keeps it
     * when the secret is replaced. Nothing could switch it on, so every
     * GitLab hook used the legacy token, which signs nothing.
     */
    public function test_a_gitlab_signing_token_switches_on_signed_webhooks(): void
    {
        $token = $this->mintFor($this->organisation());
        $repository = $this->withToken($token)
            ->postJson('/api/v3/repositories', ['url' => 'https://gitlab.com/acme/handbook', 'provider' => 'gitlab'])
            ->assertCreated()
            ->json('data.id');
        $path = '/api/v3/repositories/'.$repository.'/webhook';

        $this->withToken($token)->postJson($path, ['signing_token' => 'not-a-signing-token'])->assertStatus(422);

        // Joined at run time, as .gitleaks.toml asks of a new fixture: the published Standard Webhooks test vector's.
        $signing = 'whsec'.'_'.'MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw';

        $this->withToken($token)->postJson($path, ['signing_token' => $signing])
            ->assertOk()
            ->assertJsonPath('data.events', ['Push events', 'Tag push events', 'Merge request events']);

        $integration = WebhookIntegration::query()->where('repository_id', Uuid::toBytes((string) $repository))->sole();
        $this->assertSame(SignatureScheme::StandardWebhooks, $integration->scheme);
        $this->assertSame($signing, IntegrationSecrets::make()->open($integration)->reveal());

        // A new secret keeps the scheme, and is one a Standard Webhooks sender can use.
        $renewed = $this->withToken($token)->postJson($path, ['new_secret' => true])->assertOk()->json('secret');
        $this->assertSame(SignatureScheme::StandardWebhooks, $integration->refresh()->scheme, '🛑 a new secret put GitLab back on the legacy token');
        $this->assertNotNull(SignatureScheme::standardWebhooksKey((string) $renewed));
    }

    /** A provider's refusal is a 422 with its reason, and a sentence. */
    public function test_a_providers_refusal_is_answered_with_its_reason(): void
    {
        $token = $this->mintFor($this->organisation());
        $account = $this->accountFor($token);
        $this->transport->raw(self::LIST, '{}', 401);

        $this->withToken($token)->getJson('/api/v3/repository-credentials/'.$account.'/repositories')
            ->assertStatus(422)
            ->assertJsonPath('error', 'hosting.unauthorised')
            ->assertJsonPath('message', __('dashboard.repositories.reasons.unauthorised'));
    }

    /**
     * 🛑 RM-680 (§8.7): deleting a component detaches its sources, so its
     * repository can be disconnected at once. The source rows stayed live,
     * and the disconnect was refused as `source.still_in_use` for 30 days.
     */
    public function test_a_deleted_components_repository_can_be_disconnected(): void
    {
        $token = $this->mintFor($this->organisation(), [
            Capability::OrganisationView,
            Capability::OrganisationRepositoryManage,
            Capability::OrganisationComponentManage,
        ]);

        $repository = $this->withToken($token)->postJson('/api/v3/repositories', [
            'url' => 'https://github.com/acme/manual.git',
            'provider' => 'github',
        ])->assertCreated()->json('data.id');
        $component = $this->withToken($token)->postJson('/api/v3/components', ['key' => 'manual', 'name' => 'Manual'])
            ->assertCreated()->json('data.id');
        $this->withToken($token)->postJson('/api/v3/components/'.$component.'/sources', ['repository' => $repository])->assertCreated();

        $this->withToken($token)->deleteJson('/api/v3/components/'.$component)->assertNoContent();

        $this->withToken($token)->deleteJson('/api/v3/repositories/'.$repository)->assertNoContent();
    }

    /**
     * 🛑 Disconnecting a repository closes its open previews. Its pull
     * requests can send no closure afterwards, so they stayed public with
     * their files held for ever (RM-792, B18-15).
     */
    public function test_disconnecting_a_repository_closes_its_open_previews(): void
    {
        $organisation = $this->organisation();
        $token = $this->mintFor($organisation);

        $repository = $this->withToken($token)->postJson('/api/v3/repositories', [
            'url' => 'https://github.com/acme/previewed.git',
            'provider' => 'github',
        ])->assertCreated()->json('data.id');

        $preview = $this->context->withinOrganisation($organisation->id, function () use ($organisation, $repository): VersionPreview {
            $project = Project::query()->create(['slug' => 'previewed-'.bin2hex(random_bytes(3)), 'name' => 'Previewed', 'visibility' => 'public']);
            $versions = [];

            foreach (['main' => 'channel', 'pr-7' => 'preview'] as $slug => $kind) {
                $version = new ProjectVersion;
                $version->forceFill(['organisation_id' => $organisation->id, 'project_id' => $project->id, 'slug' => $slug, 'kind' => $kind, 'language' => 'en', 'visibility' => 'public', 'active' => true])->save();
                $versions[$kind] = $version;
            }

            $preview = new VersionPreview;
            $preview->forceFill([
                'organisation_id' => $organisation->id,
                'project_id' => $project->id,
                'project_version_id' => $versions['preview']->id,
                'base_version_id' => $versions['channel']->id,
                'repository_id' => Uuid::toBytes((string) $repository),
                'provider' => 'github',
                'repository_full_name' => 'acme/previewed',
                'number' => 7,
                'head_ref' => 'feature',
                'head_sha' => str_repeat('a', 40),
                'from_fork' => false,
                'state' => 'open',
            ])->save();

            return $preview;
        });

        $this->withToken($token)->deleteJson('/api/v3/repositories/'.$repository)->assertNoContent();

        $closed = $this->context->withinOrganisation($organisation->id, static fn (): ?VersionPreview => VersionPreview::query()->find($preview->id));
        $this->assertInstanceOf(VersionPreview::class, $closed);
        $this->assertSame('closed', $closed->state);
        $this->assertNotNull($closed->artifacts_purge_after, 'the purge window never started');
    }

    /** An account a repository still reads with stays until the repository has gone. */
    public function test_an_account_in_use_is_not_removed(): void
    {
        $token = $this->mintFor($this->organisation());
        $account = $this->accountFor($token);
        $path = '/api/v3/repository-credentials/'.$account;

        $repository = $this->withToken($token)->postJson('/api/v3/repositories', [
            'url' => 'https://github.com/acme/handbook', 'credential_id' => $account,
        ])->assertCreated()->json('data.id');

        $this->withToken($token)->deleteJson($path)->assertStatus(422)->assertJsonPath('error', 'source.account_in_use');

        $this->withToken($token)->deleteJson('/api/v3/repositories/'.$repository)->assertNoContent();
        $this->withToken($token)->deleteJson($path)->assertNoContent();
        $this->withToken($token)->getJson('/api/v3/repository-credentials')->assertOk()->assertJsonCount(0, 'data');
    }

    /** An owner is a name. Anything that could change the address asked is refused first. */
    public function test_a_malformed_owner_is_refused(): void
    {
        $token = $this->mintFor($this->organisation());
        $path = '/api/v3/repository-credentials/'.$this->accountFor($token).'/repositories';

        foreach (['acme%2F..%2Fuser', '..', 'acme%3Fpage%3D2'] as $owner) {
            $this->withToken($token)->getJson($path.'?owner='.$owner)->assertStatus(422)->assertJsonValidationErrorFor('owner');
        }

        $this->assertSame([], $this->transport->requests);
    }

    /** 🛑 Another organisation's account is not there: not to list from, connect with or remove. */
    public function test_another_organisations_account_is_not_found(): void
    {
        $theirs = $this->accountFor($this->mintFor($this->organisation()));
        $token = $this->mintFor($this->organisation());
        $path = '/api/v3/repository-credentials/'.$theirs;

        $this->withToken($token)->getJson($path.'/repositories')->assertNotFound();
        $this->withToken($token)->getJson($path.'/owners')->assertNotFound();
        $this->withToken($token)->deleteJson($path)->assertNotFound();
        $this->withToken($token)->postJson('/api/v3/repositories', [
            'url' => 'https://github.com/acme/handbook', 'credential_id' => $theirs,
        ])->assertNotFound();

        $this->assertSame([], $this->transport->requests);
        $this->context->spanAllOrganisations();
        $this->assertSame(0, Repository::query()->count());
    }

    /** Reading the list spends the organisation's token, so it needs the capability to manage. */
    public function test_a_read_only_token_reaches_none_of_it(): void
    {
        $organisation = $this->organisation();
        $account = $this->accountFor($this->mintFor($organisation));
        $token = $this->mintFor($organisation, [Capability::OrganisationView]);

        $this->withToken($token)->getJson('/api/v3/repository-credentials')->assertForbidden();
        $this->withToken($token)->getJson('/api/v3/repository-credentials/'.$account.'/owners')->assertForbidden();
        $this->withToken($token)->getJson('/api/v3/repository-credentials/'.$account.'/repositories')->assertForbidden();

        /*
         * And the writes, which only the reads stood for: storing and
         * deleting a credential, and asking for a webhook, which answers with
         * its secret (RM-769, B51-5).
         */
        $repository = $this->withToken($this->mintFor($organisation))
            ->postJson('/api/v3/repositories', ['url' => 'https://github.com/acme/read-only'])
            ->assertCreated()
            ->json('data.id');

        $this->withToken($token)->postJson('/api/v3/repository-credentials', [
            'provider' => 'github', 'name' => 'Sneaky', 'token' => self::SECRET,
        ])->assertForbidden();
        $this->withToken($token)->deleteJson('/api/v3/repository-credentials/'.$account)->assertForbidden();
        $this->withToken($token)->postJson('/api/v3/repositories/'.$repository.'/webhook')->assertForbidden();

        $this->assertNotNull(DB::table('repository_credentials')->where('id', Uuid::toBytes($account))->value('id'), 'the credential is still there');
    }

    /**
     * 🛑 git reads a credential a line at a time, so a token with a newline in
     * it could add a field of its own.
     *
     * @param  array<string, string>  $change
     */
    #[DataProvider('accountsThatAreRefused')]
    public function test_an_account_that_could_mislead_git_is_refused(array $change): void
    {
        $token = $this->mintFor($this->organisation());

        $this->withToken($token)->postJson('/api/v3/repository-credentials', [
            'provider' => 'github', 'name' => 'Handbook', 'token' => self::SECRET, ...$change,
        ])->assertStatus(422);

        $this->context->spanAllOrganisations();
        $this->assertSame(0, RepositoryCredential::query()->count());
    }

    /** @return iterable<string, array{0: array<string, string>}> */
    public static function accountsThatAreRefused(): iterable
    {
        yield 'a newline in the token' => [['token' => "abc\nhost=attacker.example"]];
        yield 'a newline in the username' => [['username' => "docup\nhost=attacker.example"]];
        yield 'a space in the token' => [['token' => 'two words']];
        yield 'a host with a path' => [['host' => 'github.com/attacker']];
        yield 'a host with a name in front' => [['host' => 'github.com@attacker.example']];
        yield 'a host with a port' => [['host' => 'git.example.org:8443']];
        yield 'a self-hosted server with no name' => [['provider' => 'gitea']];
        yield 'a provider nobody knows' => [['provider' => 'sourceforge']];
    }

    /** Bitbucket Cloud is one server, whatever the request says, and a server's name is stored in lower case. */
    public function test_the_server_is_settled_when_the_account_is_stored(): void
    {
        $token = $this->mintFor($this->organisation());
        $body = ['name' => 'An account', 'token' => self::SECRET, 'host' => 'Git.Example.org'];

        $this->withToken($token)->postJson('/api/v3/repository-credentials', ['provider' => 'bitbucket_cloud', ...$body])
            ->assertCreated()->assertJsonPath('data.host', 'bitbucket.org');
        $this->withToken($token)->postJson('/api/v3/repository-credentials', ['provider' => 'github', ...$body])
            ->assertCreated()->assertJsonPath('data.host', 'git.example.org');
    }

    /** The username given is the one git is sent. */
    public function test_a_username_is_kept_with_the_token(): void
    {
        $organisation = $this->organisation();
        $account = $this->withToken($this->mintFor($organisation))->postJson('/api/v3/repository-credentials', [
            'provider' => 'bitbucket_cloud', 'name' => 'Handbook', 'token' => self::SECRET, 'username' => 'docup',
        ])->assertCreated()->json('data.id');

        $this->context->for($organisation->id);
        $opened = app(CredentialVault::class)->open(RepositoryCredential::query()->whereUuid((string) $account)->sole());

        $this->assertSame('docup', $opened['username']->reveal());
        $this->assertSame(self::SECRET, $opened['token']->reveal());
    }

    private function accountFor(string $token): string
    {
        return (string) $this->withToken($token)->postJson('/api/v3/repository-credentials', [
            'provider' => 'github', 'name' => 'Handbook', 'token' => self::SECRET,
        ])->assertCreated()->json('data.id');
    }

    private function organisation(): Organisation
    {
        $this->context->spanAllOrganisations();

        return Organisation::query()->create([
            'slug' => 'hosting-'.bin2hex(random_bytes(4)),
            'name' => 'Hosting Co',
            'default_timezone' => 'UTC',
        ]);
    }

    /** @param  list<Capability>|null  $capabilities */
    private function mintFor(Organisation $organisation, ?array $capabilities = null): string
    {
        $this->context->for($organisation->id);

        [, $plaintext] = app(ApiTokens::class)->mint(
            user: $this->operator,
            organisation: $organisation,
            name: 'hosting-'.bin2hex(random_bytes(3)),
            capabilities: $capabilities ?? [Capability::OrganisationView, Capability::OrganisationRepositoryManage],
        );

        $this->context->forget();

        return $plaintext;
    }
}
