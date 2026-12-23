<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Builds;

use App\Auth\ApiTokens;
use App\Auth\Capability;
use App\Auth\OrganisationContext;
use App\Auth\Role;
use App\Models\Build;
use App\Models\Component;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Models\User;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * 🛑 §8.5.23 in the UI (RM-110 A-11).
 *
 * > "a queued build MUST show its queue position and an estimated start
 * > time, in the UI and the API".
 *
 * The API carries both (`BuildLogApiTest`). The project page lists its
 * latest builds, and a queued one shows the same position the API reports —
 * asserted against the API, so the two cannot drift apart.
 */
final class BuildQueueViewTest extends TestCase
{
    use DatabaseTransactions;

    private Organisation $organisation;

    private Project $project;

    private Build $build;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $context = app(OrganisationContext::class);
        $context->spanAllOrganisations();

        // Only this test's builds are queued: the position counts every queue entry.
        DB::table('builds')->where('state', 'queued')->update(['state' => 'cancelled']);

        $this->organisation = Organisation::query()->create([
            'name' => 'Queue Co',
            'slug' => 'queue-'.bin2hex(random_bytes(4)),
        ]);

        $context->for($this->organisation->id);

        $this->project = Project::query()->create([
            'slug' => 'queue-'.bin2hex(random_bytes(3)),
            'name' => 'Queued',
            'visibility' => 'public',
        ]);

        $version = new ProjectVersion;
        $version->forceFill([
            'organisation_id' => $this->organisation->id,
            'project_id' => $this->project->id,
            'slug' => 'latest',
            'kind' => 'channel',
            'language' => 'en',
            'visibility' => 'public',
        ])->save();

        $component = Component::query()->create([
            'key' => 'queue-'.bin2hex(random_bytes(4)),
            'name' => 'Queued',
            'min_access' => 'public',
        ]);

        $this->build = new Build;
        $this->build->forceFill([
            'organisation_id' => $this->organisation->id,
            'project_version_id' => $version->id,
            'component_id' => $component->id,
            'content_key' => bin2hex(random_bytes(32)),
            'state' => 'queued',
            'kind' => 'full',
            'queued_at' => now(),
        ])->save();

        $this->user = User::factory()->create();

        DB::table('role_assignments')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'subject_type' => 'user',
            'subject_id' => $this->user->id,
            'role' => Role::OrgAdmin->value,
            'scope_type' => 'organisation',
            'scope_id' => $this->organisation->id,
            'source' => 'manual',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    protected function tearDown(): void
    {
        app(OrganisationContext::class)->forget();

        parent::tearDown();
    }

    public function test_a_queued_build_shows_its_position_and_wait_on_the_project_page(): void
    {
        $this->actingAs($this->user)
            ->get('/o/'.$this->organisation->slug.'/projects/'.$this->project->slug)
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Projects/Show')
                ->has('builds', 1)
                ->where('builds.0.id', bin2hex($this->build->id))
                ->where('builds.0.state', 'queued')
                ->where('builds.0.version', 'latest')
                ->where('builds.0.queue_position', 1)
                /*
                 * 🛑 Null, not a guess: this version has never finished a
                 * build, so there is nothing to estimate from, and the page
                 * says so in words rather than inventing a figure.
                 */
                ->where('builds.0.estimated_wait_seconds', null));
    }

    /**
     * 🛑 The page and `GET /api/v3/builds/{id}` give the same position, with
     * several builds queued so a different count in either would show
     * (RM-762, B54-6). The class note promised this comparison; the test
     * above checked only the page, with one build in the queue.
     */
    public function test_the_page_shows_the_position_the_api_reports(): void
    {
        $context = app(OrganisationContext::class);
        $context->for($this->organisation->id);

        // Two queued ahead of it, so a count that differed by one either way would show.
        foreach ([3, 2] as $minutesAgo) {
            // A component of its own: one build in flight per component and version.
            $component = Component::query()->create(['key' => 'ahead-'.bin2hex(random_bytes(4)), 'name' => 'Ahead', 'min_access' => 'public']);
            $ahead = $this->build->replicate();
            $ahead->forceFill([
                'id' => Uuid::v7(),
                'component_id' => $component->id,
                'content_key' => bin2hex(random_bytes(32)),
                'queued_at' => now()->subMinutes($minutesAgo),
            ])->save();
        }

        $this->build->forceFill(['queued_at' => now()->subMinute()])->save();

        [, $token] = app(ApiTokens::class)->mint(
            user: $this->user,
            organisation: $this->organisation,
            name: 'queue-'.bin2hex(random_bytes(3)),
            capabilities: [Capability::ProjectView],
        );
        $context->forget();

        $api = $this->withToken((string) $token)->getJson('/api/v3/builds/'.bin2hex($this->build->id));
        $api->assertOk();
        $position = $api->json('queue_position');
        $this->assertSame(3, $position, 'the premise: two builds are queued ahead of it');

        $this->app['auth']->forgetGuards();

        $this->actingAs($this->user)
            ->get('/o/'.$this->organisation->slug.'/projects/'.$this->project->slug)
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('builds', function (mixed $builds) use ($position): bool {
                    foreach ($builds instanceof Collection ? $builds->all() : (array) $builds as $build) {
                        if (is_array($build) && ($build['id'] ?? null) === bin2hex($this->build->id)) {
                            return ($build['queue_position'] ?? null) === $position;
                        }
                    }

                    return false;
                }));
    }

    public function test_a_running_build_has_no_queue_position(): void
    {
        $this->build->forceFill(['state' => 'running', 'started_at' => now()])->save();

        $this->actingAs($this->user)
            ->get('/o/'.$this->organisation->slug.'/projects/'.$this->project->slug)
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('builds.0.state', 'running')
                ->where('builds.0.queue_position', null));
    }
}
