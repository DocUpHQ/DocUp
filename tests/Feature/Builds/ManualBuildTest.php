<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Builds;

use App\Auth\AccessLevel;
use App\Auth\ApiTokens;
use App\Auth\Capability;
use App\Auth\OrganisationContext;
use App\Auth\Role;
use App\Auth\SessionStamps;
use App\Builds\Jobs\RunBuild;
use App\Builds\ManualBuilds;
use App\Composition\Components;
use App\Composition\Mounts;
use App\Models\BuildRequest;
use App\Models\Component;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Models\Repository;
use App\Models\User;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * 🛑 RM-408: a person can start a build, from the dashboard and the API.
 *
 * Before this, a build started only from a push, a poll or a schedule, so a
 * build that failed for a reason outside the repository could be retried only
 * by pushing a commit. §8.5.17 says webhook triggering may be disabled "never
 * manual"; this is the manual way, and it goes through the one request row
 * every trigger becomes (§8.5.3).
 */
final class ManualBuildTest extends TestCase
{
    use DatabaseTransactions;

    private OrganisationContext $context;

    private Organisation $organisation;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Queue::fake();
        config(['builds.enabled' => true]);

        $this->context = app(OrganisationContext::class);
        $this->context->spanAllOrganisations();

        $this->organisation = Organisation::query()->create([
            'name' => 'Build Co',
            'slug' => 'build-'.bin2hex(random_bytes(4)),
        ]);

