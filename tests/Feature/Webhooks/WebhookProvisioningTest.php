<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Webhooks;

use App\Auth\OrganisationContext;
use App\Credentials\CredentialKind;
use App\Credentials\CredentialVault;
use App\Egress\DnsResolver;
use App\Egress\Transport;
use App\Models\Organisation;
use App\Models\Repository;
use App\Models\WebhookIntegration;
use App\Source\Hosting\HostingRefused;
use App\Source\Hosting\HostingRejection;
use App\Source\Provider;
use App\Webhooks\IntegrationSecrets;
use App\Webhooks\WebhookProvisioner;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakeDnsResolver;
use Tests\Support\FakeTransport;
use Tests\TestCase;

/**
 * §8.3.6: "Webhook provisioning MUST be automatic where the credential permits,
 * MUST surface the exact manual steps where it does not, and MUST re-provision
 * idempotently without creating duplicates."
 */
final class WebhookProvisioningTest extends TestCase
{
    use DatabaseTransactions;

    private const string GITHUB = 'https://api.github.com/repos/acme/handbook/hooks';

    private const string GITHUB_LIST = self::GITHUB.'?per_page=100';

    private Organisation $organisation;

    private FakeTransport $transport;

    protected function setUp(): void
    {
        parent::setUp();

        config(['docup.origins.app' => 'docup.example']);

        app(OrganisationContext::class)->spanAllOrganisations();

        $this->organisation = Organisation::query()->create([
            'name' => 'Webhook Co',
            'slug' => 'webhook-'.bin2hex(random_bytes(4)),
        ]);

        app(OrganisationContext::class)->for($this->organisation->id);

        $this->transport = new FakeTransport;
        $this->app->instance(Transport::class, $this->transport);
        $this->app->instance(DnsResolver::class, (new FakeDnsResolver)
            ->stable('api.github.com', ['140.82.121.6'])
            ->stable('api.bitbucket.org', ['104.192.136.1'])
            ->stable('git.example.org', ['104.192.136.2']));
    }

    protected function tearDown(): void
    {
        app(OrganisationContext::class)->forget();

        parent::tearDown();
    }

    /** The credential permits it, so nobody has to do anything. */
    public function test_a_webhook_is_installed_where_the_credential_permits(): void
    {
        $this->transport->json(self::GITHUB_LIST, [
            ['id' => 5, 'config' => ['url' => 'https://ci.example/hook']],
            ['id' => 6, 'name' => 'something without an address'],
        ]);
        $this->transport->json(self::GITHUB, ['id' => 9], 201);

        $repository = $this->repository(Provider::GitHub, 'github.com');
        $setup = $this->provisioner()->provision($repository);

        $this->assertSame('provisioned', $setup->state);
        $this->assertNull($setup->refusal);
        $this->assertNull($setup->secret, 'nobody has to paste a secret that is already in place');

        $integration = $this->integrationOf($repository);
        $this->assertSame('https://docup.example/_/webhook/'.$integration->uuid, $setup->address);

        $sent = $this->sent(1);
        $this->assertSame('POST', $sent['method']);
        $this->assertSame('web', $sent['body']['name']);
        $this->assertTrue($sent['body']['active']);
        $this->assertSame(['push', 'pull_request'], $sent['body']['events']);
        $this->assertSame([
            'url' => $setup->address,
            'content_type' => 'json',
            'secret' => IntegrationSecrets::make()->open($integration)->reveal(),
            'insecure_ssl' => '0',
        ], $sent['body']['config']);

        $repository->refresh();
        $this->assertSame('provisioned', $repository->webhook_state);
        $this->assertNotNull($repository->webhook_checked_at);

        $event = DB::table('audit_events')->where('action', 'webhook.setup')->where('subject_id', $repository->id)->sole();
        $this->assertStringNotContainsString($sent['body']['config']['secret'], (string) json_encode($event));
    }

