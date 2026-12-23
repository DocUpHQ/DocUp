<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\OAuth;

use App\Auth\Providers\Bindings;
use App\Auth\Providers\BindingState;
use App\Auth\Role;
use App\Auth\RoleAssignments;
use App\Auth\Scope;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Support\OAuthFixture;
use Tests\TestCase;

/**
 * 🛑 §8.24.8 and §8.24.10 (RM-361): an agent never outlives what its reader
 * would hold. A disabled binding, a member removed from the organisation and
 * an erased user each end the grant on its next request.
 */
final class GrantLifetimeTest extends TestCase
{
    use DatabaseTransactions;
    use OAuthFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpOAuth();
    }

    public function test_disabling_the_readers_binding_refuses_the_next_request(): void
    {
        $access = $this->tokens()['access_token'];
        $this->mcp($access)->assertOk();

        app(Bindings::class)->transition($this->bindingId, BindingState::Disabled);

        $this->mcp($access)->assertStatus(401);
    }

    public function test_removing_a_member_from_the_organisation_revokes_their_agents(): void
    {
        $user = User::factory()->create();
        $assignments = app(RoleAssignments::class);
        $assignment = $assignments->grant(user: $user, role: Role::OrgMember, scope: Scope::Organisation, scopeId: $this->organisation->id, organisationId: $this->organisation->id, source: 'manual');
        config(['testing.oauth_user_id' => $user->id]);

        $access = $this->tokens()['access_token'];
        $this->mcp($access)->assertOk();

        $assignments->revoke($assignment);

        $this->mcp($access)->assertStatus(401);
        $this->assertSame('member_removed', DB::table('oauth_grants')->where('user_id', $user->id)->value('revoked_reason'));
    }

    public function test_a_member_who_keeps_another_role_keeps_their_agents(): void
    {
        $user = User::factory()->create();
        $assignments = app(RoleAssignments::class);
        $member = $assignments->grant(user: $user, role: Role::OrgMember, scope: Scope::Organisation, scopeId: $this->organisation->id, organisationId: $this->organisation->id, source: 'manual');
        $assignments->grant(user: $user, role: Role::OrgAdmin, scope: Scope::Organisation, scopeId: $this->organisation->id, organisationId: $this->organisation->id, source: 'manual');
        config(['testing.oauth_user_id' => $user->id]);

        $access = $this->tokens()['access_token'];
        $assignments->revoke($member);

        $this->mcp($access)->assertOk();
    }
}
