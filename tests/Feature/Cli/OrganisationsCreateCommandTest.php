<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Cli;

use App\Auth\Capability;
use App\Auth\InstallationOwners;
use App\Auth\OrganisationContext;
use App\Auth\Role;
use App\Models\Organisation;
use App\Models\User;
use App\Organisations\Organisations;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\PendingCommand;
use Tests\TestCase;

/**
 * `docup:organisations:create` (Phase 42, RM-22 O-01): a tenant from a
 * terminal, with an administrator inside it.
 *
 * 🛑 The administrator is the point. {@see Organisations::create()}
 * grants nobody anything, and an installation role does not reach inside a
 * tenant, so an organisation created without one is an organisation nobody
 * can manage.
 */
final class OrganisationsCreateCommandTest extends TestCase
{
    use DatabaseTransactions;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        app(OrganisationContext::class)->spanAllOrganisations();

        $this->owner = User::factory()->create();
        app(InstallationOwners::class)->grant($this->owner, 'test');
    }

    protected function tearDown(): void
    {
        app(OrganisationContext::class)->forget();

        parent::tearDown();
    }

    public function test_the_owner_creates_an_organisation_and_administers_it(): void
    {
        $slug = 'cli-'.bin2hex(random_bytes(4));

        $this->command(['slug' => $slug, 'name' => 'CLI Co', '--as' => $this->owner->email])
            ->expectsOutputToContain('is its org_admin')
            ->assertSuccessful()
            ->run();

        $organisation = Organisation::query()->where('slug', $slug)->first();
        $this->assertInstanceOf(Organisation::class, $organisation);
        // A role row, not a capability check: the owner holds
        // `organisation.role.assign` installation-wide (Role::InstallationOwner),
        // so asking `can()` would pass without the command doing anything.
        $this->assertSame([Role::OrgAdmin->value], $this->rolesIn($organisation, $this->owner));
        $this->assertDatabaseHas('audit_events', ['action' => 'organisation.created']);
    }

    public function test_the_administrator_may_be_someone_else(): void
    {
        $slug = 'cli-'.bin2hex(random_bytes(4));
        $admin = User::factory()->create();

        $this->command(['slug' => $slug, 'name' => 'Theirs', '--admin' => $admin->email, '--as' => $this->owner->email])
            ->assertSuccessful()
            ->run();

        $organisation = Organisation::query()->where('slug', $slug)->first();
        $this->assertInstanceOf(Organisation::class, $organisation);
        $this->assertTrue($admin->fresh()?->can(Capability::OrganisationRoleAssign->value, $organisation->id));
        $this->assertSame([Role::OrgAdmin->value], $this->rolesIn($organisation, $admin));
        $this->assertSame([], $this->rolesIn($organisation, $this->owner));
    }

    /** @return list<string> the roles a role row gives this person inside the organisation */
    private function rolesIn(Organisation $organisation, User $user): array
    {
        return array_values(array_map(
            static fn (mixed $role): string => is_string($role) ? $role : '',
            DB::table('role_assignments')
                ->where('organisation_id', $organisation->id)
                ->where('subject_type', 'user')
                ->where('subject_id', $user->id)
                ->pluck('role')
                ->all(),
        ));
    }

    /** 🛑 §8.13.6's capability, checked for a person even on the host. */
    public function test_someone_without_the_capability_is_refused(): void
    {
        $nobody = User::factory()->create();
        $slug = 'cli-'.bin2hex(random_bytes(4));

        $this->command(['slug' => $slug, 'name' => 'Nope', '--as' => $nobody->email])
            ->expectsOutputToContain('installation.organisation.create')
            ->assertFailed()
            ->run();

        $this->assertSame(0, DB::table('organisations')->where('slug', $slug)->count());
    }

    public function test_a_taken_slug_is_refused(): void
    {
        $slug = 'cli-'.bin2hex(random_bytes(4));

        $this->command(['slug' => $slug, 'name' => 'First', '--as' => $this->owner->email])->assertSuccessful()->run();
        $this->command(['slug' => $slug, 'name' => 'Second', '--as' => $this->owner->email])->assertFailed()->run();
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    private function command(array $parameters): PendingCommand
    {
        $pending = $this->artisan('docup:organisations:create', $parameters);
        $this->assertInstanceOf(PendingCommand::class, $pending);

        return $pending;
    }
}
