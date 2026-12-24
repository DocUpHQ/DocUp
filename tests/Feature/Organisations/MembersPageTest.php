<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Organisations;

use App\Auth\Capability;
use App\Auth\OrganisationContext;
use App\Auth\Role;
use App\Auth\RoleGrants;
use App\Auth\SessionStamps;
use App\Models\Invitation;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use App\Projects\RefusalWording;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * The organisation's people, roles and invitations in the dashboard
 * (§8.2.3, §8.2.4, §12.1; §17 P48 D3, RM-320).
 *
 * Read with `organisation.view`; roles changed with `organisation.role.assign`
 * and invitations with `organisation.member.invite`, as the API splits them.
 * These hold that split, 404 for everyone else (§8.2.2), the last
 * administrator kept, nobody from elsewhere granted, and an invitation's link
 * shown once and never stored.
 */
final class MembersPageTest extends TestCase
{
    use DatabaseTransactions;

    private Organisation $organisation;

    private User $admin;

    private string $adminRole;

    protected function setUp(): void
    {
        parent::setUp();

        $context = app(OrganisationContext::class);
        $context->spanAllOrganisations();
        $this->organisation = Organisation::query()->create(['name' => 'Members Co', 'slug' => 'members-'.bin2hex(random_bytes(4))]);
        $context->forget();

        $this->admin = User::factory()->create(['name' => 'Admin']);
        $this->adminRole = $this->grant($this->admin, Role::OrgAdmin);
    }

    /** A member sees who is here, in words, and is offered no change. */
    public function test_a_member_reads_the_people_and_changes_nothing(): void
    {
        $member = User::factory()->create(['name' => 'Ada']);
        $this->grant($member, Role::OrgMember);

        $this->actingAs($member)->get($this->url())->assertOk()->assertInertia(
            fn (AssertableInertia $page): AssertableInertia => $page
                ->component('Organisations/Members')
                ->has('people', 2)
                ->where('people.0.name', 'Ada')
                ->where('people.0.roles.0.role', Role::OrgMember->value)
                ->where('people.0.roles.0.project', null)
                ->where('invitations', [])
                ->where('may', ['assign' => false, 'invite' => false])
                ->where('me', $member->uuid),
        );

        $this->actingAs($member)->post($this->url('/roles'), ['user' => $member->uuid, 'role' => Role::OrgAdmin->value])->assertNotFound();
        $this->actingAs($member)->post($this->url('/invitations'), ['email' => 'x@example.test', 'role' => Role::OrgMember->value])->assertNotFound();
        $this->actingAs($member)->delete($this->url('/roles/'.Uuid::toText($this->adminRole)))->assertNotFound();
    }

    /** 🛑 §8.2.2: somebody from elsewhere is told none of it exists. */
    public function test_an_outsider_is_told_nothing_exists(): void
    {
        $this->actingAs(User::factory()->create())->get($this->url())->assertNotFound();
    }

    /** An administrator gives somebody here a role on a project, and takes it away. */
    public function test_an_administrator_gives_and_takes_a_role(): void
    {
        $member = User::factory()->create();
        $this->grant($member, Role::OrgMember);
        $project = $this->project();

        $this->actingAs($this->admin)->from($this->url())->post($this->url('/roles'), [
            'user' => $member->uuid,
            'role' => Role::ProjectWriter->value,
            'project' => $project->uuid,
        ])->assertRedirect($this->url())->assertSessionHas('status', 'granted');

        $row = DB::table('role_assignments')->where('subject_id', $member->id)->where('role', Role::ProjectWriter->value)->first();
        $this->assertNotNull($row);
        $this->assertSame($project->id, $row->scope_id);

        $this->actingAs($this->admin)->get($this->url())->assertInertia(
            fn (AssertableInertia $page): AssertableInertia => $page->where(
                'people',
                fn (Collection $people): bool => $people->firstWhere('id', $member->uuid)['roles'][1]['project'] === 'Guide',
            ),
        );

        $this->actingAs($this->admin)->from($this->url())
            ->delete($this->url('/roles/'.Uuid::toText($row->id)))
            ->assertSessionHas('status', 'revoked');
        $this->assertFalse(DB::table('role_assignments')->where('id', $row->id)->exists());
    }

