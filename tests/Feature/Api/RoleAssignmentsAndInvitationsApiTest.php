<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Auth\ApiTokens;
use App\Auth\Capability;
use App\Auth\OrganisationContext;
use App\Auth\Role;
use App\Models\Invitation;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Support\AbuseCorpus;
use Tests\TestCase;

/**
 * Who holds which role, and invitations, through API v3 (§8.2.3, §8.2.4,
 * §12.1, §8.19.1; RM-320).
 *
 * The dashboard's members page is built on these, so §8.19.1's parity holds
 * by construction. These hold the endpoints' own boundaries: no installation
 * role through a token, nobody from elsewhere named or granted, the last
 * administrator kept, and an invitation's code shown once.
 */
final class RoleAssignmentsAndInvitationsApiTest extends TestCase
{
    use DatabaseTransactions;

    private OrganisationContext $context;

    private Organisation $organisation;

    private User $operator;

    private string $operatorAdmin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->context = app(OrganisationContext::class);
        $this->context->spanAllOrganisations();

        $this->operator = User::factory()->create();
        $this->organisation = Organisation::query()->create([
            'name' => 'Roles Co',
            'slug' => 'roles-'.bin2hex(random_bytes(4)),
        ]);
        $this->operatorAdmin = $this->grant($this->operator, Role::OrgAdmin);