    /**
     * 🛑 "MUST re-provision idempotently without creating duplicates." The
     * second run finds the first one's webhook, edits it and keeps its secret.
     */
    public function test_running_it_again_updates_the_same_webhook(): void
    {
        $this->transport->json(self::GITHUB_LIST, []);
        $this->transport->json(self::GITHUB, ['id' => 9], 201);

        $repository = $this->repository(Provider::GitHub, 'github.com');
        $first = $this->provisioner()->provision($repository);

        $this->transport->json(self::GITHUB_LIST, [['id' => 9, 'config' => ['url' => $first->address]]]);
        $this->transport->json(self::GITHUB.'/9', ['id' => 9]);
        $second = $this->provisioner()->provision($repository);

        $this->assertSame('provisioned', $second->state);
        $this->assertSame($first->address, $second->address);
        $this->assertSame(1, $this->transport->callsFor(self::GITHUB), 'a second webhook was added');
        $this->assertSame('PATCH', $this->sent(3)['method']);
        $this->assertArrayNotHasKey('name', $this->sent(3)['body']);
        $this->assertSame($this->sent(1)['body']['config']['secret'], $this->sent(3)['body']['config']['secret']);
        $this->assertSame(1, WebhookIntegration::query()->where('repository_id', $repository->id)->count());
    }

    /** A new secret is made when it is asked for, and the provider is given it. */
    public function test_a_new_secret_replaces_the_providers(): void
    {
        $this->transport->json(self::GITHUB_LIST, []);
        $this->transport->json(self::GITHUB, ['id' => 9], 201);

        $repository = $this->repository(Provider::GitHub, 'github.com');
        $first = $this->provisioner()->provision($repository);

        $this->transport->json(self::GITHUB_LIST, [['id' => 9, 'config' => ['url' => $first->address]]]);
        $this->transport->json(self::GITHUB.'/9', ['id' => 9]);
        $this->provisioner()->provision($repository, newSecret: true);

        $now = $this->sent(3)['body']['config']['secret'];
        $this->assertNotSame($this->sent(1)['body']['config']['secret'], $now);
        $this->assertSame($now, IntegrationSecrets::make()->open($this->integrationOf($repository))->reveal());
    }

    /**
     * 🛑 RM-581: an integration made while the repository was `generic` is
     * made again for the provider it turned out to be, so DocUp expects the
     * signature that provider sends.
     */
    public function test_an_integration_made_for_another_provider_is_made_again(): void
    {
        $this->transport->json(self::GITHUB_LIST, []);
        $this->transport->json(self::GITHUB, ['id' => 9], 201);

        $repository = $this->repository(Provider::GitHub, 'github.com');
        $first = $this->provisioner()->provision($repository);
        $this->integrationOf($repository)->forceFill(['provider' => Provider::Generic->value])->save();

        $this->transport->json(self::GITHUB_LIST, [['id' => 9, 'config' => ['url' => $first->address]]]);
        $this->transport->json(self::GITHUB.'/9', ['id' => 9]);
        $this->provisioner()->provision($repository);

        $integration = $this->integrationOf($repository);
        $this->assertSame(Provider::GitHub, $integration->provider);
        $this->assertNotSame($this->sent(1)['body']['config']['secret'], $this->sent(3)['body']['config']['secret'], 'the generic-era secret was kept');
    }

    /**
     * "MUST surface the exact manual steps where it does not": the address,
     * the events and the secret, which is shown this once.
     */
    public function test_a_credential_without_the_permission_gets_the_manual_steps(): void
    {
        $this->transport->json(self::GITHUB_LIST, ['message' => 'Not Found'], 404);

        $repository = $this->repository(Provider::GitHub, 'github.com');
        $setup = $this->provisioner()->provision($repository);

        $this->assertSame('manual_required', $setup->state);
        $this->assertSame(HostingRejection::Forbidden, $setup->refusal);
        $this->assertSame(['push', 'pull_request'], $setup->events);
        $this->assertSame(
            IntegrationSecrets::make()->open($this->integrationOf($repository))->reveal(),
            $setup->secret?->reveal(),
        );
        $this->assertSame('manual_required', $repository->refresh()->webhook_state);

        // 🛑 Asked again, the steps are the same and the secret is not shown.
        $again = $this->provisioner()->provision($repository);
        $this->assertSame($setup->address, $again->address);
        $this->assertNull($again->secret);
    }

