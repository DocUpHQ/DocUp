<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Projects;

use App\Auth\AccessLevel;
use App\Auth\OrganisationContext;
use App\Auth\Role;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Models\User;
use App\Projects\ProjectNavigation;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * §9.5.1 (WCAG 2.4.5 and 3.2.3), RM-281: every page of a project leads to the
 * others and back, with the same links in the same order.
 */
final class ProjectNavigationTest extends TestCase
{
    use DatabaseTransactions;

    private Organisation $organisation;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();

        $context = app(OrganisationContext::class);
        $context->spanAllOrganisations();

        $this->organisation = Organisation::query()->create([
            'name' => 'Nav Co',
            'slug' => 'nav-'.bin2hex(random_bytes(4)),
        ]);

        $context->for($this->organisation->id);
        $this->project = Project::query()->create(['slug' => 'guide', 'name' => 'Guide', 'visibility' => 'members']);
        $context->forget();
    }

    /** An administrator goes from each page to every other, and each knows which one it is. */
    public function test_every_page_links_to_every_other(): void
    {
        $this->actingAs($this->personWith(Role::OrgAdmin));

        $links = $this->links($this->home());
        $this->assertSame(
            // RM-319: what a project holds (its versions, builds and addresses)
            // comes before how it is configured.
            ['project', 'versions', 'builds', 'domains', 'access', 'search', 'policy-simulator', 'analytics', 'theme', 'reader-chrome', 'api-references', 'agents'],
            array_column($links, 'key'),
        );
        // RM-323: the first tab is the project's overview. Its name is in the
        // header above the tabs, so a tab called by it said the name twice.
        $this->assertSame(__('dashboard.project.nav_overview'), $links[0]['label']);
        $this->assertSame($this->home(), $links[0]['href']);

        foreach ($links as $link) {
            $there = $this->links($link['href']);

            $this->assertSame(array_column($links, 'href'), array_column($there, 'href'), $link['key']);
            $this->assertSame(array_column($links, 'label'), array_column($there, 'label'), $link['key']);
            $this->assertSame(
                [$link['key']],
                array_column(array_filter($there, static fn (array $item): bool => $item['current']), 'key'),
            );
        }
    }

    /** Nobody is offered a page that would refuse them, and every page that would not is offered. */
    #[DataProvider('roles')]
    public function test_the_links_are_the_pages_this_person_may_open(Role $role): void
    {
        $this->actingAs($this->personWith(Role::OrgAdmin));
        $all = array_column($this->links($this->home()), 'href', 'key');

        $this->actingAs($this->personWith($role));
        $offered = array_column($this->links($this->home()), 'key');

        foreach ($all as $key => $href) {
            $this->assertSame(
                in_array($key, $offered, true) ? 200 : 404,
                $this->get($href)->status(),
                $role->value.' and '.$key,
            );
        }
    }

    /** RM-323: every project page leads back to the list it was opened from. */
    public function test_every_page_leads_back_to_the_list_of_projects(): void
    {
        $this->actingAs($this->personWith(Role::OrgAdmin));

        foreach (array_column($this->links($this->home()), 'href') as $page) {
            $this->get($page)->assertOk()->assertInertia(fn (AssertableInertia $inertia): AssertableInertia => $inertia
                ->where('nav.trail.projects_href', '/o/'.$this->organisation->slug.'/projects')
                ->where('nav.trail.projects', __('dashboard.project.trail_projects'))
                ->where('nav.trail.label', __('dashboard.project.trail_label')));
        }

        $this->get('/o/'.$this->organisation->slug.'/projects')->assertOk();
    }

    /** RM-323: the header says what the project is, in words, on every one of its pages. */
    public function test_the_header_says_who_can_read_the_project_and_which_version_is_the_default(): void
    {
        $this->giveTheProjectADefaultVersion('stable');
        $this->actingAs($this->personWith(Role::OrgAdmin));

        foreach (array_column($this->links($this->home()), 'href') as $page) {
            $this->get($page)->assertOk()->assertInertia(fn (AssertableInertia $inertia): AssertableInertia => $inertia
                ->where('nav.project.name', 'Guide')
                ->where('nav.project.visibility.level', 'members')
                ->where('nav.project.visibility.label', __('dashboard.project.level_names.members'))
                ->where('nav.project.default_version.slug', 'stable')
                ->where('nav.project.default_version.label', __('dashboard.project.default_version')));
        }
    }

    /** A project that has published nothing has no default version, and the header claims none. */
    public function test_the_header_names_no_default_version_where_there_is_none(): void
    {
        $this->actingAs($this->personWith(Role::ProjectReader));

        $this->get($this->home())->assertOk()->assertInertia(fn (AssertableInertia $inertia): AssertableInertia => $inertia
            ->where('nav.project.name', 'Guide')
            ->where('nav.project.visibility.level', 'members')
            ->where('nav.project.default_version', null));
    }

    /**
     * 🛑 §12.1: the visibility level and the default version are the project
     * page's facts, so the header carries them only for somebody who may open
     * that page. Nobody without that capability reaches these pages today, and
     * this holds the rule for the day a settings page is opened by a
     * capability that does not include it.
     */
    public function test_the_header_tells_only_the_name_to_somebody_who_may_not_view_the_project(): void
    {
        $this->giveTheProjectADefaultVersion('stable');
        $stranger = User::factory()->create();
        $viewer = $this->personWith(Role::ProjectReader);

        // The pages run inside the organisation, as the `tenant` middleware declares it.
        app(OrganisationContext::class)->for($this->organisation->id);

        foreach ([$stranger, null] as $person) {
            $nav = ProjectNavigation::for($person, $this->organisation->slug, $this->project, 'theme');

            $this->assertSame(['name' => 'Guide', 'visibility' => null, 'default_version' => null], $nav['project']);
            $this->assertSame(['project'], array_column($nav['items'], 'key'));
        }

        $seen = ProjectNavigation::for($viewer, $this->organisation->slug, $this->project, 'project')['project'];

        $this->assertSame('members', $seen['visibility']['level'] ?? null);
        $this->assertSame('stable', $seen['default_version']['slug'] ?? null);
    }

    /** Every level a project can have has a name in each language the dashboard speaks. */
    public function test_every_visibility_level_has_a_name(): void
    {
        foreach (['en', 'fr'] as $locale) {
            foreach (AccessLevel::cases() as $level) {
                $key = 'dashboard.project.level_names.'.$level->value;

                $this->assertNotSame($key, __($key, [], $locale), $locale.' has no name for '.$level->value);
            }
        }
    }

    /** @return iterable<string, array{Role}> */
    public static function roles(): iterable
    {
        foreach ([Role::OrgMember, Role::OrgAuditor, Role::ProjectAdmin, Role::ProjectMaintainer, Role::ProjectWriter, Role::ProjectReader] as $role) {
            yield $role->value => [$role];
        }
    }

    private function giveTheProjectADefaultVersion(string $slug): void
    {
        $context = app(OrganisationContext::class);
        $context->for($this->organisation->id);

        $version = new ProjectVersion;
        $version->forceFill([
            'organisation_id' => $this->organisation->id,
            'project_id' => $this->project->id,
            'slug' => $slug,
            'kind' => 'channel',
            'language' => 'en',
            'visibility' => 'members',
        ])->save();

        $this->project->forceFill(['default_version_id' => $version->id])->save();
        $context->forget();
    }

    private function home(): string
    {
        return '/o/'.$this->organisation->slug.'/projects/guide';
    }

    /** @return list<array{key: string, label: string, href: string, current: bool}> */
    private function links(string $page): array
    {
        $links = [];

        $this->get($page)->assertOk()->assertInertia(static function (AssertableInertia $inertia) use (&$links): void {
            $inertia->where('nav.label', __('dashboard.project.nav_label'));
            /** @var list<array{key: string, label: string, href: string, current: bool}> $links */
            $links = $inertia->toArray()['props']['nav']['items'];
        });

        return $links;
    }

    private function personWith(Role $role): User
    {
        $user = User::factory()->create();
        $onProject = str_starts_with($role->value, 'project_');

        DB::table('role_assignments')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'subject_type' => 'user',
            'subject_id' => $user->id,
            'role' => $role->value,
            'scope_type' => $onProject ? 'project' : 'organisation',
            'scope_id' => $onProject ? $this->project->id : $this->organisation->id,
            'source' => 'manual',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $user;
    }
}