        $this->context->forget();
    }

    protected function tearDown(): void
    {
        $this->context->forget();

        parent::tearDown();
    }

    /** The organisation's roles, each with the person's name, for `organisation.view`. */
    public function test_the_roles_are_listed_with_who_holds_them(): void
    {
        $member = User::factory()->create(['name' => 'Ada']);
        $this->grant($member, Role::OrgMember);

        $response = $this->withToken($this->token([Capability::OrganisationView]))
            ->getJson('/api/v3/role-assignments')
            ->assertOk();

        $ada = null;

        foreach ((array) $response->json('data') as $row) {
            if (is_array($row) && ($row['user_id'] ?? null) === Uuid::toText($member->id)) {
                $ada = $row;
            }
        }

        $this->assertIsArray($ada);
        $this->assertSame('Ada', $ada['name']);
        $this->assertSame(Role::OrgMember->value, $ada['role']);
        $this->assertSame('organisation', $ada['scope_type']);

        $this->withToken($this->token([Capability::ProjectView]))->getJson('/api/v3/role-assignments')->assertForbidden();
    }

    /** 🛑 An expired role is no role, and is not listed. */
    public function test_an_expired_role_is_not_listed(): void
    {
        $lapsed = User::factory()->create();
        $this->grant($lapsed, Role::OrgMember, expired: true);

        $ids = array_column((array) $this->withToken($this->token([Capability::OrganisationView]))
            ->getJson('/api/v3/role-assignments')->json('data'), 'user_id');

        $this->assertNotContains(Uuid::toText($lapsed->id), $ids);
    }

    /** A role for somebody already here is granted, and on a project when named. */
    public function test_a_role_is_granted_to_somebody_already_here(): void
    {
        $member = User::factory()->create();
        $this->grant($member, Role::OrgMember);
        $token = $this->token([Capability::OrganisationRoleAssign]);

        $this->withToken($token)->postJson('/api/v3/role-assignments', [
            'user' => Uuid::toText($member->id),
            'role' => Role::OrgAuditor->value,
        ])->assertCreated()->assertJsonPath('data.role', Role::OrgAuditor->value);

        $project = $this->project();
        $this->withToken($token)->postJson('/api/v3/role-assignments', [
            'user' => Uuid::toText($member->id),
            'role' => Role::ProjectWriter->value,
            'project' => $project->uuid,
        ])->assertCreated()
            ->assertJsonPath('data.scope_type', 'project')
            ->assertJsonPath('data.scope_id', $project->uuid);

        // A project role needs its project.
        $this->withToken($token)->postJson('/api/v3/role-assignments', [
            'user' => Uuid::toText($member->id),
            'role' => Role::ProjectReader->value,
        ])->assertStatus(422)->assertJsonPath('error', 'role.needs_scope');
    }

    /**
     * 🛑 §8.2.2, abuse corpus `authz-030`: somebody of another organisation,
     * and an identifier that is nobody, are both 404. A newcomer arrives by
     * invitation.
     */
    public function test_nobody_from_elsewhere_is_granted_or_named(): void
    {
        $stranger = User::factory()->create();
        $token = $this->token([Capability::OrganisationRoleAssign]);

        foreach ([Uuid::toText($stranger->id), '01900000-0000-7000-8000-000000000000', 'not-an-id'] as $who) {
            $this->withToken($token)->postJson('/api/v3/role-assignments', [
                'user' => $who,
                'role' => Role::OrgMember->value,
            ])->assertStatus((int) AbuseCorpus::expect('authz-030'));
        }

        $this->context->spanAllOrganisations();
        $this->assertSame(0, DB::table('role_assignments')->where('subject_id', $stranger->id)->count());
        $this->context->forget();
    }

    /**
     * 🛑 §8.13.6, abuse corpus `authz-029`: no installation role through a
     * token, even one whose owner is the installation's owner.
     */
    public function test_no_installation_role_is_granted_through_a_token(): void
    {
        $this->context->spanAllOrganisations();
        $this->grant($this->operator, Role::InstallationOwner, installation: true);
        $this->context->forget();
        $member = User::factory()->create();
        $this->grant($member, Role::OrgMember);

        foreach ([Role::InstallationOwner, Role::InstallationSecurityAdmin, Role::InstallationAuditor] as $role) {
            $this->withToken($this->token([Capability::OrganisationRoleAssign, Capability::OrganisationMemberInvite]))
                ->postJson('/api/v3/role-assignments', ['user' => Uuid::toText($member->id), 'role' => $role->value])
                ->assertStatus((int) AbuseCorpus::expect('authz-029'));

            $this->withToken($this->token([Capability::OrganisationMemberInvite]))
                ->postJson('/api/v3/invitations', ['email' => 'owner@example.test', 'role' => $role->value])
                ->assertStatus((int) AbuseCorpus::expect('authz-029'));
        }

        $this->context->spanAllOrganisations();
        $this->assertSame(0, DB::table('role_assignments')->where('subject_id', $member->id)->where('scope_type', 'installation')->count());
        $this->context->forget();
    }

    /**
     * A role is revoked; the organisation's last administrator is not (abuse
     * corpus `account-004`), and an assignment of another organisation's is 404.
     */
    public function test_a_role_is_revoked_but_never_the_last_administrator(): void
    {
        $member = User::factory()->create();
        $role = $this->grant($member, Role::OrgMember);
        $token = $this->token([Capability::OrganisationRoleAssign]);

        $this->withToken($token)->deleteJson('/api/v3/role-assignments/'.Uuid::toText($role))->assertNoContent();

        $this->withToken($token)->deleteJson('/api/v3/role-assignments/'.Uuid::toText($this->operatorAdmin))
            ->assertStatus(422)
            ->assertJsonPath('error', AbuseCorpus::expect('account-004'));

        $this->context->spanAllOrganisations();
        $elsewhere = Organisation::query()->create(['name' => 'Else', 'slug' => 'else-'.bin2hex(random_bytes(4))]);
        $theirs = Uuid::v7();
        DB::table('role_assignments')->insert([
            'id' => $theirs, 'organisation_id' => $elsewhere->id, 'subject_type' => 'user', 'subject_id' => $member->id,
            'scope_type' => 'organisation', 'scope_id' => $elsewhere->id, 'role' => Role::OrgMember->value,
            'source' => 'manual', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->context->forget();

        $this->withToken($token)->deleteJson('/api/v3/role-assignments/'.Uuid::toText($theirs))->assertNotFound();
        $this->context->spanAllOrganisations();
        $this->assertTrue(DB::table('role_assignments')->where('id', $theirs)->exists());
        $this->assertTrue(DB::table('role_assignments')->where('id', $this->operatorAdmin)->exists());
        $this->context->forget();
    }

    /** With a second administrator, the first may step down. */
    public function test_an_administrator_steps_down_once_another_holds_the_role(): void
    {
        $this->grant(User::factory()->create(), Role::OrgAdmin);

        $this->withToken($this->token([Capability::OrganisationRoleAssign]))
            ->deleteJson('/api/v3/role-assignments/'.Uuid::toText($this->operatorAdmin))
            ->assertNoContent();
    }

    /**
     * 🛑 §8.2.4: an invitation's link is returned once; the list never
     * carries it, and a revoked invitation is gone from the list.
     */
    public function test_an_invitation_link_is_shown_once_and_revoking_ends_it(): void
    {
        $token = $this->token([Capability::OrganisationMemberInvite]);

        $issued = $this->withToken($token)->postJson('/api/v3/invitations', [
            'email' => 'New.Person@Example.test',
            'role' => Role::OrgMember->value,
        ])->assertCreated()
            ->assertJsonPath('data.email', 'new.person@example.test');

        $url = (string) $issued->json('url');
        $this->assertStringContainsString('/invitations/', $url);
        $code = substr($url, (int) strrpos($url, '/') + 1);
        $this->assertNotSame('', $code);

        $this->context->spanAllOrganisations();
        $stored = Invitation::query()->withoutGlobalScopes()->where('email', 'new.person@example.test')->sole();
        $this->context->forget();
        $this->assertNotSame($code, $stored->token_hash, 'only the hash is stored (§9.1.4)');

        $listed = $this->withToken($token)->getJson('/api/v3/invitations')->assertOk();
        $this->assertStringNotContainsString($code, (string) $listed->getContent());
        $this->assertSame([$stored->uuid], array_column((array) $listed->json('data'), 'id'));

        $this->withToken($token)->deleteJson('/api/v3/invitations/'.$stored->uuid)->assertNoContent();
        $this->assertSame([], $this->withToken($token)->getJson('/api/v3/invitations')->json('data'));
        $this->withToken($token)->deleteJson('/api/v3/invitations/'.$stored->uuid)->assertNotFound();
    }

    /**
     * 🛑 §8.13.6 (RM-464), abuse corpus `authz-041`: a token that may only invite
     * gives nobody a role its own capabilities do not cover, though the person
     * who made it could.
     */
    public function test_a_token_invites_only_to_a_role_it_could_give(): void
    {
        $refused = (int) AbuseCorpus::expect('authz-041');
        $project = $this->project();
        $other = $this->project();
        $invite = fn (string $token, Role $role, ?Project $to = null) => $this->withToken($token)->postJson('/api/v3/invitations', [
            'email' => 'attacker@example.test',
            'role' => $role->value,
            ...($to instanceof Project ? ['project' => $to->uuid] : []),
        ]);

        $narrow = $this->token([Capability::OrganisationMemberInvite]);
        $invite($narrow, Role::OrgAdmin)->assertStatus($refused)->assertJsonPath('error', 'forbidden')->assertJsonMissingPath('url');
        $invite($narrow, Role::OrgAuditor)->assertStatus($refused);
        $invite($narrow, Role::ProjectAdmin, $project)->assertStatus($refused);

        $onProjects = $this->token([Capability::OrganisationMemberInvite, Capability::ProjectRoleAssign]);
        $invite($onProjects, Role::OrgAdmin)->assertStatus($refused);

        $this->assertSame(0, DB::table('invitations')->where('email', 'attacker@example.test')->count());

        $invite($onProjects, Role::ProjectWriter, $other)->assertCreated();
        $invite($this->token([Capability::OrganisationMemberInvite, Capability::OrganisationRoleAssign]), Role::OrgAdmin)->assertCreated();
    }

    /** An invitation to a project role names the project; without it, it is refused in words. */
    public function test_a_project_invitation_names_its_project(): void
    {
        $token = $this->token([Capability::OrganisationMemberInvite, Capability::ProjectRoleAssign]);
        $project = $this->project();

        $this->withToken($token)->postJson('/api/v3/invitations', [
            'email' => 'writer@example.test',
            'role' => Role::ProjectWriter->value,
            'project' => $project->uuid,
        ])->assertCreated()->assertJsonPath('data.scope_id', $project->uuid);

        $this->withToken($token)->postJson('/api/v3/invitations', [
            'email' => 'reader@example.test',
            'role' => Role::ProjectReader->value,
        ])->assertStatus(422)->assertJsonPath('error', 'invitation.scope_needs_subject');
    }

    private function project(): Project
    {
        $this->context->for($this->organisation->id);
        $project = Project::query()->create(['slug' => 'guide-'.bin2hex(random_bytes(3)), 'name' => 'Guide']);
        $this->context->forget();

        return $project;
    }

    /** @return string the assignment's raw identifier */
    private function grant(User $user, Role $role, bool $expired = false, bool $installation = false): string
    {
        $id = Uuid::v7();

        DB::table('role_assignments')->insert([
            'id' => $id,
            'organisation_id' => $installation ? null : $this->organisation->id,
            'subject_type' => 'user',
            'subject_id' => $user->id,
            'scope_type' => $installation ? 'installation' : 'organisation',
            'scope_id' => $installation ? null : $this->organisation->id,
            'role' => $role->value,
            'source' => 'manual',
            'expires_at' => $expired ? now()->subDay() : null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $id;
    }

    /** @param  list<Capability>  $capabilities */
    private function token(array $capabilities): string
    {
        $this->context->for($this->organisation->id);

        [, $plaintext] = app(ApiTokens::class)->mint(
            user: $this->operator,
            organisation: $this->organisation,
            name: 'roles-'.bin2hex(random_bytes(3)),
            capabilities: $capabilities,
        );

        $this->context->forget();

        return (string) $plaintext;
    }
}
