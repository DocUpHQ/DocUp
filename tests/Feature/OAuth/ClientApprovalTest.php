<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\OAuth;

use App\Auth\Role;
use App\Models\Organisation;
use App\Notifications\CatalogueNotification;
use App\OAuth\ClientApprovals;
use App\OAuth\ClientBlocks;
use App\OAuth\OAuthClient;
use App\OAuth\RegisteredClients;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia;
use Tests\Support\AgentClients;
use Tests\Support\OAuthFixture;
use Tests\TestCase;

/**
 * 🛑 §8.24.11: every client that reads an organisation's documentation is one
 * its administrators allowed, every reader agreed on a screen, and either can
 * end it at the next request.
 */
final class ClientApprovalTest extends TestCase
{
    use AgentClients;
    use DatabaseTransactions;
    use OAuthFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepareAgentClients();
    }

    public function test_an_unapproved_client_waits_and_the_same_authorization_proceeds_once_approved(): void
    {
        Notification::fake();
        $administrator = $this->member(Role::OrgAdmin);

        $this->reachConsent($this->member())->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('OAuth/AgentAwaitingApproval')->where('refused', false)->where('host', 'agent.example.test'));
        $this->get('/oauth/authorize/consent')->assertOk();

        // 🛑 Told the host, and not the name the application chose for itself.
        Notification::assertSentTo($administrator, CatalogueNotification::class, static function (CatalogueNotification $sent) use ($administrator): bool {
            $mail = (string) $sent->toMail($administrator)->render();

            return str_contains($mail, 'agent.example.test') && ! str_contains($mail, 'Example Agent');
        });
        Notification::assertSentToTimes($administrator, CatalogueNotification::class, 1);
        $approval = DB::table('oauth_client_approvals')->where('organisation_id', $this->organisation->id)->sole();
        $this->assertSame('pending', $approval->state);

        // 🛑 Waiting is not agreeing: the form cannot be posted past the administrators.
        $this->decide('allow')->assertRedirect('/oauth/authorize/consent');
        $this->assertSame(0, DB::table('oauth_authorization_codes')->count());

        $this->assertTrue(app(ClientApprovals::class)->decide($this->organisation, (string) $approval->id, true, $administrator->id));

        $this->get('/oauth/authorize/consent')->assertInertia(fn (AssertableInertia $page) => $page->component('OAuth/AgentConsent'));
        $this->assertArrayHasKey('code', $this->redirectQuery($this->decide('allow')));
        $this->assertAudited('oauth.client_approval_requested', 'oauth.client_approved', 'oauth.reader_authorized');
    }

    public function test_a_refused_client_ends_on_an_error_page_and_never_at_the_client(): void
    {
        $reader = $this->member();
        $this->reachConsent($reader);
        $id = (string) DB::table('oauth_client_approvals')->value('id');
        app(ClientApprovals::class)->decide($this->organisation, $id, false, null);

        $this->get('/oauth/authorize/consent')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('OAuth/AgentAwaitingApproval')->where('refused', true));
        $this->get('/oauth/authorize/consent')->assertStatus(400);
        $this->assertAudited('oauth.client_refused');
    }

    public function test_the_consent_screen_says_who_what_where_and_for_how_long(): void
    {
        DB::table('organisations')->where('id', $this->organisation->id)->update(['agent_client_policy' => 'any', 'agent_grant_days' => 14]);

        $this->reachConsent($this->member())->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('OAuth/AgentConsent')
            ->where('client', 'Example Agent')
            ->where('host', 'agent.example.test')
            ->where('redirectHost', 'agent.example.test')
            ->where('organisation', 'OAuth Co')
            ->where('lasts', ['unit' => 'days', 'count' => 14]));
    }

    public function test_only_the_word_allow_is_agreement(): void
    {
        DB::table('organisations')->where('id', $this->organisation->id)->update(['agent_client_policy' => 'any']);
        $this->reachConsent($this->member())->assertOk();

        $answer = $this->redirectQuery($this->post('/oauth/authorize/consent', []));

        $this->assertSame('access_denied', $answer['error']);
        $this->assertSame('xyz', $answer['state']);
        $this->assertAudited('oauth.consent_refused');
        $this->decide('allow')->assertStatus(400);
    }

    public function test_refusing_an_approved_client_or_tightening_the_policy_stops_it_at_its_next_request(): void
    {
        $token = $this->connect($this->member())['access_token'];
        $this->mcp($token)->assertOk();

        // Connected under `any`; under `approved` nobody has approved it.
        $approvals = app(ClientApprovals::class);
        $approvals->configure($this->organisation, 'approved', 30, null);
        $this->mcp($token)->assertStatus(401);

        $approvals->configure($this->organisation, 'any', 30, null);
        $this->mcp($token)->assertOk();

        $this->reachConsent($this->member());
        $approvals->configure($this->organisation, 'approved', 30, null);
        $this->get('/oauth/authorize/consent');
        $approvals->decide($this->organisation, (string) DB::table('oauth_client_approvals')->value('id'), false, null);
        $this->mcp($token)->assertStatus(401);
        $this->assertSame('client_refused', DB::table('oauth_grants')->value('revoked_reason'));
    }

    public function test_blocking_a_client_or_its_host_ends_its_grants_everywhere_and_refuses_it(): void
    {
        foreach ([self::AGENT, 'agent.example.test'] as $value) {
            $token = $this->connect($this->member())['access_token'];
            $this->mcp($token)->assertOk();

            $blocks = app(ClientBlocks::class);
            $this->assertSame(1, $blocks->block($value, null));

            $this->mcp($token)->assertStatus(401);
            $this->authorize(['client_id' => self::AGENT])->assertStatus(400);
            $this->assertSame('client_blocked', DB::table('oauth_grants')->orderByDesc('created_at')->value('revoked_reason'));

            // Lifting it lets readers connect again; what it ended stays ended.
            $this->assertTrue($blocks->unblock((string) Uuid::toBytes($blocks->all()[0]['id']), null));
            $this->authorize(['client_id' => self::AGENT])->assertRedirect('/oauth/authorize/sign-in');
            $this->mcp($token)->assertStatus(401);
        }

        foreach (['', 'https://agent.example.test/', 'localhost', '*.example.test', 'agent.example.test/x', '10.0.0.1'] as $value) {
            try {
                app(ClientBlocks::class)->block($value, null);
                $this->fail('accepted '.$value);
            } catch (\InvalidArgumentException) {
                $this->assertSame([], app(ClientBlocks::class)->all());
            }
        }
    }

    public function test_a_registered_client_belongs_to_its_organisation_and_its_secret_is_shown_once(): void
    {
        $registered = app(RegisteredClients::class);
        $made = $registered->create($this->organisation, 'Build bot', [self::REDIRECT], true, null);
        $id = $made['client']->id;

        $this->assertIsString($made['secret']);
        $this->assertStringNotContainsString($made['secret'], (string) json_encode(DB::table('oauth_clients')->get(['client', 'name', 'secret_hash'])));

        // Approved by being created, but still consented to.
        $this->reachConsent($this->member(), ['client_id' => $id])->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('OAuth/AgentConsent')->where('host', null));
        $code = $this->redirectQuery($this->decide('allow'))['code'];

        $this->exchange($code, ['client_id' => $id])->assertStatus(401);
        $basic = ['Authorization' => 'Basic '.base64_encode($id.':'.$made['secret'])];
        $token = (string) $this->form('/oauth/token', ['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => self::REDIRECT, 'code_verifier' => $this->verifier, 'resource' => $this->resource()], $basic)->assertOk()->json('access_token');
        $this->mcp($token)->assertOk();

        // 🛑 Another organisation does not know it.
        $this->authorize(['client_id' => $id, 'resource' => $this->resource($this->otherOrganisation)])->assertStatus(400);

        $this->assertFalse($registered->delete($this->otherOrganisation, (string) Uuid::toBytes($made['id']), null), 'nor may it remove it');
        $this->assertTrue($registered->delete($this->organisation, (string) Uuid::toBytes($made['id']), null));
        $this->mcp($token)->assertStatus(401);
    }

    public function test_one_reader_cannot_fill_the_administrators_mailbox(): void
    {
        Notification::fake();
        $administrator = $this->member(Role::OrgAdmin);
        $approvals = app(ClientApprovals::class);

        for ($i = 0; $i < ClientApprovals::MAX_PENDING + 5; $i++) {
            $approvals->request($this->organisation, new OAuthClient('https://agent.example.test/'.$i, 'Agent '.$i, [self::REDIRECT]));
        }

        Notification::assertSentToTimes($administrator, CatalogueNotification::class, ClientApprovals::MAX_PENDING);
        $this->assertFalse($approvals->decide(Organisation::query()->findOrFail($this->otherOrganisation->id), (string) DB::table('oauth_client_approvals')->value('id'), true, null), '🛑 another organisation\'s request is not found');
    }

    public function test_there_is_no_registration_endpoint(): void
    {
        $this->post('/oauth/register', [])->assertNotFound();
        $this->assertArrayNotHasKey('registration_endpoint', (array) $this->get('/.well-known/oauth-authorization-server')->json(), '§18.31');
        $this->assertTrue($this->get('/.well-known/oauth-authorization-server')->json('client_id_metadata_document_supported'));
    }

    private function assertAudited(string ...$actions): void
    {
        foreach ($actions as $action) {
            $this->assertTrue(DB::table('audit_events')->where('action', $action)->where('organisation_id', $this->organisation->id)->exists(), $action);
        }
    }
}
