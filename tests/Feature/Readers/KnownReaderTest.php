<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Readers;

use App\Access\ReaderContext;
use App\Auth\AccessLevel;
use App\Auth\InstallationOwners;
use App\Auth\OrganisationContext;
use App\Auth\Role;
use App\Auth\RoleAssignments;
use App\Auth\RoleResolver;
use App\Auth\Scope;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use App\Readers\KnownReader;
use App\Readers\ReaderResolver;
use App\Readers\ReaderSessions;
use App\Readers\SessionRecord;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 🛑 §12.3: reading a reader's roles, identity and break-glass for several
 * projects at once gives each project exactly what asking for it alone gives.
 *
 * An agent's search asks about 25 projects in one request (§8.24.5). The
 * projects here differ in every way that changes the answer, so a fact that
 * leaked from one to the next would change a level.
 */
final class KnownReaderTest extends TestCase
{
    use DatabaseTransactions;

    private Organisation $organisation;

    /** @var array<string, Project> */
    private array $projects = [];

    protected function setUp(): void
    {
        parent::setUp();

        app(OrganisationContext::class)->spanAllOrganisations();
        $this->organisation = $this->organisation();

        foreach (['inheriting', 'opted-out', 'assigned', 'elsewhere'] as $name) {
            $organisation = $name === 'elsewhere' ? $this->organisation() : $this->organisation;
            app(OrganisationContext::class)->for($organisation->id);
            $this->projects[$name] = Project::query()->create(['slug' => $name.'-'.bin2hex(random_bytes(3)), 'name' => $name, 'visibility' => 'members']);
        }

        // Assigned here on its own account, so it opts out too: only its own role reaches it.
        DB::table('projects')->whereIn('id', [$this->projects['opted-out']->id, $this->projects['assigned']->id])->update(['inherit_organisation_roles' => false]);
        app(OrganisationContext::class)->spanAllOrganisations();
        $this->projects = array_map(static fn (Project $project): Project => Project::query()->findOrFail($project->id), $this->projects);
    }

    protected function tearDown(): void
    {
        app(OrganisationContext::class)->forget();

        parent::tearDown();
    }

    public function test_each_project_gets_the_level_it_gives_alone(): void
    {
        $user = User::factory()->create();
        $this->grant($user, Role::OrgMember, Scope::Organisation, $this->organisation->id);
        $this->grant($user, Role::ProjectAdmin, Scope::Project, $this->projects['assigned']->id);

        $this->assertSame(
            ['inheriting' => AccessLevel::Members, 'opted-out' => AccessLevel::Authenticated, 'assigned' => AccessLevel::Members, 'elsewhere' => AccessLevel::Authenticated],
            $this->levels($user->id),
        );
    }

    public function test_an_installation_role_reaches_every_project(): void
    {
        $user = User::factory()->create();
        $this->grant($user, Role::InstallationOwner, Scope::Installation, null);

        $this->assertSame([AccessLevel::Members], array_values(array_unique($this->levels($user->id), SORT_REGULAR)));
    }

    public function test_a_lapsed_role_reaches_none(): void
    {
        $user = User::factory()->create();
        $this->grant($user, Role::OrgMember, Scope::Organisation, $this->organisation->id);
        DB::table('role_assignments')->where('subject_id', $user->id)->update(['expires_at' => now()->subMinute()]);

        $this->assertSame([AccessLevel::Authenticated], array_values(array_unique($this->levels($user->id), SORT_REGULAR)));
    }

    /** A user deleted since the connection was made is nobody, on every project. */
    public function test_a_user_who_is_gone_is_anonymous(): void
    {
        $this->assertSame([AccessLevel::Public], array_values(array_unique($this->levels(Uuid::v7()), SORT_REGULAR)));
    }

    public function test_a_users_roles_are_the_same_read_together(): void
    {
        $user = User::factory()->create();
        $this->grant($user, Role::OrgMember, Scope::Organisation, $this->organisation->id);
        $this->grant($user, Role::ProjectAdmin, Scope::Project, $this->projects['assigned']->id);
        $roles = app(RoleResolver::class);
        $together = $roles->rolesForEach($user, array_values($this->projects));

        foreach ($this->projects as $name => $project) {
            $this->assertEqualsCanonicalizing($roles->rolesFor($user, $project), $together[$project->id], $name);
        }

        $this->assertSame([Role::ProjectAdmin], $together[$this->projects['assigned']->id]);
        $this->assertSame([], $roles->rolesForEach($user, []));
    }

    /** §8.12.20: an open window is on one project, and reaches no other read beside it. */
    public function test_break_glass_stays_on_its_own_project(): void
    {
        $user = User::factory()->create();
        // A window lasts only while its holder is an installation owner (RM-485).
        app(InstallationOwners::class)->grant($user, 'test');
        $grant = Uuid::v7();
        DB::table('break_glass_grants')->insert([
            'id' => $grant,
            'organisation_id' => $this->organisation->id,
            'project_id' => $this->projects['opted-out']->id,
            'user_id' => $user->id,
            'reason' => 'A test of one window',
            'opened_at' => now(),
            'expires_at' => now()->addMinutes(10),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $known = app(ReaderResolver::class)->knownOn($this->record($user->id), array_values($this->projects));

        $this->assertSame($grant, $known->breakGlassOn($this->projects['opted-out']->id));
        $this->assertNull($known->breakGlassOn($this->projects['inheriting']->id));
        $this->assertNull($known->breakGlassOn($this->projects['elsewhere']->id));
    }

    /** 🛑 Facts read for one session or project never answer for another. */
    public function test_facts_answer_only_for_what_they_were_read_for(): void
    {
        $session = $this->record(Uuid::v7());
        $known = new KnownReader($session->id, ['project-one-bytes' => ReaderContext::member($session->id)], [], null);

        $this->assertSame(AccessLevel::Members, $known->contextOn($session, 'project-one-bytes')->level);

        foreach ([[$session, 'project-two-bytes'], [$this->record(Uuid::v7()), 'project-one-bytes']] as [$asking, $project]) {
            try {
                $known->contextOn($asking, $project);
                $this->fail('facts read for something else were used');
            } catch (\LogicException $refused) {
                $this->assertStringContainsString('were not read for this session and project', $refused->getMessage());
            }
        }
    }

    /** @return array<string, AccessLevel> each project's level read together, having checked it against the read alone */
    private function levels(string $userId): array
    {
        $session = $this->record($userId);
        $known = app(ReaderResolver::class)->knownOn($session, array_values($this->projects));
        $levels = [];

        foreach ($this->projects as $name => $project) {
            $together = $known->contextOn($session, $project->id);
            $this->assertEquals(app(ReaderSessions::class)->contextFor($session, $project), $together, $name);
            $levels[$name] = $together->level;
        }

        return $levels;
    }

    private function record(string $userId): SessionRecord
    {
        return new SessionRecord(
            id: Uuid::v7(),
            organisationId: $this->organisation->id,
            projectId: '',
            domainId: '',
            userId: $userId,
            readerIdentityId: null,
        );
    }

    private function grant(User $user, Role $role, Scope $scope, ?string $scopeId): void
    {
        app(RoleAssignments::class)->grant(
            user: $user,
            role: $role,
            scope: $scope,
            scopeId: $scopeId,
            organisationId: $scope === Scope::Installation ? null : $this->organisation->id,
            source: 'manual',
        );
    }

    private function organisation(): Organisation
    {
        return Organisation::query()->create(['name' => 'Known Co', 'slug' => 'known-'.bin2hex(random_bytes(4))]);
    }
}
