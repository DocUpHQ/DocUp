<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Organisations;

use App\Auth\OrganisationContext;
use App\Auth\Role;
use App\Auth\SessionStamps;
use App\Models\Organisation;
use App\Models\User;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use App\Notifications\NotificationEvent;
use App\Projects\RefusalWording;
use App\Support\Uuid;
use App\Webhooks\Outgoing\EndpointRejection;
use App\Webhooks\Outgoing\Endpoints;
use App\Webhooks\Outgoing\WebhookShape;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * The organisation's outgoing webhooks in the dashboard (§8.19.4; §17 P48
 * D3, RM-320).
 *
 * Read with `organisation.view`; every change, the replay included, with
 * `organisation.webhook.manage`, as the API splits them. These hold that
 * split, 404 for everyone else (§8.2.2), the signing secret shown once, a
 * hook address kept from somebody who may only read, and a replay only of a
 * delivery that gave up.
 */
final class WebhooksPageTest extends TestCase
{
    use DatabaseTransactions;

    /** A Slack incoming-hook address: its path is the credential. */
    private const HOOK = 'https://hooks.slack.test/services/T000/B000/made-up-path';

    private Organisation $organisation;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $context = app(OrganisationContext::class);
        $context->spanAllOrganisations();
        $this->organisation = Organisation::query()->create(['name' => 'Hooks Co', 'slug' => 'hooks-'.bin2hex(random_bytes(4))]);
        $context->forget();

