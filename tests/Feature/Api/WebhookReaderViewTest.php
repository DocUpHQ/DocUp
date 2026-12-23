<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Audit\ActorType;
use App\Audit\Audit;
use App\Audit\Exceptions\AuditKeyMissing;
use App\Auth\ApiTokens;
use App\Auth\Capability;
use App\Auth\OrganisationContext;
use App\Auth\Role;
use App\Models\Organisation;
use App\Models\User;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use App\Support\Uuid;
use App\Webhooks\Outgoing\Endpoints;
use App\Webhooks\Outgoing\WebhookShape;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Support\AbuseCorpus;
use Tests\TestCase;

/**
 * 🛑 RM-326, abuse corpus `api-036` (§8.19.4, §8.13.6): what API v3's
 * webhook reads give a token that may not manage webhooks.
 *
 * The reads take `organisation.view`, which every member holds. A Slack or
 * Teams incoming-hook address is the credential that posts to the channel,
 * and a delivery's body is published for the person who could read it off
 * the receiver. So a token without `organisation.webhook.manage` — or whose
 * holder no longer holds it — is given the host, and no body.
 */
final class WebhookReaderViewTest extends TestCase
{
    use DatabaseTransactions;

    /** A Slack incoming-hook address; its path stands for the credential. */
    private const HOOK = 'https://hooks.slack.test/services/T000/B000/made-up-path';

    private Organisation $organisation;

    private WebhookEndpoint $endpoint;

    private WebhookDelivery $delivery;

    protected function setUp(): void
    {
        parent::setUp();

        $context = app(OrganisationContext::class);
        $context->spanAllOrganisations();
        $this->organisation = Organisation::query()->create(['name' => 'Chat Co', 'slug' => 'chat-'.bin2hex(random_bytes(4))]);
        $context->forget();

        [$this->endpoint] = app(Endpoints::class)->create(
            organisationId: $this->organisation->id,
            url: self::HOOK,
            events: ['build.failed'],
            shape: WebhookShape::Slack,
        );

        $this->delivery = new WebhookDelivery;
        $this->delivery->forceFill([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'endpoint_id' => $this->endpoint->id,
            'event' => 'build.failed',
            'body' => '{"text":"A build failed"}',
            'state' => 'dead',
            'attempts' => 5,
            'dead_lettered_at' => now(),
        ])->save();
    }

    protected function tearDown(): void
    {
        app(OrganisationContext::class)->forget();

        parent::tearDown();
    }

    /** 🛑 A member's token: the host only, no body, on all four reads. */
    public function test_a_members_token_is_given_the_host_and_no_body(): void
    {
        [$token] = $this->tokenFor(Role::OrgMember, [Capability::OrganisationView]);

        $this->assertReaderView($token);
    }

    /**
     * 🛑 §8.13.6: a token minted with the capability, whose holder has since
     * lost the role that grants it, is a reader too.
     */
    public function test_a_token_whose_holder_was_demoted_is_a_reader(): void
    {
        [$token, $holder] = $this->tokenFor(Role::OrgAdmin, [Capability::OrganisationView, Capability::OrganisationWebhookManage]);

        DB::table('role_assignments')->where('subject_id', $holder->id)->update(['role' => Role::OrgMember->value]);

        $this->assertReaderView($token);
    }

    /**
     * 🛑 RM-515, abuse corpus `api-037`: the audit log never shows a chat
     * hook's address, to an auditor's page or an `audit.read` token. A new
     * row records the host and a fingerprint; a row written before records
     * the address, and is shown with the host in its place.
     */
    public function test_the_audit_log_shows_an_auditor_the_host_and_never_the_address(): void
    {
        $this->assertSame('200', AbuseCorpus::expect('api-037'));

        Audit::record(
            action: 'webhook.endpoint.created',
            actorType: ActorType::System,
            organisationId: $this->organisation->id,
            payload: ['url' => self::HOOK.'-recorded-before', 'events' => ['build.failed']],
        );

        [$token, $auditor] = $this->tokenFor(Role::OrgAuditor, [Capability::AuditRead]);

        $api = $this->withToken($token)->getJson('/api/v3/audit-events?action=webhook.endpoint.created')->assertOk();
        $this->assertStringNotContainsString('made-up-path', (string) $api->getContent());
        $this->assertStringContainsString('hooks.slack.test', (string) $api->getContent());
        $this->assertStringContainsString('url_fingerprint', (string) $api->getContent(), 'a new row tells endpoints on one host apart');

        // The corpus job builds no assets, so the app shell renders without Vite.
        $this->withoutVite();
        $page = $this->actingAs($auditor)->get('/o/'.$this->organisation->slug.'/audit?action=webhook.endpoint')->assertOk();
        $this->assertStringNotContainsString('made-up-path', (string) $page->getContent());

        $stored = DB::table('audit_events')->where('organisation_id', $this->organisation->id)
            ->where('action', 'webhook.endpoint.created')->orderBy('sequence')->value('payload');
        $this->assertStringNotContainsString('made-up-path', (string) $stored, '🛑 a new row wrote the address into the chain');
    }

