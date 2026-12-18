<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Projects;

use App\Auth\OrganisationContext;
use App\Auth\Role;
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
 * RM-323 (§17 P48): the list of an organisation's projects, as the dashboard
 * is sent it. The maintainer's review found that clicking a project did not
 * open it. Each row is now told whether it is a way in, by the same gate the
 * project page asks (§12.1), so the list and the page cannot disagree.
 */
final class ProjectIndexTest extends TestCase
{
    use DatabaseTransactions;

    private Organisation $organisation;

    private Project $guide;

    protected function setUp(): void
    {
        parent::setUp();

        $context = app(OrganisationContext::class);
        $context->spanAllOrganisations();

        $this->organisation = Organisation::query()->create([
            'name' => 'List Co',
            'slug' => 'list-'.bin2hex(random_bytes(4)),
        ]);

        $context->for($this->organisation->id);
        $this->guide = $this->projectWithDefaultVersion('guide', 'Guide', 'public', 'latest');
        $this->projectWithDefaultVersion('sealed', 'Sealed', 'restricted', 'v2');
        Project::query()->create(['slug' => 'empty', 'name' => 'Empty', 'visibility' => 'members']);
        $context->forget();
    }

    /** Somebody who may view every project is told each row opens, and each default version. */
    public function test_a_member_is_told_every_project_opens_and_its_default_version(): void
    {
        $this->actingAs($this->personWith(Role::OrgMember, null));

        $rows = $this->rows();

        $this->assertSame(['empty', 'guide', 'sealed'], array_column($rows, 'slug'));
        $this->assertSame([true, true, true], array_column($rows, 'can_open'));
        $this->assertSame([null, 'latest', 'v2'], array_column($rows, 'default_version'));
        $this->assertSame(['members', 'public', 'restricted'], array_column($rows, 'visibility'));
    }

    /**
     * 🛑 §12.1: a person with a role on one project is shown the others by
     * name, as before, and is told nothing more about them. A row that says
     * it opens must open, and a row that says it does not must not.
     */
    public function test_a_row_opens_exactly_when_the_project_page_would(): void
    {
        $this->actingAs($this->personWith(Role::ProjectReader, $this->guide));

        $rows = array_column($this->rows(), null, 'slug');

        $this->assertTrue($rows['guide']['can_open']);
        $this->assertSame('latest', $rows['guide']['default_version']);

        $this->assertFalse($rows['sealed']['can_open']);
        $this->assertNull($rows['sealed']['default_version'], 'a version name of a project this person may not view');

        foreach ($rows as $slug => $row) {
            $this->assertSame(
                $row['can_open'] ? 200 : 404,
                $this->get('/o/'.$this->organisation->slug.'/projects/'.$slug)->status(),
                $slug,
            );
        }
    }

    /** The page is sent a name for every visibility level it may have to show. */
    public function test_the_page_is_sent_the_names_of_the_visibility_levels(): void
    {
        $this->actingAs($this->personWith(Role::OrgMember, null));

        $this->get('/o/'.$this->organisation->slug.'/projects')->assertOk()->assertInertia(
            fn (AssertableInertia $inertia): AssertableInertia => $inertia
                ->where('t.level_names.public', __('dashboard.project.level_names.public'))
                ->where('t.level_names.restricted', __('dashboard.project.level_names.restricted'))
                ->where('t.title', __('dashboard.projects.title')),
        );
    }

    /** The default versions are read in one query, however many projects there are. */
    public function test_the_default_versions_are_read_in_one_query(): void
    {
        $this->actingAs($this->personWith(Role::OrgMember, null));

        $queries = [];
        DB::listen(static function ($query) use (&$queries): void {
            if (str_contains((string) $query->sql, '`project_versions`')) {
                $queries[] = $query->sql;
            }
        });

        $this->rows();

        $this->assertCount(1, $queries);
    }

    /** @return list<array{uuid: string, slug: string, name: string, visibility: string, can_open: bool, default_version: string|null}> */
    private function rows(): array
    {
        $rows = [];

        $this->get('/o/'.$this->organisation->slug.'/projects')->assertOk()->assertInertia(
            static function (AssertableInertia $inertia) use (&$rows): void {
                $inertia->component('Projects/Index');
                /** @var list<array{uuid: string, slug: string, name: string, visibility: string, can_open: bool, default_version: string|null}> $rows */
                $rows = $inertia->toArray()['props']['projects'];
            },
        );

        return $rows;
    }

    private function projectWithDefaultVersion(string $slug, string $name, string $visibility, string $version): Project
    {
        $project = Project::query()->create(['slug' => $slug, 'name' => $name, 'visibility' => $visibility]);

        $default = new ProjectVersion;
        $default->forceFill([
            'organisation_id' => $this->organisation->id,
            'project_id' => $project->id,
            'slug' => $version,
            'kind' => 'channel',
            'language' => 'en',
            'visibility' => $visibility,
        ])->save();

        $project->forceFill(['default_version_id' => $default->id])->save();

        return $project;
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
