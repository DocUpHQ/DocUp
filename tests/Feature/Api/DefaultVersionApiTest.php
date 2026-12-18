<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Auth\ApiTokens;
use App\Auth\Capability;
use App\Auth\OrganisationContext;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Models\User;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * §8.6.14's operator half: `PUT /api/v3/projects/{project}/versions/{version}/default`.
 *
 * 🛑 RM-317. No route or command set the pointer, so a project published only
 * by upload had no default and its address was a 404. The walk in
 * `FirstProjectWalkthroughTest` proves the address now redirects; these pin
 * what the endpoint must refuse and what it must record.
 */
final class DefaultVersionApiTest extends TestCase
{
    use DatabaseTransactions;

    private OrganisationContext $context;

    private Organisation $organisation;

    private Project $project;

    private User $operator;

    protected function setUp(): void
    {
        parent::setUp();

        $this->context = app(OrganisationContext::class);
        $this->context->spanAllOrganisations();

        $this->operator = User::factory()->create();
        $this->organisation = Organisation::query()->create([
            'name' => 'Default Co',
            'slug' => 'default-'.bin2hex(random_bytes(4)),
        ]);

        $this->context->for($this->organisation->id);
        $this->project = Project::query()->create([
            'slug' => 'handbook-'.bin2hex(random_bytes(3)),
            'name' => 'Handbook',
        ]);
        $this->context->forget();
    }

    protected function tearDown(): void
    {
        $this->context->forget();

        parent::tearDown();
    }

    public function test_it_points_the_default_at_the_version_and_records_who_did(): void
    {
        $version = $this->version('latest', active: true);

        $this->withToken($this->token([Capability::ProjectUpdate]))
            ->putJson($this->path($version))
            ->assertOk()
            ->assertJsonPath('data.slug', 'latest');

        $this->assertSame($version->id, $this->project->fresh()?->default_version_id);

        $this->context->spanAllOrganisations();
        $audit = DB::table('audit_events')
            ->where('action', 'version.default_set')
            ->where('subject_id', $this->project->id)
            ->first();
        $this->context->forget();

        $this->assertNotNull($audit, 'the pointer moved with no audit row (§8.22.4)');
        $this->assertSame($this->operator->id, $audit->actor_id, 'the audit row does not name the token holder');
    }

    /** §8.6.14: a pointer at an inactive version is dead on arrival, so it is refused. */
    public function test_an_inactive_version_is_refused_and_the_pointer_does_not_move(): void
    {
        $version = $this->version('old', active: false);

        $this->withToken($this->token([Capability::ProjectUpdate]))
            ->putJson($this->path($version))
            ->assertStatus(422)
            ->assertJsonPath('error', 'version.default_must_be_active');

        $this->assertNull($this->project->fresh()?->default_version_id);
    }

    /** `project.update`, not merely being able to see the project. */
    public function test_a_token_without_project_update_is_refused(): void
    {
        $version = $this->version('latest', active: true);

        $this->withToken($this->token([Capability::ProjectView]))
            ->putJson($this->path($version))
            ->assertForbidden();

        $this->assertNull($this->project->fresh()?->default_version_id);
    }

    private function path(ProjectVersion $version): string
    {
        return '/api/v3/projects/'.$this->project->uuid.'/versions/'.$version->uuid.'/default';
    }

    private function version(string $slug, bool $active): ProjectVersion
    {
        $version = new ProjectVersion;
        $version->forceFill([
            'organisation_id' => $this->organisation->id,
            'project_id' => $this->project->id,
            'slug' => $slug,
            'kind' => 'channel',
            'language' => 'en',
            'visibility' => 'public',
            'active' => $active,
            'publish_mode' => ProjectVersion::defaultPublishModeFor('channel'),
        ])->save();

        return $version;
    }

    /**
     * A token for the operator, who holds `org_admin` here so the mint is not
     * clamped below what the test asks for.
     *
     * @param  list<Capability>  $capabilities
     */
    private function token(array $capabilities): string
    {
        $this->context->spanAllOrganisations();
        DB::table('role_assignments')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'subject_type' => 'user',
            'subject_id' => $this->operator->id,
            'scope_type' => 'organisation',
            'scope_id' => $this->organisation->id,
            'role' => 'org_admin',
            'source' => 'manual',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->context->for($this->organisation->id);

        [, $plaintext] = app(ApiTokens::class)->mint(
            user: $this->operator,
            organisation: $this->organisation,
            name: 'default-'.bin2hex(random_bytes(3)),
            capabilities: $capabilities,
        );

        $this->context->forget();

        return (string) $plaintext;
    }
}
