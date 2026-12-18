<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Dashboard;

use App\Auth\OrganisationContext;
use App\Auth\Role;
use App\Http\Controllers\Dashboard\OrganisationSearchController;
use App\Models\Build;
use App\Models\Component;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Models\User;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * RM-325 (§17 P48 D2b): the top bar's search.
 *
 * 🛑 What these hold is what the search must not show. Another organisation's
 * rows are outside `tenant`'s scope (§8.2.1), and a project this person may
 * not view is not searched, nor its versions and builds, so the results never
 * confirm that something the person cannot see exists (§8.2.2, §12.1).
 */
final class OrganisationSearchTest extends TestCase
{
    use DatabaseTransactions;

    private Organisation $organisation;

    private Project $guide;

    private Project $sealed;

    private Component $component;

    protected function setUp(): void
    {
        parent::setUp();

        $context = app(OrganisationContext::class);
        $context->spanAllOrganisations();

        $this->organisation = $this->organisation('search');

        $context->for($this->organisation->id);
        $this->guide = Project::query()->create(['slug' => 'guide', 'name' => 'User Guide', 'visibility' => 'members']);
        $this->sealed = Project::query()->create(['slug' => 'sealed-guide', 'name' => 'Sealed Guide', 'visibility' => 'restricted']);
        $this->component = new Component;
        $this->component->forceFill(['organisation_id' => $this->organisation->id, 'key' => 'guide', 'name' => 'Guide'])->save();
        $context->forget();
    }

    /** Projects by name or short name, versions by name, each a link to its page. */
    public function test_it_finds_projects_and_versions_by_name(): void
    {
        $this->version($this->guide, 'guide-2');

        $this->actingAs($this->personWith(Role::ProjectReader, $this->guide));

        $this->get($this->url('USER guide'))->assertOk()->assertInertia(
            fn (AssertableInertia $inertia): AssertableInertia => $inertia
                ->component('Organisations/Search')
                ->where('query', 'USER guide')
                ->where('projects', [['name' => 'User Guide', 'slug' => 'guide', 'href' => $this->projects('guide')]])
                ->where('limit', OrganisationSearchController::LIMIT)
                ->where('more', false),
        );

        $this->get($this->url('guide-2'))->assertOk()->assertInertia(
            fn (AssertableInertia $inertia): AssertableInertia => $inertia
                ->where('versions', [[
                    'slug' => 'guide-2',
                    'language' => 'en',
                    'project' => 'User Guide',
                    'href' => $this->projects('guide/versions'),
                ]]),
        );
    }

    /** A build by the end of its identifier, which is how the builds list names it. */
    public function test_it_finds_a_build_by_part_of_its_identifier(): void
    {
        $build = $this->build($this->version($this->guide, 'latest'));
        $hex = bin2hex($build->id);

        $this->actingAs($this->personWith(Role::ProjectReader, $this->guide));

        $this->get($this->url(strtoupper(substr($hex, -8))))->assertOk()->assertInertia(
            fn (AssertableInertia $inertia): AssertableInertia => $inertia
                ->has('builds', 1)
                ->where('builds.0.id', $hex)
                ->where('builds.0.version', 'latest')
                ->where('builds.0.state', 'published')
                ->where('builds.0.href', $this->projects('guide/builds/'.$hex)),
        );

        // Not hex, so no build is looked for.
        $this->get($this->url('latest'))->assertOk()->assertInertia(
            fn (AssertableInertia $inertia): AssertableInertia => $inertia->has('builds', 0),
        );
    }

    /**
     * 🛑 §12.1: a project this person may not view is not found, and neither
     * are its versions or its builds, though each matches the query.
     */
    public function test_nothing_under_a_project_the_person_may_not_view_is_found(): void
    {
        $build = $this->build($this->version($this->sealed, 'guide-sealed'));
        $hex = bin2hex($build->id);

        $this->actingAs($this->personWith(Role::ProjectReader, $this->guide));

        $this->get($this->url('guide'))->assertOk()->assertInertia(
            fn (AssertableInertia $inertia): AssertableInertia => $inertia
                ->has('projects', 1)
                ->where('projects.0.slug', 'guide')
                ->has('versions', 0),
        );
        $this->get($this->url(substr($hex, -8)))->assertOk()->assertInertia(
            fn (AssertableInertia $inertia): AssertableInertia => $inertia->has('builds', 0),
        );

        // And an administrator, who may view it, finds all three.
        $this->actingAs($this->personWith(Role::OrgAdmin, null));
        $this->get($this->url('sealed'))->assertOk()->assertInertia(
            fn (AssertableInertia $inertia): AssertableInertia => $inertia
                ->where('projects.0.slug', 'sealed-guide')
                ->where('versions.0.slug', 'guide-sealed'),
        );
    }

