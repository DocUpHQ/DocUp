<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Source;

use App\Auth\OrganisationContext;
use App\Auth\Role;
use App\Auth\SessionStamps;
use App\Credentials\CredentialKind;
use App\Credentials\CredentialVault;
use App\Egress\DnsResolver;
use App\Egress\Transport;
use App\Models\Organisation;
use App\Models\Repository;
use App\Models\RepositoryCredential;
use App\Models\User;
use App\Models\WebhookIntegration;
use App\Source\Provider;
use App\Support\Uuid;
use App\Webhooks\IntegrationSecrets;
use App\Webhooks\SignatureScheme;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Tests\Support\FakeDnsResolver;
use Tests\Support\FakeTransport;
use Tests\TestCase;

/**
 * The dashboard's repositories page (§8.3.3, §8.3.6, §8.3.7; RM-39).
 *
 * It calls the services the API calls, which have their own tests. These are
 * about who may reach it, what it is told, and what it must never be told.
 */
final class RepositoriesPageTest extends TestCase
{
    use DatabaseTransactions;

    private const string SECRET = 'test-token-that-must-not-come-back';

    private const string LIST = 'https://api.github.com/user/repos?sort=full_name&per_page=30&page=1';

    private const string OWNERS = 'https://api.github.com/user/orgs?per_page=100';

    private OrganisationContext $context;

    private Organisation $organisation;

    private FakeTransport $transport;

    private string $page;

    protected function setUp(): void
    {
        parent::setUp();

        config(['docup.origins.app' => 'docup.example']);

        $this->context = app(OrganisationContext::class);
        $this->organisation = $this->organisation();
        $this->page = '/o/'.$this->organisation->slug.'/repositories';

        $this->transport = new FakeTransport;
        $this->app->instance(Transport::class, $this->transport);
        $this->app->instance(DnsResolver::class, (new FakeDnsResolver)
            ->stable('github.com', ['140.82.121.4'])
            ->stable('api.github.com', ['140.82.121.6']));
    }

    protected function tearDown(): void
    {
        $this->context->forget();

        parent::tearDown();
    }

    /** 🛑 A member without the capability is told nothing, and the project list does not point there. */
    public function test_a_member_who_cannot_manage_repositories_gets_a_404(): void
    {
        $this->signedInAs(Role::OrgMember);

        $this->get($this->page)->assertNotFound();
        $this->post($this->page, ['url' => 'https://github.com/acme/handbook'])->assertNotFound();

        $this->get('/o/'.$this->organisation->slug.'/projects')
            ->assertOk()
            ->assertInertia(static fn (AssertableInertia $page): AssertableInertia => $page->where('can_manage_repositories', false));

        $this->assertSame(0, $this->repositories());
    }

    /** §8.1.7: connecting a repository publishes nothing while building is off, and the page says so. */
    public function test_the_page_is_told_whether_this_installation_builds(): void
    {
        $this->signedInAs(Role::OrgAdmin);

        foreach ([false, true] as $builds) {
            config()->set('builds.enabled', $builds);

            $this->get($this->page)
                ->assertOk()
                ->assertInertia(static fn (AssertableInertia $page): AssertableInertia => $page->where('builds_enabled', $builds));
        }
    }

    /** §8.13.5: a stored token reads private source for as long as it lives. */
    public function test_a_change_asks_for_the_password_again(): void
    {
        $this->signedInAs(Role::OrgAdmin, confirmedAt: now()->subHour()->getTimestamp());

        $this->post('/o/'.$this->organisation->slug.'/source-accounts', [
            'provider' => 'github', 'name' => 'Handbook', 'token' => self::SECRET,
        ])->assertRedirect();

        $this->assertSame(0, $this->accounts());
    }

