<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Auth\Capability;
use App\Auth\Exceptions\InheritanceChangeRefused;
use App\Auth\OrganisationContext;
use App\Auth\Role;
use App\Auth\RoleInheritance;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\PendingCommand;
use Tests\TestCase;

/**
 * 🛑 §8.2.9's inheritance opt-out, reachable and with its optional second
 * approver (RM-77 A-13).
 *
 * > "Projects MUST be able to opt out of organisation-level role inheritance
 * > by a single audited flag, with optional dual approval."
 *
 * The flag's setter existed and nothing called it. The test that matters is
 * the second approver: with the organisation's rule on, the requester's own
 * approval is refused, and only a different person's applies the change.
 */
final class RoleInheritanceTest extends TestCase
{
    use DatabaseTransactions;

    private Organisation $organisation;

    private Project $project;

    private User $first;

    private User $second;

    protected function setUp(): void
    {
        parent::setUp();

        $context = app(OrganisationContext::class);
        $context->spanAllOrganisations();

        $this->organisation = Organisation::query()->create([
            'name' => 'Inherit Co',
            'slug' => 'inh-'.bin2hex(random_bytes(4)),
        ]);

        $context->for($this->organisation->id);

        $this->project = Project::query()->create([
            'slug' => 'inh-'.bin2hex(random_bytes(3)),
            'name' => 'Inheriting',
            'visibility' => 'members',
        ]);

        $this->first = $this->admin();
        $this->second = $this->admin();
    }

    protected function tearDown(): void
    {
        app(OrganisationContext::class)->forget();

        parent::tearDown();
    }

    public function test_without_the_rule_one_administrator_opts_the_project_out(): void
    {
        $this->command(['state' => 'off', '--as' => $this->first->email])
            ->expectsOutputToContain('role inheritance is now off')
            ->assertSuccessful()
            ->run();

        $this->assertFalse($this->inherits());
        $this->assertDatabaseHas('audit_events', ['action' => 'project.role_inheritance.changed']);

        // §8.2.9's consequence: the organisation role no longer reaches the project.
        $member = $this->member();
        $this->assertFalse($member->fresh()?->can(Capability::ProjectView->value, $this->project->fresh()));
    }

    /** 🛑 A second approver who can be the first is no second approver. */
    public function test_with_the_rule_on_a_change_waits_for_a_different_person(): void
    {
        $switch = $this->artisan('docup:organisations:inheritance-approval', [
            'organisation' => $this->organisation->slug,
            'state' => 'on',
            '--as' => $this->first->email,
        ]);
        $this->assertInstanceOf(PendingCommand::class, $switch);
        $switch->assertSuccessful()->run();
        $this->assertDatabaseHas('audit_events', ['action' => 'organisation.inheritance_approval.changed']);

        $this->command(['state' => 'off', '--as' => $this->first->email])
            ->expectsOutputToContain('requires a second approver')
            ->assertSuccessful()
            ->run();

        $this->assertTrue($this->inherits(), 'a request changes nothing');

        $request = DB::table('role_inheritance_requests')->where('project_id', $this->project->id)->value('id');
        $this->assertIsString($request);
        $hex = bin2hex($request);

        $this->command(['--approve' => $hex, '--as' => $this->first->email])
            ->expectsOutputToContain('a different person')
            ->assertFailed()
            ->run();

        $this->assertTrue($this->inherits());

        $this->command(['--approve' => $hex, '--as' => $this->second->email])
            ->expectsOutputToContain('now off')
            ->assertSuccessful()
            ->run();

        $this->assertFalse($this->inherits());
        $this->assertDatabaseHas('audit_events', ['action' => 'project.role_inheritance.approved']);

        // Single use: the same request cannot be approved twice.
        $this->command(['--approve' => $hex, '--as' => $this->second->email])->assertFailed()->run();
    }