    /** 🛑 The organisation's last administrator is kept, and the refusal says why. */
    public function test_the_last_administrator_is_kept(): void
    {
        $this->actingAs($this->admin)->from($this->url())
            ->delete($this->url('/roles/'.Uuid::toText($this->adminRole)))
            ->assertSessionHasErrors(['member' => RefusalWording::member('role.last_organisation_administrator')]);

        $this->assertTrue(DB::table('role_assignments')->where('id', $this->adminRole)->exists());
    }

    /**
     * 🛑 RM-341: the page never offers to remove the last administrator, and
     * offers it again as soon as there is a second.
     */
    public function test_the_last_administrators_role_is_not_offered_for_removal(): void
    {
        $flag = function (): ?bool {
            $people = $this->actingAs($this->admin)->get($this->url())->viewData('page')['props']['people'];

            foreach ($people as $person) {
                foreach ($person['roles'] as $role) {
                    if ($role['id'] === Uuid::toText($this->adminRole)) {
                        return $role['last_admin'];
                    }
                }
            }

            return null;
        };

        $this->assertTrue($flag());

        $second = User::factory()->create();
        $this->grant($second, Role::OrgAdmin);

        $this->assertFalse($flag());
    }

    /**
     * 🛑 RM-341: with two administrators one may go, and then the other may
     * not. The count is taken under a lock on the organisation's row, so two
     * removals at the same moment cannot each count two and both succeed.
     */
    public function test_the_count_and_the_removal_are_one_locked_step(): void
    {
        $second = User::factory()->create();
        $secondRole = $this->grant($second, Role::OrgAdmin);

        DB::enableQueryLog();
        $this->actingAs($this->admin)->from($this->url())
            ->delete($this->url('/roles/'.Uuid::toText($secondRole)))
            ->assertSessionHas('status', 'revoked');
        $locked = array_filter(
            DB::getQueryLog(),
            static fn (array $query): bool => preg_match('/from `organisations`.*for update/i', $query['query']) === 1,
        );
        DB::disableQueryLog();
        $this->assertNotEmpty($locked, 'the organisation row was not locked while counting');

        $this->actingAs($this->admin)->from($this->url())
            ->delete($this->url('/roles/'.Uuid::toText($this->adminRole)))
            ->assertSessionHasErrors(['member' => RefusalWording::member('role.last_organisation_administrator')]);

        $this->assertSame(1, app(RoleGrants::class)->administratorCount($this->organisation->id));
    }

    /**
     * 🛑 Only somebody already here is given a role, and never an
     * installation role; a newcomer is invited.
     */
    public function test_nobody_from_elsewhere_and_no_installation_role(): void
    {
        $stranger = User::factory()->create();

        $this->actingAs($this->admin)->post($this->url('/roles'), ['user' => $stranger->uuid, 'role' => Role::OrgMember->value])->assertNotFound();
        $this->actingAs($this->admin)->from($this->url())
            ->post($this->url('/roles'), ['user' => $this->admin->uuid, 'role' => Role::InstallationOwner->value])
            ->assertSessionHasErrors('role');

        $this->assertSame(0, DB::table('role_assignments')->where('subject_id', $stranger->id)->count());
        $this->assertSame(0, DB::table('role_assignments')->where('subject_id', $this->admin->id)->where('scope_type', 'installation')->count());
    }