        $this->context->for($this->organisation->id);
    }

    protected function tearDown(): void
    {
        $this->context->forget();

        parent::tearDown();
    }

    public function test_a_token_that_may_publish_starts_a_build(): void
    {
        [$version] = $this->versionWithARepository();
        $holder = $this->userWithRole(Role::OrgAdmin);
        $token = $this->token($holder, [Capability::OrganisationView, Capability::ProjectView, Capability::ProjectVersionPublish]);

        $response = $this->withToken($token)->postJson($this->apiUrl($version))->assertStatus(202);

        $request = BuildRequest::query()->where('project_version_id', $version->id)->sole();

        $this->assertSame('api', $request->trigger, '§8.5.3: a token is the `api` trigger');
        $this->assertSame('queued', $request->state);
        $this->assertSame($holder->id, $request->requested_by, 'the token\'s holder asked');
        $this->assertNotNull($request->component_id, 'the one component this version has');
        Queue::assertPushed(RunBuild::class, 1);

        $response->assertExactJson(['data' => [
            'id' => $request->uuid,
            'project_version_id' => $version->uuid,
            'trigger' => 'api',
            'state' => 'queued',
            'build_id' => null,
            'created_at' => $request->created_at?->toJSON(),
        ]]);

        $this->assertDatabaseHas('audit_events', ['action' => 'build.requested', 'subject_id' => $request->id]);
    }

    public function test_each_press_is_its_own_build(): void
    {
        [$version] = $this->versionWithARepository();
        $token = $this->token($this->userWithRole(Role::OrgAdmin), [Capability::OrganisationView, Capability::ProjectView, Capability::ProjectVersionPublish]);

        $this->withToken($token)->postJson($this->apiUrl($version))->assertStatus(202);
        $this->withToken($token)->postJson($this->apiUrl($version))->assertStatus(202);

        $this->assertSame(2, BuildRequest::query()->where('project_version_id', $version->id)->count());
        Queue::assertPushed(RunBuild::class, 2);
    }

    /** 🛑 A token that may read but not publish starts nothing. */
    public function test_a_token_that_may_not_publish_is_refused(): void
    {
        [$version] = $this->versionWithARepository();
        $token = $this->token($this->userWithRole(Role::OrgAdmin), [Capability::OrganisationView, Capability::ProjectView]);

        $this->withToken($token)->postJson($this->apiUrl($version))->assertForbidden();

        $this->assertSame(0, BuildRequest::query()->count());
        Queue::assertNothingPushed();
    }

    public function test_a_version_that_does_not_exist_is_not_found(): void
    {
        [$version] = $this->versionWithARepository();
        $token = $this->token($this->userWithRole(Role::OrgAdmin), [Capability::OrganisationView, Capability::ProjectView, Capability::ProjectVersionPublish]);

        $this->withToken($token)
            ->postJson('/api/v3/projects/'.$this->projectSlug($version).'/versions/no-such-version/builds')
            ->assertNotFound()
            ->assertJsonPath('error', 'not_found');
    }

    /** §8.1.7: with building off, the answer says so at once, and nothing is queued. */
    public function test_with_building_off_nothing_starts(): void
    {
        [$version] = $this->versionWithARepository();
        $token = $this->token($this->userWithRole(Role::OrgAdmin), [Capability::OrganisationView, Capability::ProjectView, Capability::ProjectVersionPublish]);
        config(['builds.enabled' => false]);

        $this->withToken($token)->postJson($this->apiUrl($version))
            ->assertStatus(422)
            ->assertJsonPath('error', ManualBuilds::DISABLED)
            ->assertJsonPath('message', 'Building is off on this installation, so a version is published by uploading it.');

        $this->assertSame(0, BuildRequest::query()->count());
        Queue::assertNothingPushed();
    }

    /** §8.3.2: a version whose component has no repository has nothing to build from. */
    public function test_a_version_with_nothing_to_build_from_is_refused(): void
    {
        $version = $this->version($this->project());
        (new Mounts)->attach($version, $this->bareComponent());
        $token = $this->token($this->userWithRole(Role::OrgAdmin), [Capability::OrganisationView, Capability::ProjectView, Capability::ProjectVersionPublish]);

        $this->withToken($token)->postJson($this->apiUrl($version))
            ->assertStatus(422)
            ->assertJsonPath('error', ManualBuilds::NO_SOURCE)
            ->assertJsonPath('message', 'None of the components this version builds has a repository to build from.');

        $this->assertSame(0, BuildRequest::query()->count());
    }

    /**
     * 🛑 RM-455: every component with a repository is built, each by a request of
     * its own. Only the primary one was, whatever the site was made of.
     */
    public function test_every_component_with_a_repository_is_built(): void
    {
        $project = $this->project();
        $version = $this->version($project);
        $mounts = new Mounts;
        $api = $this->componentWithARepository();
        $guide = $this->componentWithARepository();
        $mounts->attach($version, $this->bareComponent());

        $builds = app(ManualBuilds::class);
        $this->assertSame(ManualBuilds::NO_SOURCE, $builds->refusal($version), 'the one component is uploaded');

        $mounts->attach($version, $guide, mountPath: 'guide', isPrimary: false);
        $mounts->attach($version, $api, mountPath: 'api', isPrimary: false);
        $this->assertNull($builds->refusal($version));

        $first = $builds->start($version, 'manual', null);
        $asked = BuildRequest::query()->where('project_version_id', $version->id)->orderBy('id')->pluck('component_id')->all();

        $this->assertSame([$api->id, $guide->id], $asked, 'and not the uploaded one');
        $this->assertSame($api->id, $first->component_id);
        Queue::assertPushed(RunBuild::class, 2);

        // One build of the whole version, which names none of them (§8.7.12).
        $project->forceFill(['merge_policy' => 'single_pass'])->save();
        $this->assertNull($builds->start($version->refresh(), 'manual', null)->component_id);
        Queue::assertPushed(RunBuild::class, 3);
    }

    /** The Versions page offers "Build now" to somebody who may publish, and the press starts a build. */
    public function test_the_versions_page_offers_build_now_and_starts_a_build(): void
    {
        [$version] = $this->versionWithARepository();
        $admin = $this->userWithRole(Role::OrgAdmin);
        $page = '/o/'.$this->organisation->slug.'/projects/'.$this->projectSlug($version).'/versions';

        $this->as($admin)->get($page)->assertOk()->assertInertia(fn (AssertableInertia $inertia) => $inertia
            ->component('Projects/Versions')
            ->where('versions.0.slug', $version->slug)
            ->where('versions.0.buildable', true));

        $this->as($admin)->from($page)->post($page.'/'.$version->uuid.'/build')
            ->assertRedirect($page)
            ->assertSessionHas('status', (string) __('dashboard.versions.build_started', ['version' => $version->slug]));

        $request = BuildRequest::query()->where('project_version_id', $version->id)->sole();
        $this->assertSame('manual', $request->trigger, '§8.5.3: a person in the dashboard is the `manual` trigger');
        $this->assertSame($admin->id, $request->requested_by);
        Queue::assertPushed(RunBuild::class, 1);
    }

    public function test_the_versions_page_says_why_a_build_cannot_start(): void
    {
        [$version] = $this->versionWithARepository();
        $admin = $this->userWithRole(Role::OrgAdmin);
        $page = '/o/'.$this->organisation->slug.'/projects/'.$this->projectSlug($version).'/versions';
        config(['builds.enabled' => false]);

        $this->as($admin)->get($page)->assertInertia(fn (AssertableInertia $inertia) => $inertia
            ->where('versions.0.buildable', false));

        $this->as($admin)->from($page)->post($page.'/'.$version->uuid.'/build')
            ->assertSessionHasErrors(['build' => (string) __('dashboard.versions.build_disabled', ['version' => $version->slug])]);

        $this->assertSame(0, BuildRequest::query()->count());
    }

    /** 🛑 Somebody who may not publish is neither offered the button nor let through: 404. */
    public function test_a_member_cannot_start_a_build(): void
    {
        [$version] = $this->versionWithARepository();
        $member = $this->userWithRole(Role::OrgMember);
        $page = '/o/'.$this->organisation->slug.'/projects/'.$this->projectSlug($version).'/versions';

        $this->as($member)->get($page)->assertOk()->assertInertia(fn (AssertableInertia $inertia) => $inertia
            ->where('versions.0.buildable', false));

        $this->as($member)->post($page.'/'.$version->uuid.'/build')->assertNotFound();

        $this->assertSame(0, BuildRequest::query()->count());
        Queue::assertNothingPushed();
    }

    /** @return array{ProjectVersion, Component} */
    private function versionWithARepository(): array
    {
        $version = $this->version($this->project());
        $component = $this->componentWithARepository();

        (new Mounts)->attach($version, $component);

        return [$version, $component];
    }

    private function project(): Project
    {
        return Project::query()->create([
            'slug' => 'docs-'.bin2hex(random_bytes(3)),
            'name' => 'Docs',
            'visibility' => 'public',
        ]);
    }

    private function version(Project $project): ProjectVersion
    {
        $version = new ProjectVersion;
        $version->forceFill([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'project_id' => $project->id,
            'slug' => 'latest',
            'kind' => 'channel',
            'language' => 'en',
            'active' => true,
            'listed' => true,
            'published' => false,
            'visibility' => AccessLevel::Public->value,
            'ref_name' => 'main',
            'ref_kind' => 'branch',
        ])->save();

        $project->forceFill(['default_version_id' => $version->id])->save();

        return $version;
    }

    private function bareComponent(): Component
    {
        return (new Components)->register(
            organisationId: $this->organisation->id,
            key: 'guide-'.bin2hex(random_bytes(3)),
            name: 'Guide',
            minAccess: AccessLevel::Public,
        );
    }

    private function componentWithARepository(): Component
    {
        $component = $this->bareComponent();

        $repository = new Repository;
        $repository->forceFill([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'provider' => 'gitea',
            'provider_host' => 'git.internal',
            'clone_url' => 'https://git.internal/docup/'.$component->key.'.git',
            'normalised_url' => 'https://git.internal/docup/'.$component->key,
            'default_branch' => 'main',
            'webhook_state' => 'manual_required',
            'state' => 'active',
        ])->save();

        (new Components)->attachSource($component, $repository);

        return $component;
    }

    private function apiUrl(ProjectVersion $version): string
    {
        return '/api/v3/projects/'.$this->projectSlug($version).'/versions/'.$version->slug.'/builds';
    }

    private function projectSlug(ProjectVersion $version): string
    {
        return (string) Project::query()->whereKey($version->project_id)->value('slug');
    }

    /** @param  list<Capability>  $capabilities */
    private function token(User $holder, array $capabilities): string
    {
        [, $plaintext] = app(ApiTokens::class)->mint(
            user: $holder,
            organisation: $this->organisation,
            name: 'build-'.bin2hex(random_bytes(3)),
            capabilities: $capabilities,
        );

        return (string) $plaintext;
    }

    /** A signed-in request with a fresh step-up stamp, as a session that just signed in has. */
    private function as(User $user): static
    {
        return $this->actingAs($user)->withSession(SessionStamps::fresh());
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
