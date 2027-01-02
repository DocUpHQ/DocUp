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
 * 🛑 RM-845: §8.5.22's opt-in for anonymous readers of build logs can be set.
 *
 * §8.5.22 requires "build-log visibility for anonymous readers of public
 * projects" to be "a per-project setting defaulting to **off**", and nothing
 * could turn it on. These hold that it stays off by default, that a project
 * administrator can turn it on through the API and the project page, that
 * both go through the one audited writer, which records the value, that a
 * member can do neither, and that turning it on is what lets an anonymous
 * reader read a public project's log.
 *
 * Who else may read a log is held by `BuildLogApiTest`.
 */
final class AnonymousBuildLogsSettingTest extends TestCase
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
            'name' => 'Logs Co',
            'slug' => 'logs-'.bin2hex(random_bytes(4)),
        ]);
        $this->context->for($this->organisation->id);
        $this->project = Project::query()->create([
            'slug' => 'logs-'.bin2hex(random_bytes(3)),
            'name' => 'Logs Demo',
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
        $this->assertFalse($this->project->refresh()->anonymous_build_logs, '🛑 §8.5.22: off by default');

        $this->withToken($this->token())->getJson($this->apiUrl())->assertOk()->assertJsonPath('data.anonymous_build_logs', false);

        $this->withToken($this->token())
            ->patchJson($this->apiUrl(), ['anonymous_build_logs' => true])
            ->assertOk()
            ->assertJsonPath('data.anonymous_build_logs', true);
        $this->assertTrue($this->project->refresh()->anonymous_build_logs);

        $this->withToken($this->token())->patchJson($this->apiUrl(), ['anonymous_build_logs' => false])->assertOk();
        $this->assertFalse($this->project->refresh()->anonymous_build_logs);

        $this->assertSame([true, false], $this->auditedValues(), 'each change audited with the value it was turned to');

        $this->withToken($this->token())->patchJson($this->apiUrl(), ['anonymous_build_logs' => 'sometimes'])->assertStatus(422);
        $this->assertFalse($this->project->refresh()->anonymous_build_logs);
    }

    /** The project page offers it to an administrator, and a change through it is the API's change. */
    public function test_an_administrator_sets_it_on_the_project_page(): void
    {
        $admin = $this->userWithRole(Role::OrgAdmin);

        $this->as($admin)->get($this->pageUrl())->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Projects/Show')
            ->where('anonymousBuildLogs', false)
            ->where('mayChangeComposition', true)
            ->where('t.anonymous_build_logs_enabled', 'Let anybody read this project’s build logs'));

        $this->as($admin)->from($this->pageUrl())
            ->put($this->pageUrl('/anonymous-build-logs'), ['anonymous_build_logs' => true])
            ->assertRedirect($this->pageUrl())
            ->assertSessionHas('anonymous_build_logs_saved', true);

        $this->assertTrue($this->project->refresh()->anonymous_build_logs);
        $this->assertSame([true], $this->auditedValues());

        $this->as($admin)->get($this->pageUrl())->assertInertia(fn (AssertableInertia $page) => $page->where('anonymousBuildLogs', true));
    }

    /** 🛑 A member is neither offered the control nor let through: 404, as every project write. */
    public function test_a_member_cannot_turn_it_on(): void
    {
        $member = $this->userWithRole(Role::OrgMember);

        $this->as($member)->get($this->pageUrl())->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('mayChangeComposition', false));

        $this->as($member)->put($this->pageUrl('/anonymous-build-logs'), ['anonymous_build_logs' => true])->assertNotFound();
        $this->assertFalse($this->project->refresh()->anonymous_build_logs);
        $this->assertSame([], $this->auditedValues());
    }

    /** @return list<bool> the value each `project.updated` event of this project recorded for the setting, oldest first */
    private function auditedValues(): array
    {
        $values = [];

        foreach (DB::table('audit_events')->where('action', 'project.updated')->where('subject_id', $this->project->id)->orderBy('id')->pluck('payload') as $payload) {
            $decoded = json_decode((string) $payload, true);

            if (is_array($decoded) && is_bool($decoded['anonymous_build_logs'] ?? null)) {
                $values[] = $decoded['anonymous_build_logs'];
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
            name: 'logs-'.bin2hex(random_bytes(3)),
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
