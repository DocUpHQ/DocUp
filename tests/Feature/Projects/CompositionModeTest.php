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
 * RM-367: §8.7.12's composition mode can be chosen.
 *
 * `projects.merge_policy` decides whether a project is composed at serve time
 * (`mount`) or built in one pass (`single_pass`), and nothing could set it:
 * the API presented it read-only, and no page or command wrote it. These hold
 * that a project administrator can now set it through the API and the
 * project page, that both go through the same audited writer, and that a
 * value outside the two is refused.
 */
final class CompositionModeTest extends TestCase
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
            'name' => 'Composition Co',
            'slug' => 'compose-'.bin2hex(random_bytes(4)),
        ]);
        $this->context->for($this->organisation->id);
        $this->project = Project::query()->create([
            'slug' => 'compose-'.bin2hex(random_bytes(3)),
            'name' => 'Composition Demo',
            'visibility' => 'public',
        ]);
    }

    protected function tearDown(): void
    {
        $this->context->forget();

        parent::tearDown();
    }

    /** 🛑 The API sets it, presents it, and audits it by the field's name. */
    public function test_the_api_sets_the_composition_mode(): void
    {
        $this->assertSame('mount', $this->project->refresh()->merge_policy, 'mount is the default');

        $this->withToken($this->token())
            ->patchJson($this->apiUrl(), ['merge_policy' => 'single_pass'])
            ->assertOk()
            ->assertJsonPath('data.merge_policy', 'single_pass');

        $this->assertSame('single_pass', $this->project->refresh()->merge_policy);
        $this->assertContains('merge_policy', $this->auditedFields());
    }

    /** A mode outside §8.7.12's two is refused, and nothing changes. */
    public function test_the_api_refuses_a_mode_outside_the_two(): void
    {
        $this->withToken($this->token())
            ->patchJson($this->apiUrl(), ['merge_policy' => 'mixed'])
            ->assertStatus(422)
            ->assertJsonPath('error', 'project.setting_refused');

        $this->assertSame('mount', $this->project->refresh()->merge_policy);
    }

    /** The project page offers the control to an administrator, and a change through it is the API's change. */
    public function test_an_administrator_sets_it_on_the_project_page(): void
    {
        $admin = $this->userWithRole(Role::OrgAdmin);

        $this->as($admin)->get($this->pageUrl())->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Projects/Show')
            ->where('compositionMode', 'mount')
            ->where('mayChangeComposition', true)
            ->where('t.composition_modes.single_pass', 'All built together in one run'));

        $this->as($admin)->from($this->pageUrl())
            ->put($this->pageUrl('/composition-mode'), ['merge_policy' => 'single_pass'])
            ->assertRedirect($this->pageUrl())
            ->assertSessionHas('composition_mode_saved', 'single_pass');

        $this->assertSame('single_pass', $this->project->refresh()->merge_policy);
        $this->assertContains('merge_policy', $this->auditedFields());

        $this->as($admin)->from($this->pageUrl())
            ->put($this->pageUrl('/composition-mode'), ['merge_policy' => 'mixed'])
            ->assertSessionHasErrors('merge_policy');
        $this->assertSame('single_pass', $this->project->refresh()->merge_policy);
    }

    /** 🛑 A member is neither offered the control nor let through: 404, as every project write. */
    public function test_a_member_cannot_change_it(): void
    {
        $member = $this->userWithRole(Role::OrgMember);

        $this->as($member)->get($this->pageUrl())->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('mayChangeComposition', false));

        $this->as($member)->put($this->pageUrl('/composition-mode'), ['merge_policy' => 'single_pass'])->assertNotFound();
        $this->assertSame('mount', $this->project->refresh()->merge_policy);
    }

    /** @return list<string> the fields every `project.updated` event of this project named */
    private function auditedFields(): array
    {
        $fields = [];

        foreach (DB::table('audit_events')->where('action', 'project.updated')->where('subject_id', $this->project->id)->pluck('payload') as $payload) {
            $decoded = json_decode((string) $payload, true);
            $fields = [...$fields, ...(is_array($decoded) && is_array($decoded['fields'] ?? null) ? $decoded['fields'] : [])];
        }

        return array_values(array_map('strval', $fields));
    }

    private function token(): string
    {
        $user = $this->userWithRole(Role::OrgAdmin);

        [, $plaintext] = app(ApiTokens::class)->mint(
            user: $user,
            organisation: $this->organisation,
            name: 'compose-'.bin2hex(random_bytes(3)),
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
