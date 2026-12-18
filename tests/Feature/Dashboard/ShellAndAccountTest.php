<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Dashboard;

use App\Auth\OrganisationContext;
use App\Auth\Role;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * RM-318 (§17 P48): the dashboard's shell, the account page and an
 * organisation's overview.
 *
 * 🛑 The owner of the first real installation (zeus, RM-84) could not find a
 * way to change their password: no page linked to one. These pin that every
 * signed-in page carries the shell with a way to the account, that the account
 * page changes the password through Fortify's rules, and that the shell and
 * the overview never show another tenant.
 */
final class ShellAndAccountTest extends TestCase
{
    use DatabaseTransactions;

    private OrganisationContext $context;

    protected function setUp(): void
    {
        parent::setUp();

        $this->context = app(OrganisationContext::class);
        $this->context->spanAllOrganisations();
    }

    protected function tearDown(): void
    {
        $this->context->forget();

        parent::tearDown();
    }

    public function test_every_signed_in_page_carries_the_shell_with_only_the_persons_organisations(): void
    {
        $mine = $this->organisation('Mine');
        $theirs = $this->organisation('Theirs');
        $person = User::factory()->create();
        $this->grant($person, Role::OrgAdmin, $mine);

        $this->actingAs($person)
            ->get('/dashboard')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('shell.user.email', $person->email)
                ->where('shell.current', null)
                ->has('shell.organisations', 1)
                ->where('shell.organisations.0.slug', $mine->slug)
                ->where('shell.can.audit_export', false));

        $this->assertNotSame($mine->slug, $theirs->slug);
    }

    public function test_inside_an_organisation_the_shell_names_it_and_offers_what_the_role_allows(): void
    {
        $organisation = $this->organisation('Acme');
        $person = User::factory()->create();
        $this->grant($person, Role::OrgAdmin, $organisation);

        $this->actingAs($person)
            ->get('/o/'.$organisation->slug.'/projects')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('shell.current.slug', $organisation->slug)
                ->where('shell.can.repositories', true));
    }

    /** The account page keeps the organisation, and only while the person can still open it. */
    public function test_a_page_outside_any_organisation_keeps_the_last_one_while_it_is_still_open_to_them(): void
    {
        $organisation = $this->organisation('Kept');
        $person = User::factory()->create();
        $this->grant($person, Role::OrgAdmin, $organisation);

        $this->actingAs($person)->get('/o/'.$organisation->slug.'/projects')->assertOk();

        $this->get('/account')
            ->assertInertia(fn (Assert $page) => $page->where('shell.current.slug', $organisation->slug));

        DB::table('role_assignments')->where('subject_id', $person->id)->delete();

        $this->get('/account')
            ->assertInertia(fn (Assert $page) => $page->where('shell.current', null));
    }

    public function test_a_guest_page_has_no_shell(): void
    {
        $this->get('/login')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('shell', null));
    }

    public function test_the_account_page_is_reachable_by_anyone_signed_in_and_by_no_guest(): void
    {
        $person = User::factory()->create(['name' => 'Ada Lovelace']);

        $this->actingAs($person)
            ->get('/account')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Account/Show')
                ->where('account.name', 'Ada Lovelace')
                ->where('account.email', $person->email)
                ->where('two_factor', false)
                ->where('t.save_password', __('account.save_password')));

        $this->app['auth']->forgetGuards();
        $this->flushSession();

        $this->get('/account')->assertRedirect(route('login'));
    }

    /** The form's target, with the answers the page reads. */
    public function test_the_password_form_changes_the_password_and_the_page_says_so(): void
    {
        $person = User::factory()->create();

        $this->actingAs($person)
            ->from('/account')
            ->put('/user/password', [
                'current_password' => 'password',
                'password' => 'A-new-and-long-password-1',
                'password_confirmation' => 'A-new-and-long-password-1',
            ])
            ->assertRedirect('/account')
            ->assertSessionHasNoErrors();

        $this->get('/account')
            ->assertInertia(fn (Assert $page) => $page->where('status', 'password-updated'));

        $this->assertTrue(password_verify('A-new-and-long-password-1', (string) $person->fresh()?->password));
    }

    public function test_a_wrong_current_password_comes_back_in_the_bag_the_page_reads(): void
    {
        $person = User::factory()->create();

        $this->actingAs($person)
            ->from('/account')
            ->put('/user/password', [
                'current_password' => 'not-it',
                'password' => 'A-new-and-long-password-1',
                'password_confirmation' => 'A-new-and-long-password-1',
            ])
            ->assertRedirect('/account')
            ->assertSessionHasErrorsIn('updatePassword', ['current_password']);
    }

    public function test_the_overview_counts_this_organisations_projects_and_no_one_elses(): void
    {
        $organisation = $this->organisation('Counted');
        $other = $this->organisation('Elsewhere');
        $this->project($organisation, 'public');
        $this->project($organisation, 'members');
        $this->project($other, 'public');

        $person = User::factory()->create();
        $this->grant($person, Role::OrgAdmin, $organisation);

        $this->actingAs($person)
            ->get('/o/'.$organisation->slug)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Organisations/Overview')
                ->where('organisation.slug', $organisation->slug)
                ->where('stats.projects', 2)
                ->where('stats.public_projects', 1)
                ->where('recent_builds', [])
                ->where('window_days', 7));
    }

    public function test_the_overview_of_an_organisation_the_person_has_no_role_in_is_a_404(): void
    {
        $organisation = $this->organisation('Closed');

        $this->actingAs(User::factory()->create())
            ->get('/o/'.$organisation->slug)
            ->assertNotFound();
    }

    private function organisation(string $name): Organisation
    {
        return Organisation::query()->create([
            'name' => $name,
            'slug' => 'shell-'.bin2hex(random_bytes(4)),
        ]);
    }

    private function project(Organisation $organisation, string $visibility): Project
    {
        $this->context->for($organisation->id);

        $project = Project::query()->create([
            'slug' => 'p-'.bin2hex(random_bytes(3)),
            'name' => 'A project',
            'visibility' => $visibility,
        ]);

        $this->context->spanAllOrganisations();

        return $project;
    }

    private function grant(User $person, Role $role, Organisation $organisation): void
    {
        DB::table('role_assignments')->insert([
            'id' => Uuid::toBytes(Uuid::v7()),
            'organisation_id' => $organisation->id,
            'subject_type' => 'user',
            'subject_id' => $person->id,
            'scope_type' => 'organisation',
            'scope_id' => $organisation->id,
            'role' => $role->value,
            'source' => 'manual',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