    /** Connect an account, choose from its list, and the webhook is set up with it. */
    public function test_an_administrator_connects_an_account_and_one_of_its_repositories(): void
    {
        $this->signedInAs(Role::OrgAdmin);

        $this->get('/o/'.$this->organisation->slug.'/projects')
            ->assertInertia(static fn (AssertableInertia $page): AssertableInertia => $page->where('can_manage_repositories', true));

        $this->post('/o/'.$this->organisation->slug.'/source-accounts', [
            'provider' => 'github', 'name' => 'Handbook', 'token' => self::SECRET,
        ])->assertRedirect()->assertSessionHasNoErrors()->assertSessionHas('status', 'connection_added');

        $account = $this->account();

        $this->transport->json(self::OWNERS, [['login' => 'acme']]);
        $this->transport->json(self::LIST, [['id' => 99, 'full_name' => 'acme/handbook', 'private' => true]]);

        $listed = $this->get($this->page.'?account='.$account->uuid)->assertOk();
        $this->assertStringNotContainsString(self::SECRET, (string) $listed->getContent());
        $listed->assertInertia(static fn (AssertableInertia $page): AssertableInertia => $page
            ->component('Organisations/Repositories')
            ->where('accounts.0.name', 'Handbook')
            ->where('accounts.0.can_browse', true)
            ->where('browse.owners', ['acme'])
            ->where('browse.repositories.0.name', 'acme/handbook')
            ->where('browse.repositories.0.connected', false)
            ->where('browse.refusal', null));

        $hooks = 'https://api.github.com/repos/acme/handbook/hooks';
        $this->transport->json($hooks.'?per_page=100', []);
        $this->transport->json($hooks, ['id' => 1], 201);

        $this->post($this->page, [
            'url' => 'https://github.com/acme/handbook', 'provider_repo_id' => '99', 'account' => $account->uuid,
        ])->assertRedirect()->assertSessionHasNoErrors()->assertSessionHas('status', 'repository_connected');

        $this->get($this->page.'?account='.$account->uuid)
            ->assertInertia(static fn (AssertableInertia $page): AssertableInertia => $page
                ->where('repositories.0.webhook_state', 'provisioned')
                ->where('browse.repositories.0.connected', true));
    }

    /** 🛑 §8.3.6's manual steps, with the secret on one page view and no later one. */
    public function test_the_webhook_secret_is_shown_on_one_page_view(): void
    {
        $this->signedInAs(Role::OrgAdmin);
        $this->post($this->page, ['url' => 'https://github.com/acme/public'])->assertSessionHasNoErrors();

        $this->from($this->page)
            ->post($this->page.'/'.$this->repository()->uuid.'/webhook')
            ->assertRedirect($this->page);

        // RM-694 (§8.13.6): flash data, which Inertia keeps out of history; never a prop.
        $this->get($this->page)->assertInertia(static function (AssertableInertia $page): AssertableInertia {
            $secret = $page->toArray()['flash']['webhook']['secret'] ?? null;
            self::assertTrue(is_string($secret) && strlen($secret) === 64, 'the steps carry no 64-character secret');

            return $page
                ->hasFlash('webhook.state', 'manual_required')
                ->hasFlash('webhook.reason', __('dashboard.repositories.reasons.no_api_token'))
                ->hasFlash('webhook.events', ['push', 'pull_request'])
                ->hasFlash('webhook.content_type', 'application/json')
                ->missing('webhook');
        });

        $this->get($this->page)->assertInertia(static fn (AssertableInertia $page): AssertableInertia => $page->missingFlash('webhook'));
    }