    /** A public repository connected with no credential still gets its steps. */
    public function test_no_credential_means_manual_steps_and_no_request(): void
    {
        $repository = $this->repository(Provider::GitHub, 'github.com', withCredential: false);
        $setup = $this->provisioner()->provision($repository);

        $this->assertSame('manual_required', $setup->state);
        $this->assertSame(HostingRejection::NoApiToken, $setup->refusal);
        $this->assertNotNull($setup->secret);
        $this->assertSame([], $this->transport->requests);
    }

    /**
     * 🛑 RM-588 (§8.3.6): the steps for a webhook made by hand name its
     * events, the tag event included, on every provider DocUp can name them
     * for. GitLab, Gitea and Forgejo got none, so a GitLab hook was made
     * without tag pushes and no tag ever became a version.
     */
    public function test_hand_made_webhook_steps_name_the_tag_event(): void
    {
        foreach ([[Provider::GitLab, 'Tag push events'], [Provider::Gitea, 'Create'], [Provider::Forgejo, 'Create']] as [$provider, $tagEvent]) {
            $setup = $this->provisioner()->provision($this->repository($provider, $provider->value.'.acme.test', 'acme/'.$provider->value));

            $this->assertSame('manual_required', $setup->state);
            $this->assertContains($tagEvent, $setup->events, '🛑 '.$provider->value.'\'s steps leave out the event a tag arrives by');
        }
    }

    /** What is worth trying again says `failed`, with the reason. */
    #[DataProvider('troubleThatPasses')]
    public function test_trouble_at_the_provider_is_a_failure_and_not_homework(int $status, HostingRejection $expected): void
    {
        $this->transport->json(self::GITHUB_LIST, []);
        $this->transport->raw(self::GITHUB, '{}', $status);

        $repository = $this->repository(Provider::GitHub, 'github.com');
        $setup = $this->provisioner()->provision($repository);

        $this->assertSame('failed', $setup->state);
        $this->assertSame($expected, $setup->refusal);
        $this->assertSame('failed', $repository->refresh()->webhook_state);
    }

    /** @return iterable<string, array{0: int, 1: HostingRejection}> */
    public static function troubleThatPasses(): iterable
    {
        yield 'too many requests' => [429, HostingRejection::RateLimited];
        yield 'the provider is down' => [503, HostingRejection::UnexpectedAnswer];
        yield 'an address the provider cannot reach' => [422, HostingRejection::Rejected];
    }

    /** 🛑 A list that cannot be read is not an empty one: adding a webhook then could add a second. */
    public function test_an_unreadable_list_adds_nothing(): void
    {
        $this->transport->json(self::GITHUB_LIST, ['hooks' => 'elsewhere']);
        $this->transport->json(self::GITHUB, ['id' => 9], 201);

        $setup = $this->provisioner()->provision($this->repository(Provider::GitHub, 'github.com'));

        $this->assertSame('failed', $setup->state);
        $this->assertSame(0, $this->transport->callsFor(self::GITHUB));
    }

    /** Bitbucket Cloud's own document, events and verb. */
    public function test_bitbucket_cloud_is_sent_its_own_document(): void
    {
        $hooks = 'https://api.bitbucket.org/2.0/repositories/acme/handbook/hooks';
        $this->transport->json($hooks.'?pagelen=100', ['values' => []]);
        $this->transport->json($hooks, ['uuid' => '{aa}'], 201);

        $repository = $this->repository(Provider::BitbucketCloud, 'bitbucket.org');
        $setup = $this->provisioner()->provision($repository);

        $this->assertSame('provisioned', $setup->state);
        $body = $this->sent(1)['body'];
        $this->assertSame($setup->address, $body['url']);
        $this->assertTrue($body['active']);
        $this->assertSame('DocUp', $body['description']);
        $this->assertNotSame('', $body['secret']);
        $this->assertSame(
            ['repo:push', 'pullrequest:created', 'pullrequest:updated', 'pullrequest:fulfilled', 'pullrequest:rejected'],
            $body['events'],
        );

        $this->transport->json($hooks.'?pagelen=100', ['values' => [['uuid' => '{aa}', 'url' => $setup->address]]]);
        $this->transport->json($hooks.'/%7Baa%7D', ['uuid' => '{aa}']);

        $this->assertSame('provisioned', $this->provisioner()->provision($repository)->state);
        $this->assertSame('PUT', $this->sent(3)['method']);
    }

