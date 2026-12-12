<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Auth\ApiTokens;
use App\Auth\Capability;
use App\Auth\OrganisationContext;
use App\Auth\Role;
use App\Models\Organisation;
use App\Models\User;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * §8.19.1's theme revisions at project scope (Phase 42, RM-26 O-05).
 *
 * The live walk proves the shape; this file proves the rules reach the API: a
 * draft is validated when it is saved, a publish supersedes the live
 * revision, a refusal is §8.14.2's reason code, and another project's
 * revision is not found.
 */
final class ThemeRevisionApiTest extends TestCase
{
    use DatabaseTransactions;

    private OrganisationContext $context;

    private User $operator;

    protected function setUp(): void
    {
        parent::setUp();

        $this->context = app(OrganisationContext::class);
        $this->context->spanAllOrganisations();

        $this->operator = User::query()->create([
            'name' => 'Operator',
            'email' => 'themes-'.bin2hex(random_bytes(4)).'@example.test',
            'password' => 'x',
        ]);

        DB::table('role_assignments')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => null,
            'subject_type' => 'user',
            'subject_id' => $this->operator->id,
            'scope_type' => 'installation',
            'scope_id' => null,
            'role' => Role::InstallationOwner->value,
            'source' => 'manual',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->context->forget();
    }

    protected function tearDown(): void
    {
        $this->context->forget();

        parent::tearDown();
    }

    /** 🛑 §8.14.6: a draft is validated when it is saved, not at publication. */
    public function test_a_draft_with_an_unknown_token_is_refused_with_its_reason_code(): void
    {
        [, $token, $project] = $this->projectOf();

        $this->withToken($token)
            ->postJson('/api/v3/projects/'.$project.'/theme-revisions', [
                'tokens' => ['color.not-a-token' => '#ffffff'],
            ])
            ->assertStatus(422)
            ->assertJsonPath('error', 'unknown_token');

        $this->withToken($token)
            ->getJson('/api/v3/projects/'.$project.'/theme-revisions')
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    /** §8.14.6: publishing a second revision supersedes the first. */
    public function test_a_published_revision_supersedes_the_live_one(): void
    {
        [, $token, $project] = $this->projectOf();
        $url = '/api/v3/projects/'.$project.'/theme-revisions';

        $first = (string) $this->withToken($token)->postJson($url, ['tokens' => []])
            ->assertCreated()
            ->assertJsonPath('data.state', 'draft')
            ->assertJsonPath('data.revision_number', 1)
            ->json('data.id');

        $this->withToken($token)->postJson($url.'/'.$first.'/publish')
            ->assertOk()
            ->assertJsonPath('data.state', 'published');

        $second = (string) $this->withToken($token)->postJson($url, ['tokens' => []])
            ->assertCreated()
            ->assertJsonPath('data.revision_number', 2)
            ->json('data.id');

        $this->withToken($token)->postJson($url.'/'.$second.'/publish')->assertOk();

        $this->withToken($token)->getJson($url.'/'.$first)->assertOk()->assertJsonPath('data.state', 'superseded');
        $this->withToken($token)->getJson($url.'/'.$second)->assertOk()->assertJsonPath('data.state', 'published');
    }

    /**
     * 🛑 The revisions table carries no tenant scope, so the project in the
     * path is the boundary: another project's revision is not found, and a
     * token that may only view the project drafts nothing.
     */
    public function test_another_projects_revision_is_not_found_and_a_viewer_drafts_nothing(): void
    {
        [$organisation, $token, $project] = $this->projectOf();
        [, $theirToken, $theirProject] = $this->projectOf();

        $theirs = (string) $this->withToken($theirToken)
            ->postJson('/api/v3/projects/'.$theirProject.'/theme-revisions', ['tokens' => []])
            ->assertCreated()
            ->json('data.id');

        $this->withToken($token)->getJson('/api/v3/projects/'.$project.'/theme-revisions/'.$theirs)->assertNotFound();
        $this->withToken($token)->postJson('/api/v3/projects/'.$project.'/theme-revisions/'.$theirs.'/publish')->assertNotFound();
        $this->withToken($token)->getJson('/api/v3/projects/'.$theirProject.'/theme-revisions')->assertNotFound();

        $viewer = $this->mintFor($organisation, [Capability::OrganisationView, Capability::ProjectView]);
        $this->withToken($viewer)->getJson('/api/v3/projects/'.$project.'/theme-revisions')->assertOk();
        $this->withToken($viewer)
            ->postJson('/api/v3/projects/'.$project.'/theme-revisions', ['tokens' => []])
            ->assertForbidden();
    }

    /**
     * @return array{0: Organisation, 1: string, 2: string}
     */
    private function projectOf(): array
    {
        $this->context->spanAllOrganisations();

        $organisation = Organisation::query()->create([
            'slug' => 'themes-'.bin2hex(random_bytes(4)),
            'name' => 'Theme Co',
            'default_timezone' => 'UTC',
        ]);

        $this->context->forget();

        $token = $this->mintFor($organisation);

        $project = $this->withToken($token)
            ->postJson('/api/v3/projects', ['slug' => 'manual', 'name' => 'The Manual'])
            ->assertCreated()
            ->json('data.id');

        return [$organisation, $token, (string) $project];
    }

    /**
     * @param  list<Capability>|null  $capabilities
     */
    private function mintFor(Organisation $organisation, ?array $capabilities = null): string
    {
        $this->context->for($organisation->id);

        [, $plaintext] = app(ApiTokens::class)->mint(
            user: $this->operator,
            organisation: $organisation,
            name: 'themes-'.bin2hex(random_bytes(3)),
            capabilities: $capabilities ?? [
                Capability::OrganisationView,
                Capability::ProjectView,
                Capability::ProjectCreate,
                Capability::ProjectUpdate,
            ],
        );

        $this->context->forget();

        return (string) $plaintext;
    }
}