    /**
     * 🛑 RM-822 (§13.1): GitLab's signing token, from the page, kept as the
     * API keeps it, so a GitLab webhook need not stay on the legacy token,
     * which signs nothing. Anything but a signing token is refused in words.
     */
    public function test_a_gitlab_signing_token_is_taken_from_the_page(): void
    {
        $this->app->instance(DnsResolver::class, (new FakeDnsResolver)->stable('gitlab.com', ['172.65.251.78']));
        $this->signedInAs(Role::OrgAdmin);
        $this->post($this->page, ['url' => 'https://gitlab.com/acme/handbook'])->assertSessionHasNoErrors();
        $gitlab = $this->repository();
        $webhook = $this->page.'/'.$gitlab->uuid.'/webhook';

        $this->from($this->page)->post($webhook)->assertRedirect($this->page);
        $this->get($this->page)->assertInertia(static fn (AssertableInertia $page): AssertableInertia => $page
            ->hasFlash('webhook.provider', 'gitlab')
            ->hasFlash('webhook.id', $gitlab->uuid));

        $this->from($this->page)->post($webhook, ['signing_token' => 'not-a-signing-token'])
            ->assertSessionHasErrors(['signing_token' => __('dashboard.repositories.signing_token_refused')]);

        // Joined at run time, as .gitleaks.toml asks of a new fixture: the published Standard Webhooks test vector's.
        $signing = 'whsec'.'_'.'MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw';

        $this->from($this->page)->post($webhook, ['signing_token' => ' '.$signing.' '])
            ->assertRedirect($this->page)
            ->assertSessionHas('status', 'signing_token_saved');

        $this->context->for($this->organisation->id);
        $integration = WebhookIntegration::query()->where('repository_id', $gitlab->id)->sole();
        $this->assertSame(SignatureScheme::StandardWebhooks, $integration->scheme);
        $this->assertSame($signing, IntegrationSecrets::make()->open($integration)->reveal(), 'stored as pasted, less the spaces');
    }

    /** A repository that is not GitLab's takes no signing token, and keeps the secret it has. */
    public function test_only_a_gitlab_repository_takes_a_signing_token(): void
    {
        $this->signedInAs(Role::OrgAdmin);
        $this->post($this->page, ['url' => 'https://github.com/acme/public'])->assertSessionHasNoErrors();
        $github = $this->repository();

        $this->from($this->page)->post($this->page.'/'.$github->uuid.'/webhook', ['signing_token' => 'whsec'.'_'.'MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw'])
            ->assertSessionHasErrors(['signing_token' => __('dashboard.repositories.signing_token_refused')]);

        $this->context->for($this->organisation->id);
        $this->assertSame(0, WebhookIntegration::query()->where('repository_id', $github->id)->where('scheme', SignatureScheme::StandardWebhooks->value)->count());
    }

    /** A provider that refuses leaves a page that can still remove the account. */
    public function test_a_refusal_is_shown_on_the_page(): void
    {
        $this->signedInAs(Role::OrgAdmin);
        $account = $this->anAccount($this->organisation);
        $this->transport->raw(self::OWNERS, '{}', 403);
        $this->transport->raw(self::LIST, '{}', 401);

        $this->get($this->page.'?account='.$account->uuid)
            ->assertOk()
            ->assertInertia(static fn (AssertableInertia $page): AssertableInertia => $page
                ->where('browse.owners', null)
                ->where('browse.needs_owner', false)
                ->where('browse.repositories', null)
                ->where('browse.refusal', __('dashboard.repositories.reasons.unauthorised')));

        $this->delete('/o/'.$this->organisation->slug.'/source-accounts/'.$account->uuid)
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status', 'connection_removed');
        $this->assertSame(0, $this->accounts());
    }

    /** A typed name or page that could not be one is refused on the page, and not asked about. */
    public function test_a_malformed_owner_or_page_is_never_sent(): void
    {
        $this->signedInAs(Role::OrgAdmin);
        $account = $this->anAccount($this->organisation);
        $this->transport->json(self::OWNERS, []);

        foreach (['owner=acme%2F..%2Fuser', 'owner[]=acme', 'cursor=-1', 'cursor=10000'] as $query) {
            $this->get($this->page.'?account='.$account->uuid.'&'.$query)
                ->assertOk()
                ->assertInertia(static fn (AssertableInertia $page): AssertableInertia => $page
                    ->where('browse.needs_owner', false)
                    ->where('browse.owner', null)
                    ->where('browse.repositories', null)
                    ->where('browse.refusal', __('dashboard.repositories.reasons.bad_request')));
        }

        $this->assertSame([self::OWNERS], array_values(array_unique(array_column($this->transport->requests, 'url'))));
    }

