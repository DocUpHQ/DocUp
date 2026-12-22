<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Projects;

use App\Auth\AccessLevel;
use App\Auth\OrganisationContext;
use App\Auth\Role;
use App\Auth\SessionStamps;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * RM-368: a project's visibility is changed on its own page, as the create
 * form promises ("This can be changed later, on the project's page").
 *
 * The route and its capability, step-up and audit already existed; nothing
 * offered them. These hold that the page offers the control to exactly the
 * people the route lets through, and that a change through it is the same
 * audited change the API makes.
 */
final class ProjectVisibilityPageTest extends TestCase
{
    use DatabaseTransactions;

    private OrganisationContext $context;

    private Organisation $organisation;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Cache::flush();
        $this->context = app(OrganisationContext::class);
        $this->context->spanAllOrganisations();

        $this->organisation = Organisation::query()->create([
            'name' => 'Visibility Co',
            'slug' => 'vis-'.bin2hex(random_bytes(4)),
        ]);
        $this->context->for($this->organisation->id);
        $this->project = Project::query()->create([
            'slug' => 'vis-'.bin2hex(random_bytes(3)),
            'name' => 'Visibility Demo',
            'visibility' => 'members',
        ]);
    }

    protected function tearDown(): void
    {
        $this->context->forget();

        parent::tearDown();
    }

    /** An administrator is offered the control, and a change through it is made, audited and reported. */
    public function test_an_administrator_changes_the_visibility_on_the_project_page(): void
    {
        $admin = $this->userWithRole(Role::OrgAdmin);

        $this->as($admin)->get($this->url())->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Projects/Show')
            ->where('mayChangeVisibility', true)
            ->where('visibilityChanged', null)
            ->where('t.change_visibility', 'Change visibility'));

        $this->as($admin)->patch($this->url('/visibility'), ['visibility' => 'public'])
            ->assertRedirect($this->url())
            ->assertSessionHas('visibility_changed', 'public');

        $this->assertSame(AccessLevel::Public, $this->project->refresh()->visibility);
        $this->assertTrue(
            DB::table('audit_events')
                ->where('action', 'project.visibility.changed')
                ->where('subject_id', $this->project->id)
                ->exists(),
            'the change is audited as the API\'s is',
        );

        $this->as($admin)->withSession(['visibility_changed' => 'public'])->get($this->url())
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('project.visibility', 'public')
                ->where('visibilityChanged', 'public'));
    }

    /** 🛑 A member is not offered the control, and the route answers 404, as every project write does. */
    public function test_a_member_is_neither_offered_the_control_nor_let_through(): void
    {
        $member = $this->userWithRole(Role::OrgMember);

        $this->as($member)->get($this->url())->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('mayChangeVisibility', false));

        $this->as($member)->patch($this->url('/visibility'), ['visibility' => 'public'])->assertNotFound();
        $this->assertSame(AccessLevel::Members, $this->project->refresh()->visibility);
    }

    /** The create form's promise is the page's: its help names the project page. */
    public function test_the_create_forms_promise_names_this_page(): void
    {
        $this->assertStringContainsString('project’s page', (string) __('dashboard.project_create.visibility_help'));
    }

    /** A signed-in request with a fresh step-up stamp, as a session that just signed in has. */
    private function as(User $user): static
    {
        return $this->actingAs($user)->withSession(SessionStamps::fresh());
    }

    private function url(string $suffix = ''): string
    {
        return '/o/'.$this->organisation->slug.'/projects/'.$this->project->slug.$suffix;
    }

    private function userWithRole(Role $role): User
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