    /**
     * 🛑 §8.2.4: the link is shown on the one page the form returns to and
     * only its hash is stored; the waiting list shows the address, never the
     * link; withdrawing ends it.
     */
    public function test_an_invitation_link_is_shown_once_and_withdrawing_ends_it(): void
    {
        $response = $this->actingAs($this->admin)->from($this->url())->post($this->url('/invitations'), [
            'email' => 'New@Example.test',
            'role' => Role::OrgMember->value,
        ])->assertRedirect($this->url());

        /*
         * Captured through the assertion rather than read with `session()`:
         * Larastan resolves that helper by building the session driver, which
         * is encrypted and needs an application key CI's analysis has not got.
         */
        $issued = null;
        $response->assertSessionHas('members.issued', function (mixed $value) use (&$issued): bool {
            $issued = $value;

            return is_array($value);
        });
        $this->assertIsArray($issued);
        $this->assertSame('new@example.test', $issued['email']);
        $code = substr((string) $issued['url'], (int) strrpos((string) $issued['url'], '/') + 1);

        $stored = Invitation::query()->withoutGlobalScopes()->where('email', 'new@example.test')->sole();
        $this->assertNotSame($code, $stored->token_hash);

        // The page the form returns to shows the link; the next one does not.
        $this->actingAs($this->admin)->get($this->url())->assertInertia(
            fn (AssertableInertia $p): AssertableInertia => $p->hasFlash('issued.url', $issued['url'])->missing('issued'),
        );
        $page = $this->actingAs($this->admin)->get($this->url())->assertOk();
        $this->assertStringNotContainsString($code, (string) $page->getContent());
        $page->assertInertia(fn (AssertableInertia $p): AssertableInertia => $p
            ->where('invitations.0.email', 'new@example.test')
            ->missingFlash('issued'));

        $this->actingAs($this->admin)->from($this->url())
            ->delete($this->url('/invitations/'.$stored->uuid))
            ->assertSessionHas('status', 'withdrawn');
        $this->assertNotNull($stored->refresh()->revoked_at);
        $this->actingAs($this->admin)->delete($this->url('/invitations/'.$stored->uuid))->assertNotFound();
    }

    /**
     * 🛑 §8.2.2: another organisation's role assignment and invitation, sent
     * to this organisation's URL by its own administrator, are 404 and
     * untouched (RM-771, B60-10).
     */
    public function test_another_organisations_role_and_invitation_are_not_found_here(): void
    {
        $context = app(OrganisationContext::class);
        $context->spanAllOrganisations();
        $other = Organisation::query()->create(['name' => 'Elsewhere', 'slug' => 'elsewhere-'.bin2hex(random_bytes(4))]);
        $context->forget();

        $theirAdmin = User::factory()->create();
        $theirMember = User::factory()->create();
        $this->grant($theirAdmin, Role::OrgAdmin, in: $other);
        $theirRole = $this->grant($theirMember, Role::OrgMember, in: $other);

        $this->actingAs($theirAdmin)->post('/o/'.$other->slug.'/members/invitations', [
            'email' => 'theirs@example.test',
            'role' => Role::OrgMember->value,
        ])->assertRedirect();
        $theirInvitation = Invitation::query()->withoutGlobalScopes()->where('email', 'theirs@example.test')->sole();
        $this->assertSame($other->id, $theirInvitation->organisation_id);

        $this->actingAs($this->admin)->delete($this->url('/roles/'.Uuid::toText($theirRole)))->assertNotFound();
        $this->actingAs($this->admin)->delete($this->url('/invitations/'.$theirInvitation->uuid))->assertNotFound();

        $this->assertTrue(DB::table('role_assignments')->where('id', $theirRole)->exists(), 'their role is untouched');
        $this->assertNull($theirInvitation->refresh()->revoked_at, 'their invitation is untouched');
    }

    /** A project invitation without its project is refused in words. */
    public function test_a_project_invitation_needs_its_project(): void
    {
        $this->actingAs($this->admin)->from($this->url())->post($this->url('/invitations'), [
            'email' => 'writer@example.test',
            'role' => Role::ProjectWriter->value,
        ])->assertSessionHasErrors(['invitation' => RefusalWording::member('invitation.scope_needs_subject')]);
    }

    /** 🛑 A role on a project the reader may not open is not shown. */
    public function test_a_role_on_a_project_the_reader_cannot_open_is_not_shown(): void
    {
        $project = $this->project();
        $member = User::factory()->create();
        $this->grant($member, Role::OrgMember);
        $this->grant($member, Role::ProjectWriter, $project->id);

        Gate::before(static fn (User $user, string $ability): ?bool => $ability === Capability::ProjectView->value ? false : null);

        $this->actingAs($this->admin)->get($this->url())->assertInertia(
            fn (AssertableInertia $page): AssertableInertia => $page
                ->where('projects', [])
                ->where('people', fn (Collection $people): bool => count($people->firstWhere('id', $member->uuid)['roles']) === 1),
        );
    }

