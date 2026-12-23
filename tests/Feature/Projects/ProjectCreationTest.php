<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Projects;

use App\Auth\Deletions;
use App\Auth\OrganisationContext;
use App\Auth\Role;
use App\Auth\SessionStamps;
use App\Domains\DomainRejection;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use App\Projects\ProjectRefused;
use App\Projects\ProjectRejection;
use App\Projects\Projects;
use App\Projects\RefusalWording;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * RM-319 (§17 P48, D2): creating a project from the dashboard.
 *
 * The API could create a project and the dashboard could not, so a new
 * installation's owner needed a terminal for the first thing they did. These
 * hold the form to the API's behaviour: the same service, the same
 * capability, the same refusals, and §8.13.5's recent password on the write.
 */
final class ProjectCreationTest extends TestCase
{
    use DatabaseTransactions;

    private Organisation $organisation;

    protected function setUp(): void
    {
        parent::setUp();

        $context = app(OrganisationContext::class);
        $context->spanAllOrganisations();

        $this->organisation = Organisation::query()->create([
            'name' => 'Create Co',
            'slug' => 'create-'.bin2hex(random_bytes(4)),
        ]);

        $context->forget();
    }

    /** The form is sent the choices it offers and the address the short name will make. */
    public function test_the_form_offers_the_levels_the_layouts_and_the_address(): void
    {
        config()->set('docup.origins.docs', 'docs.example.test');

        $this->actingAs($this->personWith(Role::OrgMember));

        $this->get($this->url('/new-project'))->assertOk()->assertInertia(
            fn (AssertableInertia $inertia): AssertableInertia => $inertia
                ->component('Projects/Create')
                ->where('organisation.slug', $this->organisation->slug)
                ->where('apex', 'docs.example.test')
                ->where('levels', ['public', 'authenticated', 'members', 'restricted'])
                ->where('schemes', ['lang_and_version', 'multi_version', 'single_version'])
                ->where('defaults.visibility', 'members')
                ->where('defaults.versioning_scheme', 'lang_and_version')
                ->where('forced_public', false)
                ->where('t.title', __('dashboard.project_create.title'))
                ->where('t.level_names.members', __('dashboard.project.level_names.members')),
        );
    }

    /** With no documentation domain set, the form is told there is no address to show. */
    public function test_the_form_is_told_when_the_installation_has_no_documentation_domain(): void
    {
        config()->set('docup.origins.docs', '');

        $this->actingAs($this->personWith(Role::OrgMember));

        $this->get($this->url('/new-project'))->assertOk()->assertInertia(
            fn (AssertableInertia $inertia): AssertableInertia => $inertia->where('apex', null),
        );
    }

    /**
     * 🛑 §8.2.2, §12.2: somebody without `project.create` gets 404 for the
     * form and for the write, and the list does not offer them the button.
     */
    public function test_somebody_who_may_not_create_projects_is_offered_nothing_and_refused(): void
    {
        $this->actingAs($this->personWith(Role::OrgAuditor));

        $this->get($this->url('/new-project'))->assertNotFound();
        $this->post($this->url('/projects'), $this->fields())->assertNotFound();

        $this->get($this->url('/projects'))->assertOk()->assertInertia(
            fn (AssertableInertia $inertia): AssertableInertia => $inertia->where('can_create', false),
        );

        $this->assertSame(0, $this->projects());
    }

    /** The list offers the button to somebody who may create a project. */
    public function test_the_list_offers_the_button_to_somebody_who_may_create(): void
    {
        $this->actingAs($this->personWith(Role::OrgMember));

        $this->get($this->url('/projects'))->assertOk()->assertInertia(
            fn (AssertableInertia $inertia): AssertableInertia => $inertia->where('can_create', true),
        );
    }

    /** Creating a project stores what was typed, records who did it, and opens the project. */
    public function test_creating_a_project_stores_it_records_who_and_opens_it(): void
    {
        $person = $this->personWith(Role::OrgAdmin);
        $this->actingAs($person);

        $this->post($this->url('/projects'), $this->fields([
            'visibility' => 'public',
            'versioning_scheme' => 'single_version',
            'description' => 'How to use it.',
        ]))
            ->assertRedirect($this->url('/projects/handbook'))
            ->assertSessionHas('status', __('dashboard.project_create.created', ['name' => 'Handbook']));

        $row = DB::table('projects')->where('organisation_id', $this->organisation->id)->where('slug', 'handbook')->first();

        $this->assertNotNull($row);
        $this->assertSame('Handbook', $row->name);
        $this->assertSame('How to use it.', $row->description);
        $this->assertSame('public', $row->visibility);
        $this->assertSame('single_version', $row->versioning_scheme);

        $audit = DB::table('audit_events')
            ->where('action', 'project.created')
            ->where('subject_id', $row->id)
            ->first();

        $this->assertNotNull($audit, 'project.created was not recorded');
        $this->assertSame($person->id, $audit->actor_id, 'the audit row names somebody else');
    }