    /** 🛑 §8.2.1: another organisation's projects are outside the search entirely. */
    public function test_another_organisations_projects_are_not_found(): void
    {
        $context = app(OrganisationContext::class);
        $context->spanAllOrganisations();
        $other = $this->organisation('other');
        $context->for($other->id);
        Project::query()->create(['slug' => 'guide-elsewhere', 'name' => 'Guide Elsewhere', 'visibility' => 'public']);
        $context->forget();

        $this->actingAs($this->personWith(Role::OrgAdmin, null));

        $this->get($this->url('elsewhere'))->assertOk()->assertInertia(
            fn (AssertableInertia $inertia): AssertableInertia => $inertia->has('projects', 0)->has('versions', 0),
        );
    }

    /** 🛑 §8.2.2: the page does not exist for somebody outside the organisation. */
    public function test_somebody_outside_the_organisation_gets_404(): void
    {
        $this->actingAs(User::factory()->create());

        $this->get($this->url('guide'))->assertNotFound();
    }

    /** `%` and `_` are characters to find, not wildcards that match every version. */
    public function test_wildcards_in_a_query_match_only_themselves(): void
    {
        $this->version($this->guide, 'latest');

        $this->actingAs($this->personWith(Role::OrgAdmin, null));

        foreach (['%', '_', 'l_test'] as $query) {
            $this->get($this->url($query))->assertOk()->assertInertia(
                fn (AssertableInertia $inertia): AssertableInertia => $inertia->has('versions', 0),
            );
        }
    }

    /** Past the limit, the first are shown and the page is told there were more. */
    public function test_more_than_the_limit_is_cut_and_said(): void
    {
        for ($i = 0; $i <= OrganisationSearchController::LIMIT; $i++) {
            $this->version($this->guide, sprintf('v%02d', $i));
        }

        $this->actingAs($this->personWith(Role::OrgAdmin, null));

        $this->get($this->url('v'))->assertOk()->assertInertia(
            fn (AssertableInertia $inertia): AssertableInertia => $inertia
                ->has('versions', OrganisationSearchController::LIMIT)
                ->where('versions.0.slug', 'v00')
                ->where('more', true),
        );
    }

    /** No query, no search: the page is the form alone. A long query is cut, not refused. */
    public function test_an_empty_query_searches_nothing_and_a_long_one_is_cut(): void
    {
        $this->actingAs($this->personWith(Role::OrgAdmin, null));

        $this->get('/o/'.$this->organisation->slug.'/search')->assertOk()->assertInertia(
            fn (AssertableInertia $inertia): AssertableInertia => $inertia
                ->where('query', '')
                ->has('projects', 0)
                ->where('t.title', __('dashboard.find.title')),
        );

        $this->get($this->url(str_repeat('a', 300)))->assertOk()->assertInertia(
            fn (AssertableInertia $inertia): AssertableInertia => $inertia
                ->where('query', str_repeat('a', OrganisationSearchController::MAX_QUERY)),
        );
    }

    private function url(string $query): string
    {
        return '/o/'.$this->organisation->slug.'/search?q='.rawurlencode($query);
    }

    private function projects(string $path): string
    {
        return '/o/'.$this->organisation->slug.'/projects/'.$path;
    }

    private function organisation(string $prefix): Organisation
    {
        return Organisation::query()->create([
            'name' => ucfirst($prefix).' Co',
            'slug' => $prefix.'-'.bin2hex(random_bytes(4)),
        ]);
    }

    private function version(Project $project, string $slug): ProjectVersion
    {
        $version = new ProjectVersion;
        $version->forceFill([
            'organisation_id' => $this->organisation->id,
            'project_id' => $project->id,
            'slug' => $slug,
            'kind' => 'channel',
            'language' => 'en',
            'visibility' => 'members',
        ])->save();

        return $version;
    }

    private function build(ProjectVersion $version): Build
    {
        $build = new Build;
        $build->forceFill([
            'organisation_id' => $this->organisation->id,
            'project_version_id' => $version->id,
            'component_id' => $this->component->id,
            'content_key' => hash('sha256', bin2hex(random_bytes(16))),
            'state' => 'published',
            'kind' => 'full',
            'file_count' => 1,
            'total_bytes' => 1,
            'started_at' => now()->subMinute(),
            'finished_at' => now(),
        ])->save();

        return $build;
    }

    /** A role on the organisation when no project is given, on that project otherwise. */
    private function personWith(Role $role, ?Project $project): User
    {
        $user = User::factory()->create();

        DB::table('role_assignments')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'subject_type' => 'user',
            'subject_id' => $user->id,
            'role' => $role->value,
            'scope_type' => $project === null ? 'organisation' : 'project',
            'scope_id' => $project === null ? $this->organisation->id : $project->id,
            'source' => 'manual',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $user;
    }
}