    /** An address DocUp will not fetch from, and an account still in use, each say why. */
    public function test_refusals_come_back_as_errors(): void
    {
        $this->signedInAs(Role::OrgAdmin);
        $account = $this->anAccount($this->organisation);

        $this->post($this->page, ['url' => 'file:///etc/passwd'])->assertSessionHasErrors('url');
        $this->assertSame(0, $this->repositories());

        $this->post($this->page, ['url' => 'https://github.com/acme/handbook', 'account' => $account->uuid])->assertSessionHasNoErrors();
        $this->delete('/o/'.$this->organisation->slug.'/source-accounts/'.$account->uuid)->assertSessionHasErrors('account');
        $this->assertSame(1, $this->accounts());
    }

    /** 🛑 Another organisation's account and repository are not there. */
    public function test_another_organisations_rows_are_not_found(): void
    {
        $this->signedInAs(Role::OrgAdmin);
        $theirs = $this->organisation();
        $account = $this->anAccount($theirs);

        $this->context->for($theirs->id);
        $repository = new Repository;
        $repository->forceFill([
            'organisation_id' => $theirs->id,
            'provider' => Provider::GitHub,
            'provider_host' => 'github.com',
            'provider_repo_id' => '1',
            'normalised_url' => 'github.com/theirs/private',
            'clone_url' => 'https://github.com/theirs/private',
        ])->save();
        $this->context->forget();

        $this->get($this->page.'?account='.$account->uuid)
            ->assertOk()
            ->assertInertia(static fn (AssertableInertia $page): AssertableInertia => $page
                ->where('accounts', [])
                ->where('repositories', [])
                ->where('browse', null));
        $this->post($this->page, ['url' => 'https://github.com/acme/handbook', 'account' => $account->uuid])->assertNotFound();
        $this->post($this->page.'/'.$repository->uuid.'/webhook')->assertNotFound();
        $this->delete('/o/'.$this->organisation->slug.'/source-accounts/'.$account->uuid)->assertNotFound();

        $this->assertSame([], $this->transport->requests);
    }

    private function signedInAs(Role $role, ?int $confirmedAt = null): void
    {
        $user = User::factory()->create();

        DB::table('role_assignments')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'subject_type' => 'user',
            'subject_id' => $user->id,
            'scope_type' => 'organisation',
            'scope_id' => $this->organisation->id,
            'role' => $role->value,
            'source' => 'manual',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $stamps = SessionStamps::fresh();

        if ($confirmedAt !== null) {
            $stamps[SessionStamps::CONFIRMED_AT] = $confirmedAt;
        }

        $this->actingAs($user)->withSession($stamps);
    }

    private function organisation(): Organisation
    {
        $this->context->spanAllOrganisations();
        $organisation = Organisation::query()->create([
            'slug' => 'repositories-'.bin2hex(random_bytes(4)),
            'name' => 'Repositories Co',
        ]);
        $this->context->forget();

        return $organisation;
    }

    private function anAccount(Organisation $organisation): RepositoryCredential
    {
        $this->context->for($organisation->id);
        $account = app(CredentialVault::class)->store(
            $organisation->id,
            CredentialKind::PersonalAccessToken,
            Provider::GitHub,
            'github.com',
            'Handbook',
            ['token' => self::SECRET],
        );
        $this->context->forget();

        return $account;
    }

    private function account(): RepositoryCredential
    {
        $this->context->for($this->organisation->id);

        return RepositoryCredential::query()->sole();
    }

    private function repository(): Repository
    {
        $this->context->for($this->organisation->id);

        return Repository::query()->sole();
    }

    private function accounts(): int
    {
        $this->context->for($this->organisation->id);

        return RepositoryCredential::query()->count();
    }

    private function repositories(): int
    {
        $this->context->for($this->organisation->id);

        return Repository::query()->count();
    }
}
