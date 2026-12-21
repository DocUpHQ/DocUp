<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Auth\OrganisationContext;
use App\Enums\LimiterName;
use App\Limits\LimiterRegistry;
use App\Mcp\AgentAccess;
use App\Mcp\McpSettings;
use App\Models\Project;
use App\OAuth\ClientApprovals;
use App\OAuth\ClientBlocks;
use App\OAuth\ConnectedAgents;
use App\OAuth\OAuthClient;
use App\OAuth\RegisteredClients;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\AgentClients;
use Tests\Support\OAuthFixture;
use Tests\TestCase;

/**
 * 🛑 §8.24.14: grants, consents, approvals, refused refresh-token reuse,
 * revocations, setting changes and client blocks are audit events in the
 * chain, each with its reason code, and the chain still verifies.
 */
final class AgentAuditEventsTest extends TestCase
{
    use AgentClients;
    use DatabaseTransactions;
    use OAuthFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepareAgentClients();
    }

    public function test_every_audited_action_leaves_its_event_with_a_reason_and_the_chain_verifies(): void
    {
        $administrator = $this->member();

        // Consent given, a grant, reuse refused; consent refused; a revocation.
        $first = $this->connect($this->member());
        $spent = fn () => $this->form('/oauth/token', ['grant_type' => 'refresh_token', 'refresh_token' => $first['refresh_token'], 'client_id' => self::AGENT, 'resource' => $this->resource()]);
        $spent()->assertOk();
        $spent()->assertStatus(400);
        $this->reachConsent($this->member())->assertOk();
        $this->decide('refuse')->assertRedirect();
        $reader = $this->member();
        $this->connect($reader);
        app(ConnectedAgents::class)->revokeOwn($reader->id, (string) DB::table('oauth_grants')->where('user_id', $reader->id)->value('id'));

        // The administrators' decisions.
        $approvals = app(ClientApprovals::class);
        $approvals->configure($this->organisation, 'approved', 14, $administrator->id);

        foreach (['a' => true, 'b' => false] as $name => $approve) {
            $approvals->request($this->organisation, new OAuthClient('https://'.$name.'.example.test/c.json', $name, [self::REDIRECT]));
            $id = DB::table('oauth_client_approvals')->where('client', 'https://'.$name.'.example.test/c.json')->value('id');
            $approvals->decide($this->organisation, (string) $id, $approve, $administrator->id);
        }

        $registered = app(RegisteredClients::class)->create($this->organisation, 'Build bot', [self::REDIRECT], false, $administrator->id);
        app(RegisteredClients::class)->delete($this->organisation, (string) Uuid::tryToBytes($registered['id']), $administrator->id);

        // Settings, at each level, and a limit.
        app(AgentAccess::class)->setOrganisation($this->organisation, 'opt_in', $administrator->id);
        $context = app(OrganisationContext::class);
        $context->for($this->organisation->id);
        $project = Project::query()->create(['organisation_id' => $this->organisation->id, 'name' => 'Audited', 'slug' => 'audited-'.bin2hex(random_bytes(3))]);
        app(AgentAccess::class)->setProject($project, 'exposed', $administrator->id);
        $context->forget();
        app(McpSettings::class)->set(true, true, ['https://app.example.test'], null);
        app(LimiterRegistry::class)->set($this->organisation, LimiterName::McpClient, 10, null);

        // A block, and its lifting.
        $blocks = app(ClientBlocks::class);
        $blocks->block('bad.example.test', $administrator->id);
        $blocks->unblock((string) DB::table('oauth_client_blocks')->value('id'), $administrator->id);

        $expected = [
            'oauth.reader_authorized' => 'agreed_by_reader',
            'oauth.grant_issued' => 'code_exchanged',
            'oauth.refresh_reuse_refused' => 'refresh_reuse',
            'oauth.consent_refused' => 'refused_by_reader',
            'oauth.grant_revoked' => 'revoked_by_reader',
            'organisation.agent_client_policy_updated' => 'changed_by_administrator',
            'oauth.client_approval_requested' => 'asked_by_reader',
            'oauth.client_approved' => 'changed_by_administrator',
            'oauth.client_refused' => 'changed_by_administrator',
            'oauth.client_registered' => 'changed_by_administrator',
            'oauth.client_removed' => 'changed_by_administrator',
            'organisation.agent_access_updated' => 'changed_by_administrator',
            'project.agent_exposure_updated' => 'changed_by_administrator',
            'installation.mcp_settings_updated' => 'changed_by_operator',
            'organisation.limit_updated' => 'changed_by_operator',
            'oauth.client_blocked' => 'changed_by_owner',
            'oauth.client_unblocked' => 'changed_by_owner',
        ];

        foreach ($expected as $action => $reason) {
            $reasons = DB::table('audit_events')->where('action', $action)->pluck('reason_code');
            $this->assertNotSame(0, $reasons->count(), $action.' left no event');
            $this->assertContains($reason, $reasons->all(), $action);
            $this->assertNotContains(null, $reasons->all(), $action.' has an event with no reason');
        }

        $this->assertSame(0, Artisan::call('docup:audit:verify'), Artisan::output());
    }

    /** "Tool calls are not chained one by one, since their volume would drown the chain." */
    public function test_a_tool_call_is_not_an_audit_event(): void
    {
        $token = $this->connect($this->member())['access_token'];
        $before = DB::table('audit_events')->count();

        $this->mcp($token)->assertOk();

        $this->assertSame($before, DB::table('audit_events')->count());
    }
}