    /**
     * 🛑 RM-521 (§8.22.4): a change whose audit event cannot be written does
     * not happen. Before, the endpoint was saved, the audit write threw, and
     * the change stood with no record; a rotated secret had never been shown
     * to anybody and replaced the one the receiver held.
     */
    public function test_a_change_whose_audit_write_fails_is_not_made(): void
    {
        $before = (array) DB::table('webhook_endpoints')->where('id', $this->endpoint->id)->first();
        config(['docup.audit.key' => null]);

        foreach ([
            'create' => fn (): mixed => app(Endpoints::class)->create(
                organisationId: $this->organisation->id,
                url: 'https://hooks.slack.test/services/T000/B000/never-recorded',
                events: ['build.failed'],
                shape: WebhookShape::Slack,
            ),
            'rotate' => fn (): mixed => app(Endpoints::class)->rotate($this->endpoint),
            'update' => fn (): mixed => app(Endpoints::class)->update($this->endpoint, label: 'renamed'),
            'delete' => function (): void {
                app(Endpoints::class)->delete($this->endpoint);
            },
        ] as $change => $make) {
            try {
                $make();
                $this->fail($change.' succeeded with no audit key');
            } catch (AuditKeyMissing) {
                // The refusal the caller sees; what matters is below.
            }
        }

        $this->assertSame(1, DB::table('webhook_endpoints')->where('organisation_id', $this->organisation->id)->count(), '🛑 an endpoint was created with no audit event');
        $this->assertEquals($before, (array) DB::table('webhook_endpoints')->where('id', $this->endpoint->id)->first(), '🛑 the endpoint changed with no audit event');
    }

    /** A manager's token is given the whole address and every body, as before. */
    public function test_a_managers_token_is_given_everything(): void
    {
        [$token] = $this->tokenFor(Role::OrgAdmin, [Capability::OrganisationView, Capability::OrganisationWebhookManage]);
        $base = '/api/v3/webhook-endpoints';

        $this->withToken($token)->getJson($base)->assertOk()->assertJsonPath('data.0.url', self::HOOK);
        $this->withToken($token)->getJson($base.'/'.$this->endpoint->uuid)->assertOk()->assertJsonPath('data.url', self::HOOK);
        $this->withToken($token)->getJson($base.'/'.$this->endpoint->uuid.'/deliveries')->assertOk()
            ->assertJsonPath('data.0.body', '{"text":"A build failed"}');
        $this->withToken($token)->getJson($base.'/'.$this->endpoint->uuid.'/deliveries/'.$this->delivery->uuid)->assertOk()
            ->assertJsonPath('data.body', '{"text":"A build failed"}');
    }

    private function assertReaderView(string $token): void
    {
        $base = '/api/v3/webhook-endpoints';
        $host = 'hooks.slack.test';
        $this->assertSame('8.19.4', AbuseCorpus::defends('api-036'));
        $status = (int) AbuseCorpus::expect('api-036');

        $list = $this->withToken($token)->getJson($base)->assertStatus($status)->assertJsonPath('data.0.url', $host);
        $one = $this->withToken($token)->getJson($base.'/'.$this->endpoint->uuid)->assertStatus($status)->assertJsonPath('data.url', $host);
        $log = $this->withToken($token)->getJson($base.'/'.$this->endpoint->uuid.'/deliveries')->assertStatus($status)->assertJsonPath('data.0.body', null);
        $row = $this->withToken($token)->getJson($base.'/'.$this->endpoint->uuid.'/deliveries/'.$this->delivery->uuid)->assertStatus($status)->assertJsonPath('data.body', null);

        foreach ([$list, $one, $log, $row] as $response) {
            $this->assertStringNotContainsString('made-up-path', (string) $response->getContent());
            $this->assertStringNotContainsString('A build failed', (string) $response->getContent());
        }
    }

    /**
     * A token minted the way the product mints one, for somebody holding
     * `$role` here (§8.13.6: a token holds only what its minter holds).
     *
     * @param  list<Capability>  $capabilities
     * @return array{0: string, 1: User}
     */
    private function tokenFor(Role $role, array $capabilities): array
    {
        $user = User::factory()->create();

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

        [, $plaintext] = app(ApiTokens::class)->mint(
            user: $user,
            organisation: $this->organisation,
            name: 'reader-'.bin2hex(random_bytes(3)),
            capabilities: $capabilities,
        );

        return [(string) $plaintext, $user];
    }
}