    /** 🛑 §8.13.5: a change needs a password typed in the window; reading does not. */
    public function test_every_change_needs_a_recent_password(): void
    {
        $member = User::factory()->create();
        $this->grant($member, Role::OrgMember);
        $stale = [...SessionStamps::fresh(), SessionStamps::CONFIRMED_AT => now()->subHours(2)->getTimestamp()];

        $this->actingAs($this->admin)->withSession($stale)->post($this->url('/roles'), ['user' => $member->uuid, 'role' => Role::OrgAdmin->value])->assertRedirect();
        $this->actingAs($this->admin)->withSession($stale)->post($this->url('/invitations'), ['email' => 'late@example.test', 'role' => Role::OrgMember->value])->assertRedirect();
        $this->actingAs($this->admin)->withSession($stale)->get($this->url())->assertOk();

        $this->assertSame(0, DB::table('role_assignments')->where('subject_id', $member->id)->where('role', Role::OrgAdmin->value)->count());
        $this->assertFalse(Invitation::query()->withoutGlobalScopes()->where('email', 'late@example.test')->exists());
    }

    /** RM-342: every role the page can offer is explained, in both languages. */
    public function test_every_role_offered_is_explained_in_both_languages(): void
    {
        foreach (['en', 'fr'] as $locale) {
            foreach (Role::grantableInAnOrganisation() as $role) {
                $key = "dashboard.members.role_help.describe.{$role}";
                $this->assertNotSame($key, __($key, [], $locale), "{$locale}: {$role} is not explained");
                $this->assertNotSame("dashboard.members.roles.{$role}", __("dashboard.members.roles.{$role}", [], $locale));
            }
        }
    }

    /**
     * 🛑 A role's description names deletion and the access simulator when the
     * role can do them. The guide says a role gives nothing more than it
     * lists, and a Project administrator's left out that it can delete the
     * project (RM-784, B38-5).
     */
    public function test_a_role_description_names_deletion_and_the_simulator(): void
    {
        $words = [
            'en' => ['delete' => 'delete', 'simulate' => 'who may read what'],
            'fr' => ['delete' => 'supprime', 'simulate' => 'qui peut lire quoi'],
        ];

        foreach (Role::grantableInAnOrganisation() as $value) {
            $role = Role::from($value);
            $holds = $role->capabilities();

            foreach ($words as $locale => $word) {
                $description = (string) __("dashboard.members.role_help.describe.{$role->value}", [], $locale);

                if (in_array(Capability::ProjectDelete, $holds, true)) {
                    $this->assertStringContainsString($word['delete'], $description, "{$locale}: {$role->value} can delete a project");
                }

                // An organisation administrator manages everything, the simulator included, in so many words.
                if (in_array(Capability::ProjectPolicySimulate, $holds, true) && $role !== Role::OrgAdmin) {
                    $this->assertStringContainsString($word['simulate'], $description, "{$locale}: {$role->value} can test who may read what");
                }
            }
        }
    }

    /** Every worded refusal is a real one, in both languages. */
    public function test_every_worded_refusal_is_a_real_one_in_both_languages(): void
    {
        foreach (['en', 'fr'] as $locale) {
            app()->setLocale($locale);

            foreach (array_keys((array) __('dashboard.members.refused')) as $key) {
                if ($key === 'other') {
                    continue;
                }

                [$area, $reason] = explode('_', (string) $key, 2);
                $this->assertContains($area, ['role', 'invitation'], $locale.': '.$key);
                $this->assertStringEndsWith(' ('.$area.'.'.$reason.')', RefusalWording::member($area.'.'.$reason));
            }
        }
    }

    private function url(string $path = ''): string
    {
        return '/o/'.$this->organisation->slug.'/members'.$path;
    }

    private function project(): Project
    {
        $context = app(OrganisationContext::class);
        $context->for($this->organisation->id);
        $project = Project::query()->create(['slug' => 'guide-'.bin2hex(random_bytes(3)), 'name' => 'Guide']);
        $context->forget();

        return $project;
    }

    /** @return string the assignment's raw identifier */
    private function grant(User $user, Role $role, ?string $projectId = null, ?Organisation $in = null): string
    {
        $id = Uuid::v7();
        $organisation = $in ?? $this->organisation;

        DB::table('role_assignments')->insert([
            'id' => $id,
            'organisation_id' => $organisation->id,
            'subject_type' => 'user',
            'subject_id' => $user->id,
            'role' => $role->value,
            'scope_type' => $projectId === null ? 'organisation' : 'project',
            'scope_id' => $projectId ?? $organisation->id,
            'source' => 'manual',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $id;
    }
}
