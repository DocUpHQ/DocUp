<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Projects;

use App\Auth\OrganisationContext;
use App\Auth\Role;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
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
            ['project', 'access', 'search', 'policy-simulator', 'analytics', 'theme', 'reader-chrome'],
            array_column($links, 'key'),
        );
        $this->assertSame('Guide', $links[0]['label']);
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

    /** @return iterable<string, array{Role}> */
    public static function roles(): iterable
    {
        foreach ([Role::OrgMember, Role::OrgAuditor, Role::ProjectAdmin, Role::ProjectMaintainer, Role::ProjectWriter, Role::ProjectReader] as $role) {
            yield $role->value => [$role];
        }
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