        $this->admin = User::factory()->create();
        $this->grant($this->admin, Role::OrgAdmin);
    }

    protected function tearDown(): void
    {
        app(OrganisationContext::class)->forget();

        parent::tearDown();
    }

    /**
     * 🛑 A member reads the list and is offered no change; a hook's address
     * is shown to them as its host only, and no change of theirs reaches it.
     */
    public function test_a_member_reads_the_host_and_changes_nothing(): void
    {
        $endpoint = $this->endpoint(self::HOOK, WebhookShape::Slack);
        $member = User::factory()->create();
        $this->grant($member, Role::OrgMember);

        $page = $this->actingAs($member)->get($this->url())->assertOk();
        $this->assertStringNotContainsString('made-up-path', (string) $page->getContent());
        $page->assertInertia(fn (AssertableInertia $p): AssertableInertia => $p
            ->component('Organisations/Webhooks')
            ->where('endpoints.0.url', 'hooks.slack.test')
            ->where('endpoints.0.events', ['A build failed'])
            ->where('events', [])
            ->where('may', ['manage' => false]));

        $this->actingAs($member)->get($this->url('/'.$endpoint->uuid))->assertOk()
            ->assertInertia(fn (AssertableInertia $p): AssertableInertia => $p->where('endpoint.url', 'hooks.slack.test'));

        $this->actingAs($member)->post($this->url(), ['url' => 'https://receiver.test/', 'events' => ['build.failed'], 'shape' => 'docup'])->assertNotFound();
        $this->actingAs($member)->patch($this->url('/'.$endpoint->uuid), ['state' => 'disabled'])->assertNotFound();
        $this->actingAs($member)->post($this->url('/'.$endpoint->uuid.'/secret'))->assertNotFound();
        $this->actingAs($member)->delete($this->url('/'.$endpoint->uuid))->assertNotFound();
        $this->assertSame('active', $endpoint->refresh()->state);
    }

    /** 🛑 §8.2.2: somebody from elsewhere, and another organisation's endpoint, are 404. */
    public function test_strangers_and_other_organisations_endpoints_are_not_found(): void
    {
        $this->actingAs(User::factory()->create())->get($this->url())->assertNotFound();

        $context = app(OrganisationContext::class);
        $context->spanAllOrganisations();
        $elsewhere = Organisation::query()->create(['name' => 'Else', 'slug' => 'else-'.bin2hex(random_bytes(4))]);
        $context->forget();
        [$theirs] = app(Endpoints::class)->create(organisationId: $elsewhere->id, url: 'https://theirs.test/', events: ['build.failed']);

        $this->actingAs($this->admin)->get($this->url('/'.$theirs->uuid))->assertNotFound();
        $this->actingAs($this->admin)->delete($this->url('/'.$theirs->uuid))->assertNotFound();
    }

    /**
     * 🛑 §8.19.4: the signing secret is shown on the one page the form
     * returns to, and on no later one; only its encrypted copy is stored.
     */
    public function test_a_new_endpoint_shows_its_secret_once(): void
    {
        $response = $this->actingAs($this->admin)->from($this->url())->post($this->url(), [
            'url' => 'https://receiver.test/docup',
            'label' => 'Release bot',
            'events' => ['build.failed', 'build.recovered'],
            'shape' => 'docup',
            'project' => '',
        ]);

        $endpoint = WebhookEndpoint::query()->withoutGlobalScopes()->where('url', 'https://receiver.test/docup')->sole();
        $response->assertRedirect($this->url('/'.$endpoint->uuid))->assertSessionHas('status', 'created');
        $this->assertSame(['build.failed', 'build.recovered'], $endpoint->events);

        $secret = '';
        $this->actingAs($this->admin)->get($this->url('/'.$endpoint->uuid))->assertInertia(
            function (AssertableInertia $p) use (&$secret): AssertableInertia {
                $secret = (string) ($p->toArray()['flash']['secret'] ?? '');

                // RM-694 (§8.13.6): flash data, which Inertia keeps out of history; never a prop.
                return $p->missing('secret')->where('endpoint.url', 'https://receiver.test/docup')->where('endpoint.label', 'Release bot');
            },
        );
        $this->assertGreaterThan(20, strlen($secret));

        $later = $this->actingAs($this->admin)->get($this->url('/'.$endpoint->uuid))->assertOk();
        $this->assertStringNotContainsString($secret, (string) $later->getContent());
        $this->assertFalse(DB::table('webhook_endpoints')->where('id', $endpoint->id)->get()->contains(
            static fn (object $row): bool => in_array($secret, array_map(static fn (mixed $v): string => is_scalar($v) ? (string) $v : '', (array) $row), true),
        ));
    }

    /** Refusals from the endpoint rules are worded, and nothing is stored. */
    public function test_an_unusable_address_is_refused_in_words(): void
    {
        $this->actingAs($this->admin)->from($this->url())->post($this->url(), [
            'url' => 'http://receiver.test/',
            'events' => ['build.failed'],
            'shape' => 'docup',
        ])->assertSessionHasErrors(['webhook' => RefusalWording::webhook('webhook.endpoint_url_scheme_unsupported')]);

        $this->assertFalse(WebhookEndpoint::query()->withoutGlobalScopes()->where('url', 'http://receiver.test/')->exists());
    }

    /** A manager pauses, resumes, rotates and deletes; each is audited. */
    public function test_a_manager_pauses_rotates_and_deletes(): void
    {
        $endpoint = $this->endpoint('https://receiver.test/', WebhookShape::Docup);
        $before = (string) DB::table('webhook_endpoints')->where('id', $endpoint->id)->value('ciphertext');

        $this->actingAs($this->admin)->from($this->url('/'.$endpoint->uuid))
            ->patch($this->url('/'.$endpoint->uuid), ['state' => 'disabled'])
            ->assertSessionHas('status', 'paused');
        $this->assertSame('disabled', $endpoint->refresh()->state);

        $this->actingAs($this->admin)->from($this->url('/'.$endpoint->uuid))
            ->patch($this->url('/'.$endpoint->uuid), ['state' => 'active'])
            ->assertSessionHas('status', 'resumed');
        $this->assertSame('active', $endpoint->refresh()->state);

        $this->actingAs($this->admin)->post($this->url('/'.$endpoint->uuid.'/secret'))
            ->assertRedirect($this->url('/'.$endpoint->uuid))
            ->assertSessionHas('status', 'rotated')
            ->assertSessionHas('webhooks.issued');
        $this->assertNotSame($before, (string) DB::table('webhook_endpoints')->where('id', $endpoint->id)->value('ciphertext'));

        $this->actingAs($this->admin)->delete($this->url('/'.$endpoint->uuid))->assertRedirect($this->url());
        $this->assertFalse(WebhookEndpoint::query()->withoutGlobalScopes()->whereKey($endpoint->id)->exists());

        $this->assertSame(
            ['webhook.endpoint.created', 'webhook.endpoint.updated', 'webhook.endpoint.updated', 'webhook.endpoint.secret_rotated', 'webhook.endpoint.deleted'],
            DB::table('audit_events')->where('organisation_id', $this->organisation->id)->where('action', 'like', 'webhook.%')->orderBy('id')->pluck('action')->all(),
        );
    }

    /**
     * 🛑 Only a delivery that gave up is replayed, and only by a manager;
     * the body is shown to a manager and to nobody else.
     */
    public function test_a_delivery_that_gave_up_is_replayed(): void
    {
        $endpoint = $this->endpoint('https://receiver.test/', WebhookShape::Docup);
        $dead = $this->delivery($endpoint, 'dead');
        $delivered = $this->delivery($endpoint, 'delivered');

        $this->actingAs($this->admin)->get($this->url('/'.$endpoint->uuid))->assertInertia(
            fn (AssertableInertia $p): AssertableInertia => $p
                ->has('deliveries', 2)
                ->where('deliveries', fn (Collection $rows): bool => $rows->firstWhere('id', $dead->uuid)['replayable'] === true
                    && $rows->firstWhere('id', $delivered->uuid)['replayable'] === false
                    && $rows->firstWhere('id', $dead->uuid)['body'] === '{"event":"build.failed"}'),
        );

        $member = User::factory()->create();
        $this->grant($member, Role::OrgMember);
        $this->actingAs($member)->get($this->url('/'.$endpoint->uuid))->assertInertia(
            fn (AssertableInertia $p): AssertableInertia => $p->where('deliveries.0.body', null)->where('deliveries.0.replayable', false),
        );
        $this->actingAs($member)->post($this->url('/'.$endpoint->uuid.'/deliveries/'.$dead->uuid.'/replay'))->assertNotFound();

        $this->actingAs($this->admin)->from($this->url('/'.$endpoint->uuid))
            ->post($this->url('/'.$endpoint->uuid.'/deliveries/'.$dead->uuid.'/replay'))
            ->assertSessionHas('status', 'replayed');
        $this->assertTrue(WebhookDelivery::query()->withoutGlobalScopes()->where('replay_of_id', $dead->id)->exists());

        $this->actingAs($this->admin)->from($this->url('/'.$endpoint->uuid))
            ->post($this->url('/'.$endpoint->uuid.'/deliveries/'.$delivered->uuid.'/replay'))
            ->assertSessionHasErrors(['webhook' => RefusalWording::webhook(EndpointRejection::DeliveryNotReplayable->identifier())]);
    }

    /** 🛑 §8.13.5: a change needs a password typed in the window; reading does not. */
    public function test_every_change_needs_a_recent_password(): void
    {
        $endpoint = $this->endpoint('https://receiver.test/', WebhookShape::Docup);
        $stale = [...SessionStamps::fresh(), SessionStamps::CONFIRMED_AT => now()->subHours(2)->getTimestamp()];

        $this->actingAs($this->admin)->withSession($stale)->patch($this->url('/'.$endpoint->uuid), ['state' => 'disabled'])->assertRedirect();
        $this->actingAs($this->admin)->withSession($stale)->post($this->url('/'.$endpoint->uuid.'/secret'))->assertRedirect();
        $this->actingAs($this->admin)->withSession($stale)->get($this->url('/'.$endpoint->uuid))->assertOk();

        $this->assertSame('active', $endpoint->refresh()->state);
        $this->assertSame(1, DB::table('audit_events')->where('organisation_id', $this->organisation->id)->where('action', 'like', 'webhook.%')->count());
    }

    /** Every event an endpoint can send, and every refusal, has words in both languages. */
    public function test_every_event_and_refusal_is_worded_in_both_languages(): void
    {
        foreach (['en', 'fr'] as $locale) {
            app()->setLocale($locale);

            foreach (NotificationEvent::cases() as $event) {
                if ($event->deliverableToWebhook()) {
                    $key = 'dashboard.webhooks.events.'.str_replace('.', '_', $event->value);
                    $this->assertNotSame($key, __($key), $locale.': '.$event->value);
                }
            }

            foreach (EndpointRejection::cases() as $rejection) {
                $this->assertStringEndsWith(' ('.$rejection->identifier().')', RefusalWording::webhook($rejection->identifier()), $locale);
                $this->assertStringNotContainsString('refused that', RefusalWording::webhook($rejection->identifier()));
            }
        }
    }

    private function url(string $path = ''): string
    {
        return '/o/'.$this->organisation->slug.'/webhooks'.$path;
    }

    private function endpoint(string $url, WebhookShape $shape): WebhookEndpoint
    {
        [$endpoint] = app(Endpoints::class)->create(
            organisationId: $this->organisation->id,
            url: $url,
            events: ['build.failed'],
            shape: $shape,
            actorId: $this->admin->id,
        );

        return $endpoint;
    }

    private function delivery(WebhookEndpoint $endpoint, string $state): WebhookDelivery
    {
        $delivery = new WebhookDelivery;
        $delivery->forceFill([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'endpoint_id' => $endpoint->id,
            'event' => 'build.failed',
            'body' => '{"event":"build.failed"}',
            'state' => $state,
            'attempts' => 3,
            'dead_lettered_at' => $state === 'dead' ? now() : null,
            'delivered_at' => $state === 'delivered' ? now() : null,
        ])->save();

        return $delivery;
    }

    private function grant(User $user, Role $role): void
    {
        DB::table('role_assignments')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'subject_type' => 'user',
            'subject_id' => $user->id,
            'role' => $role->value,
            'scope_type' => 'organisation',
            'scope_id' => $this->organisation->id,
            'source' => 'manual',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