    /**
     * Turning the rule off is one administrator's decision, immediate and
     * audited, as roles.md says; somebody without `organisation.update`
     * cannot turn it either way (RM-788, B06-13).
     */
    public function test_one_administrator_turns_the_rule_off_and_it_is_audited(): void
    {
        $inheritance = app(RoleInheritance::class);
        $inheritance->requireApproval($this->first, $this->organisation, true);
        $inheritance->requireApproval($this->first, $this->organisation->fresh() ?? $this->organisation, false);

        $this->assertFalse((bool) DB::table('organisations')->where('id', $this->organisation->id)->value('inheritance_change_approval'));
        $this->assertSame(2, DB::table('audit_events')->where('action', 'organisation.inheritance_approval.changed')->where('organisation_id', $this->organisation->id)->count());

        $this->expectException(InheritanceChangeRefused::class);
        $inheritance->requireApproval($this->member(), $this->organisation, true);
    }

    public function test_a_lapsed_request_cannot_be_approved(): void
    {
        DB::table('organisations')->where('id', $this->organisation->id)->update(['inheritance_change_approval' => true]);

        $this->command(['state' => 'off', '--as' => $this->first->email])->assertSuccessful()->run();
        DB::table('role_inheritance_requests')->where('project_id', $this->project->id)->update(['expires_at' => now()->subMinute()]);

        $hex = bin2hex((string) DB::table('role_inheritance_requests')->where('project_id', $this->project->id)->value('id'));

        $this->command(['--approve' => $hex, '--as' => $this->second->email])
            ->expectsOutputToContain('not pending')
            ->assertFailed()
            ->run();
    }

    public function test_a_member_without_the_capability_is_refused(): void
    {
        $member = $this->member();

        $this->command(['state' => 'off', '--as' => $member->email])
            ->expectsOutputToContain('project.inheritance.override')
            ->assertFailed()
            ->run();

        $this->assertTrue($this->inherits());
    }

    /**
     * 🛑 §8.2.9: the second approval needs the capability too (RM-763,
     * B53-5). Only the request path was tried with a member, so dropping the
     * check in RoleInheritance::approve() let any other account approve.
     */
    public function test_a_member_without_the_capability_cannot_be_the_second_approver(): void
    {
        $switch = $this->artisan('docup:organisations:inheritance-approval', [
            'organisation' => $this->organisation->slug,
            'state' => 'on',
            '--as' => $this->first->email,
        ]);
        $this->assertInstanceOf(PendingCommand::class, $switch);
        $switch->assertSuccessful()->run();

        $this->command(['state' => 'off', '--as' => $this->first->email])->assertSuccessful()->run();

        $request = DB::table('role_inheritance_requests')->where('project_id', $this->project->id)->value('id');
        $this->assertIsString($request);

        $this->command(['--approve' => bin2hex($request), '--as' => $this->member()->email])
            ->expectsOutputToContain('project.inheritance.override')
            ->assertFailed()
            ->run();

        $this->assertTrue($this->inherits(), 'a member supplied the second approval');
        $this->assertSame('pending', DB::table('role_inheritance_requests')->where('id', $request)->value('state'), 'and the request is still waiting for a real approver');
    }

    /** The flag as stored, read past any model cache. */
    private function inherits(): bool
    {
        return (bool) DB::table('projects')->where('id', $this->project->id)->value('inherit_organisation_roles');
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    private function command(array $parameters): PendingCommand
    {
        $pending = $this->artisan('docup:projects:inheritance', [
            'project' => $this->organisation->slug.'/'.$this->project->slug,
            ...$parameters,
        ]);
        $this->assertInstanceOf(PendingCommand::class, $pending);

        return $pending;
    }

    private function admin(): User
    {
        return $this->withRole(Role::OrgAdmin);
    }

    private function member(): User
    {
        return $this->withRole(Role::OrgMember);
    }

    private function withRole(Role $role): User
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

        return $user;
    }
}