    /** Bitbucket Server's, for a repository cloned from `/scm/`. */
    public function test_bitbucket_server_is_sent_its_own_document(): void
    {
        $hooks = 'https://git.example.org/rest/api/1.0/projects/DOCS/repos/handbook/webhooks';
        $this->transport->json($hooks.'?limit=100', ['values' => []]);
        $this->transport->json($hooks, ['id' => 3], 201);

        $repository = $this->repository(Provider::BitbucketServer, 'git.example.org', 'scm/DOCS/handbook');
        $setup = $this->provisioner()->provision($repository);

        $this->assertSame('provisioned', $setup->state);
        $body = $this->sent(1)['body'];
        $this->assertSame($setup->address, $body['url']);
        $this->assertNotSame('', $body['configuration']['secret']);
        $this->assertContains('repo:refs_changed', $body['events']);

        $this->transport->json($hooks.'?limit=100', ['values' => [['id' => 3, 'url' => $setup->address]]]);
        $this->transport->json($hooks.'/3', ['id' => 3]);

        $this->assertSame('provisioned', $this->provisioner()->provision($repository)->state);
        $this->assertSame('PUT', $this->sent(3)['method']);
    }

    /** 🛑 Two people at once: the second is told, and no second webhook is added. */
    public function test_two_at_once_is_refused(): void
    {
        $repository = $this->repository(Provider::GitHub, 'github.com');
        $lock = Cache::lock('webhook:provision:'.$repository->uuid, 60);
        $this->assertTrue($lock->get());

        try {
            $this->provisioner()->provision($repository);
            $this->fail('the second set-up ran beside the first');
        } catch (HostingRefused $refused) {
            $this->assertSame(HostingRejection::Busy, $refused->rejection);
        } finally {
            $lock->release();
        }

        $this->assertSame(0, WebhookIntegration::query()->where('repository_id', $repository->id)->count());

        // The lock is let go afterwards, whatever the outcome.
        $this->provisioner()->provision($repository);
        $this->assertSame('manual_required', $this->provisioner()->provision($repository)->state);
    }

    private function provisioner(): WebhookProvisioner
    {
        return app(WebhookProvisioner::class);
    }

    private function integrationOf(Repository $repository): WebhookIntegration
    {
        return WebhookIntegration::query()->where('repository_id', $repository->id)->sole();
    }

    /** @return array{method: string, body: array<string, mixed>} */
    private function sent(int $index): array
    {
        $request = $this->transport->requests[$index];

        return ['method' => $request['method'], 'body' => (array) json_decode((string) $request['body'], true)];
    }

    private function repository(Provider $provider, string $host, string $path = 'acme/handbook', bool $withCredential = true): Repository
    {
        $repository = new Repository;
        $repository->organisation_id = $this->organisation->id;
        $repository->provider = $provider;
        $repository->provider_host = $host;
        $repository->normalised_url = $host.'/'.$path;
        $repository->clone_url = 'https://'.$host.'/'.$path;

        if ($withCredential) {
            $repository->credential_id = app(CredentialVault::class)->store(
                $this->organisation->id,
                CredentialKind::PersonalAccessToken,
                $provider,
                $host,
                'A token',
                ['token' => 'test-token-for-a-webhook'],
            )->id;
        }

        $repository->save();

        return $repository;
    }
}
