<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Projects;

use App\Auth\ApiTokens;
use App\Auth\Capability;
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
 * 🛑 RM-416: §8.5.10's opt-in for pull requests from forks can be set.
 *
 * The pipeline refused every fork's pull request with
 * `rejected.fork_builds_disabled` and told the author to "enable it per
 * project", and nothing could: the column was in no API field, on no page and
 * in no command. These hold that it stays off by default, that a project
 * administrator can turn it on through the API and the project page, that both
 * go through the one audited writer, which records the value it was turned
 * to, and that a member can do neither.
 *
 * What the setting does to a build is held by
 * `PipelineThroughAFakeRunnerTest`: refused off, built without secrets on.
 */
final class ForkBuildsSettingTest extends TestCase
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
            'name' => 'Fork Co',
            'slug' => 'fork-'.bin2hex(random_bytes(4)),
        ]);
        $this->context->for($this->organisation->id);
        $this->project = Project::query()->create([
            'slug' => 'fork-'.bin2hex(random_bytes(3)),
            'name' => 'Fork Demo',
            'visibility' => 'public',
        ]);
    }

    protected function tearDown(): void
    {
        $this->context->forget();

        parent::tearDown();
    }

    /** 🛑 Off by default, read back by the API, turned on and off, and audited with its value each time. */
    public function test_the_api_sets_it_and_the_audit_says_which_way(): void
    {
        $this->assertFalse($this->project->refresh()->fork_builds_enabled, '🛑 §8.5.10: off by default');

        $this->withToken($this->token())->getJson($this->apiUrl())->assertOk()->assertJsonPath('data.fork_builds_enabled', false);

        $this->withToken($this->token())
            ->patchJson($this->apiUrl(), ['fork_builds_enabled' => true])
            ->assertOk()
            ->assertJsonPath('data.fork_builds_enabled', true);
        $this->assertTrue($this->project->refresh()->fork_builds_enabled);

        $this->withToken($this->token())->patchJson($this->apiUrl(), ['fork_builds_enabled' => false])->assertOk();
        $this->assertFalse($this->project->refresh()->fork_builds_enabled);

        $this->assertSame([true, false], $this->auditedValues(), 'each change audited with the value it was turned to');

        $this->withToken($this->token())->patchJson($this->apiUrl(), ['fork_builds_enabled' => 'sometimes'])->assertStatus(422);
        $this->assertFalse($this->project->refresh()->fork_builds_enabled);
    }

    /** The project page offers it to an administrator, and a change through it is the API's change. */
    public function test_an_administrator_sets_it_on_the_project_page(): void
    {
        $admin = $this->userWithRole(Role::OrgAdmin);

        $this->as($admin)->get($this->pageUrl())->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Projects/Show')
            ->where('forkBuilds', false)
            ->where('mayChangeComposition', true)
            ->where('t.fork_builds_enabled', 'Build pull requests from forks'));

        $this->as($admin)->from($this->pageUrl())
            ->put($this->pageUrl('/fork-builds'), ['fork_builds_enabled' => true])
            ->assertRedirect($this->pageUrl())
            ->assertSessionHas('fork_builds_enabled_saved', true);

        $this->assertTrue($this->project->refresh()->fork_builds_enabled);
        $this->assertSame([true], $this->auditedValues());

        $this->as($admin)->get($this->pageUrl())->assertInertia(fn (AssertableInertia $page) => $page->where('forkBuilds', true));
    }

    /** 🛑 A member is neither offered the control nor let through: 404, as every project write. */
    public function test_a_member_cannot_turn_it_on(): void
    {
        $member = $this->userWithRole(Role::OrgMember);

        $this->as($member)->get($this->pageUrl())->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('mayChangeComposition', false));

        $this->as($member)->put($this->pageUrl('/fork-builds'), ['fork_builds_enabled' => true])->assertNotFound();
        $this->assertFalse($this->project->refresh()->fork_builds_enabled);
        $this->assertSame([], $this->auditedValues());
    }

    /** @return list<bool> the value each `project.updated` event of this project recorded for the setting, oldest first */
    private function auditedValues(): array
    {
        $values = [];

        foreach (DB::table('audit_events')->where('action', 'project.updated')->where('subject_id', $this->project->id)->orderBy('id')->pluck('payload') as $payload) {
            $decoded = json_decode((string) $payload, true);

            if (is_array($decoded) && is_bool($decoded['fork_builds_enabled'] ?? null)) {
                $values[] = $decoded['fork_builds_enabled'];
            }
        }

        return $values;
    }

    private function token(): string
    {
        $user = $this->userWithRole(Role::OrgAdmin);

        [, $plaintext] = app(ApiTokens::class)->mint(
            user: $user,
            organisation: $this->organisation,
            name: 'fork-'.bin2hex(random_bytes(3)),
            capabilities: [Capability::OrganisationView, Capability::ProjectView, Capability::ProjectUpdate],
        );

        return (string) $plaintext;
    }

    /** A signed-in request with a fresh step-up stamp, as a session that just signed in has. */
    private function as(User $user): static
    {
        return $this->actingAs($user)->withSession(SessionStamps::fresh());
    }

    private function apiUrl(): string
    {
        return '/api/v3/projects/'.Uuid::toText($this->project->id);
    }

    private function pageUrl(string $suffix = ''): string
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