    /**
     * 🛑 RM-517 (§8.2.8): a deleted project's slug is never created again,
     * after the purge too, whichever way it was deleted. The purge removes
     * the row that held the unique index; the reservation is what is left,
     * and creation now reads it. The API's deletion used to write none.
     */
    public function test_a_purged_projects_slug_is_not_created_again(): void
    {
        $context = app(OrganisationContext::class);
        $context->spanAllOrganisations();
        $projects = app(Projects::class);

        $viaApi = $projects->create($this->organisation->id, 'billing', 'Billing', defaultSubdomain: false);
        $projects->delete($viaApi);
        $viaCommand = $projects->create($this->organisation->id, 'payroll', 'Payroll', defaultSubdomain: false);
        app(Deletions::class)->deleteProject($viaCommand);

        foreach ([$viaApi, $viaCommand] as $project) {
            Project::query()->withTrashed()->whereKey($project->id)->forceDelete();

            try {
                $projects->create($this->organisation->id, $project->slug, 'Again', defaultSubdomain: false);
                $this->fail('🛑 '.$project->slug.' was created again after its project was purged');
            } catch (ProjectRefused $refused) {
                $this->assertSame(ProjectRejection::SlugTaken, $refused->rejection);
            }
        }

        $context->forget();
    }

    /** A short name already in use comes back on its field, in words, with the API's identifier. */
    public function test_a_taken_short_name_is_said_in_words_on_its_field(): void
    {
        $this->actingAs($this->personWith(Role::OrgAdmin));

        $this->post($this->url('/projects'), $this->fields())->assertRedirect();

        $this->from($this->url('/new-project'))
            ->post($this->url('/projects'), $this->fields(['name' => 'Second']))
            ->assertRedirect($this->url('/new-project'))
            ->assertSessionHasErrors(['slug' => __('dashboard.project_create.refused.project_slug_taken').' (project.slug_taken)']);

        $this->assertSame(1, $this->projects());
    }

    /** A short name outside the grammar is refused in words, and nothing is created. */
    public function test_an_unusable_short_name_is_refused_and_nothing_is_created(): void
    {
        $this->actingAs($this->personWith(Role::OrgAdmin));

        $this->post($this->url('/projects'), $this->fields(['slug' => 'Not A Slug']))
            ->assertSessionHasErrors(['slug' => __('dashboard.project_create.refused.project_slug_unusable').' (project.slug_unusable)']);

        $this->assertSame(0, $this->projects());
    }

    /** The form's own rules: every field but the description is needed, and the choices are closed. */
    public function test_the_fields_are_checked_before_anything_is_created(): void
    {
        $this->actingAs($this->personWith(Role::OrgAdmin));

        $this->post($this->url('/projects'), [])
            ->assertSessionHasErrors(['slug', 'name', 'visibility', 'versioning_scheme']);

        $this->post($this->url('/projects'), $this->fields(['visibility' => 'everyone']))
            ->assertSessionHasErrors(['visibility']);

        $this->post($this->url('/projects'), $this->fields(['versioning_scheme' => 'flat']))
            ->assertSessionHasErrors(['versioning_scheme']);

        $this->assertSame(0, $this->projects());
    }

    /** 🛑 §8.13.5: creating outside the step-up window is sent to confirm the password, and creates nothing. */
    public function test_creating_a_project_needs_a_recent_password(): void
    {
        $this->actingAs($this->personWith(Role::OrgAdmin))
            ->withSession([...SessionStamps::fresh(), SessionStamps::CONFIRMED_AT => now()->subHour()->getTimestamp()])
            ->post($this->url('/projects'), $this->fields())
            ->assertRedirect();

        $this->assertSame(0, $this->projects());
    }

    /**
     * Every refusal creating a project can meet has words, in English and in
     * French. A new refusal with no words fails here, not in front of a person.
     */
    public function test_every_refusal_has_words_in_both_languages(): void
    {
        $identifiers = [
            ProjectRejection::SlugUnusable->value,
            ProjectRejection::SlugTaken->value,
            ProjectRejection::QuotaExceeded->value,
            DomainRejection::HostReserved->identifier(),
            DomainRejection::Tombstoned->identifier(),
        ];

        foreach (['en', 'fr'] as $locale) {
            app()->setLocale($locale);

            foreach ($identifiers as $identifier) {
                $worded = RefusalWording::projectCreation($identifier);

                $this->assertStringEndsWith(' ('.$identifier.')', $worded, $locale.': '.$identifier.' has no words');
                $this->assertStringNotContainsString('dashboard.', $worded);
            }
        }

        app()->setLocale('en');
        $this->assertSame(
            __('dashboard.project_create.refused.other', ['code' => 'project.not_a_refusal']),
            RefusalWording::projectCreation('project.not_a_refusal'),
            'an unworded refusal must still name its identifier',
        );
    }

    /**
     * @param  array<string, string>  $over
     * @return array<string, string>
     */
    private function fields(array $over = []): array
    {
        return [
            'slug' => 'handbook',
            'name' => 'Handbook',
            'visibility' => 'members',
            'versioning_scheme' => 'lang_and_version',
            ...$over,
        ];
    }

    private function url(string $path): string
    {
        return '/o/'.$this->organisation->slug.$path;
    }

    private function projects(): int
    {
        return DB::table('projects')->where('organisation_id', $this->organisation->id)->count();
    }

    /** A person with one role on the organisation. */
    private function personWith(Role $role): User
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
