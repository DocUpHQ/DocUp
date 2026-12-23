<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Composition;

use App\Artifacts\Publisher;
use App\Auth\AccessLevel;
use App\Auth\ApiTokens;
use App\Auth\Capability;
use App\Auth\OrganisationContext;
use App\Auth\Role;
use App\Auth\SessionStamps;
use App\Builds\RunnerArtifact;
use App\Composition\Components;
use App\Composition\HeldChangeMissing;
use App\Composition\HeldChanges;
use App\Composition\HeldChangeSuperseded;
use App\Composition\Mounts;
use App\Composition\Promotion;
use App\Models\Build;
use App\Models\Component;
use App\Models\DriftEvent;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Models\User;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use Tests\Support\ArchiveWriter;
use Tests\TestCase;

/**
 * RM-366: a change held on a `manual` version can be approved or rejected.
 *
 * §8.8.7 holds every change to a release-kind version after its first
 * publish, and {@see Promotion::approve()} was the only way
 * to release one, with no caller: no route, page or command. So a held upload
 * stayed held for good. These hold the decision, in the service, the API and
 * the dashboard, and that an approval publishes what was held.
 */
final class HeldChangesTest extends TestCase
{
    use DatabaseTransactions;

    private OrganisationContext $context;

    private Organisation $organisation;

    private string $fixtures;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Storage::fake('artifacts');
        Cache::flush();

        $this->fixtures = sys_get_temp_dir().'/docup-held-'.getmypid();

        if (! is_dir($this->fixtures)) {
            mkdir($this->fixtures, 0o755, true);
        }

        $this->context = app(OrganisationContext::class);
        $this->context->spanAllOrganisations();

        $this->organisation = Organisation::query()->create([
            'name' => 'Held Co',
            'slug' => 'held-'.bin2hex(random_bytes(4)),
        ]);

        $this->context->for($this->organisation->id);
    }

    protected function tearDown(): void
    {
        $this->context->forget();

        foreach ((array) glob($this->fixtures.'/*') as $file) {
            if (is_string($file)) {
                @unlink($file);
            }
        }

        @rmdir($this->fixtures);

        parent::tearDown();
    }

    /** 🛑 Approving publishes what was held, and the approval names the revision it let through. */
    public function test_approving_a_held_change_publishes_it(): void
    {
        [$version, , $held] = $this->releaseWithAHeldChange();
        $serving = $version->refresh()->getRawOriginal('published_manifest_id');

        $outcome = app(HeldChanges::class)->approve($version, null, 'checked the new pages');

        $this->assertNotNull($outcome);
        $this->assertTrue($outcome->published);
        $this->assertNotSame($serving, $version->refresh()->getRawOriginal('published_manifest_id'), 'the held change is now served');
        $this->assertSame('published', $held->refresh()->state);

        $event = DriftEvent::query()->where('project_version_id', $version->id)->sole();
        $this->assertSame('approved', $event->state);
        $this->assertSame('checked the new pages', $event->decision_reason);
        $this->assertNotNull($event->manifest_id);
        $this->assertTrue(DB::table('audit_events')->where('action', 'composition.drift_approved')->where('subject_id', $version->id)->exists());
    }

    /** Rejecting leaves the version serving what it served, and the held build as it finished. */
    public function test_rejecting_a_held_change_keeps_what_is_served(): void
    {
        [$version, , $held] = $this->releaseWithAHeldChange();
        $serving = $version->refresh()->getRawOriginal('published_manifest_id');

        app(HeldChanges::class)->reject($version, null, 'not ready');

        $this->assertSame($serving, $version->refresh()->getRawOriginal('published_manifest_id'));
        // RM-545: still `published`, because the staging version it was built for serves it.
        $this->assertSame('published', $held->refresh()->state);
        $this->assertSame('rejected', DriftEvent::query()->where('project_version_id', $version->id)->sole()->state);
        $this->assertNull(app(HeldChanges::class)->waiting($version), 'nothing is waiting any more');
    }

    /** 🛑 Only the newest held change is decided; an older one still waiting is rejected as superseded. */
    public function test_only_the_newest_held_change_is_decided(): void
    {
        [$version, $component] = $this->releaseWithAHeldChange();
        $newest = $this->buildFor($component, str_repeat('3', 40));
        app(Publisher::class)->publishExistingBuild($version->refresh(), $newest);
        $this->assertSame(2, DriftEvent::query()->where('project_version_id', $version->id)->where('state', 'pending')->count());

        app(HeldChanges::class)->approve($version, null);

        $events = DriftEvent::query()->where('project_version_id', $version->id)->orderBy('created_at')->orderBy('id')->get();
        $this->assertSame(['rejected', 'approved'], $events->pluck('state')->all());
        $this->assertSame(HeldChanges::SUPERSEDED, $events->first()?->decision_reason);
        $this->assertSame('published', $newest->refresh()->state, 'the newest held build is what is published');
    }

    /**
     * 🛑 RM-554 (§8.8.7): a decision names the change the person looked at,
     * and is refused when a newer one has arrived. Approving "the newest"
     * published a build nobody had checked and recorded the checked one as
     * superseded.
     */
    public function test_a_decision_naming_an_older_change_is_refused(): void
    {
        [$version, $component] = $this->releaseWithAHeldChange();
        $checked = Uuid::toText((string) DriftEvent::query()->where('project_version_id', $version->id)->where('state', 'pending')->value('id'));
        $served = $version->refresh()->published_manifest_id;
        $newest = $this->buildFor($component, str_repeat('3', 40));
        app(Publisher::class)->publishExistingBuild($version->refresh(), $newest);

        try {
            app(HeldChanges::class)->approve($version, null, eventId: $checked);
            $this->fail('🛑 a change nobody checked was approved');
        } catch (HeldChangeSuperseded) {
            // What matters is below.
        }

        $this->assertSame($served, $version->refresh()->published_manifest_id, 'nothing was published');
        $this->assertSame(2, DriftEvent::query()->where('project_version_id', $version->id)->where('state', 'pending')->count(), 'nothing was decided');

        $url = '/api/v3/projects/'.$this->projectSlug($version).'/versions/'.$version->slug.'/held-change/approve';
        $this->withToken($this->token([Capability::ProjectVersionPublish]))->postJson($url, ['event' => $checked])
            ->assertStatus(409)->assertJsonPath('error', 'held_change_superseded');
    }

    /** A decision with nothing held says so, rather than failing. */
    public function test_nothing_held_is_refused(): void
    {
        [$version, $component] = $this->releaseVersionMounting();
        app(Publisher::class)->publishExistingBuild($version, $this->buildFor($component));

        $this->expectException(HeldChangeMissing::class);

        app(HeldChanges::class)->approve($version->refresh(), null);
    }

    /** 🛑 The API approves and rejects, with the capability that uploads, and says when nothing is held. */
    public function test_the_api_decides_a_held_change(): void
    {
        [$version, , $held] = $this->releaseWithAHeldChange();
        $url = '/api/v3/projects/'.$this->projectSlug($version).'/versions/'.$version->slug.'/held-change/';
        $token = $this->token([Capability::OrganisationView, Capability::ProjectView, Capability::ProjectVersionPublish]);

        $this->withToken($token)->postJson($url.'approve', ['reason' => 'looks right'])
            ->assertOk()
            ->assertExactJson(['data' => ['decision' => 'approved', 'published' => true]]);
        $this->assertSame('published', $held->refresh()->state);

        $this->withToken($token)->postJson($url.'reject')
            ->assertNotFound()
            ->assertJsonPath('error', 'no_held_change');

        $this->withToken($token)->postJson($url.'withdraw')->assertNotFound();
    }

    /** 🛑 A token without the publishing capability is refused, and nothing is decided. */
    public function test_the_api_refuses_a_token_that_may_not_publish(): void
    {
        [$version] = $this->releaseWithAHeldChange();
        $token = $this->token([Capability::OrganisationView, Capability::ProjectView]);

        $this->withToken($token)
            ->postJson('/api/v3/projects/'.$this->projectSlug($version).'/versions/'.$version->slug.'/held-change/approve')
            ->assertForbidden();

        $this->assertSame('pending', DriftEvent::query()->where('project_version_id', $version->id)->sole()->state);
    }

    /** The Versions page offers the decision to somebody who may publish, and the decision is made through it. */
    public function test_the_versions_page_offers_and_makes_the_decision(): void
    {
        [$version] = $this->releaseWithAHeldChange();
        $admin = $this->userWithRole(Role::OrgAdmin);
        $page = '/o/'.$this->organisation->slug.'/projects/'.$this->projectSlug($version).'/versions';

        $this->as($admin)->get($page)->assertOk()->assertInertia(fn (AssertableInertia $inertia) => $inertia
            ->component('Projects/Versions')
            ->where('versions.0.slug', $version->slug)
            ->where('versions.0.held.mounts_changed', 1));

        $this->as($admin)->from($page)->post($page.'/'.$version->uuid.'/held-change/reject')
            ->assertRedirect($page)
            ->assertSessionHas('status', (string) __('dashboard.versions.held_rejected', ['version' => $version->slug]));
        $this->assertSame('rejected', DriftEvent::query()->where('project_version_id', $version->id)->sole()->state);

        $this->as($admin)->from($page)->post($page.'/'.$version->uuid.'/held-change/approve')
            ->assertSessionHasErrors('held');
    }

    /** 🛑 Somebody who may not publish is neither shown the held change nor let through: 404. */
    public function test_a_member_cannot_decide_a_held_change(): void
    {
        [$version] = $this->releaseWithAHeldChange();
        $member = $this->userWithRole(Role::OrgMember);
        $page = '/o/'.$this->organisation->slug.'/projects/'.$this->projectSlug($version).'/versions';

        $this->as($member)->get($page)->assertOk()->assertInertia(fn (AssertableInertia $inertia) => $inertia
            ->where('versions.0.held', null));

        $this->as($member)->post($page.'/'.$version->uuid.'/held-change/approve')->assertNotFound();
        $this->assertSame('pending', DriftEvent::query()->where('project_version_id', $version->id)->sole()->state);
    }

    /**
     * A release version that has published once and holds a second build.
     *
     * @return array{ProjectVersion, Component, Build}
     */
    private function releaseWithAHeldChange(): array
    {
        [$version, $component] = $this->releaseVersionMounting();

        app(Publisher::class)->publishExistingBuild($version, $this->buildFor($component, str_repeat('1', 40)));

        $held = $this->buildFor($component, str_repeat('2', 40));
        $outcome = app(Publisher::class)->publishExistingBuild($version->refresh(), $held);
        $this->assertTrue($outcome->awaitingApproval, 'the second build is held');

        return [$version->refresh(), $component, $held];
    }

    /** @return array{ProjectVersion, Component} */
    private function releaseVersionMounting(): array
    {
        $component = (new Components)->register(
            organisationId: $this->organisation->id,
            key: 'handbook-'.bin2hex(random_bytes(3)),
            name: 'Handbook',
            minAccess: AccessLevel::Public,
        );

        $project = Project::query()->create([
            'slug' => 'release-'.bin2hex(random_bytes(3)),
            'name' => 'Release',
            'visibility' => 'public',
        ]);

        $version = new ProjectVersion;
        $version->forceFill([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'project_id' => $project->id,
            'slug' => 'v2.0',
            'kind' => 'release',
            'language' => 'en',
            'active' => true,
            'listed' => true,
            'published' => false,
            'visibility' => AccessLevel::Public->value,
            'publish_mode' => 'manual',
        ])->save();

        $project->forceFill(['default_version_id' => $version->id])->save();

        (new Mounts)->attach($version, $component);

        return [$version, $component];
    }

    /** A successful build of the component, made through another project as the runner would. */
    private function buildFor(Component $component, ?string $commit = null): Build
    {
        $project = Project::query()->create([
            'slug' => 'staging-'.bin2hex(random_bytes(4)),
            'name' => 'Staging',
            'visibility' => 'public',
        ]);

        $staging = new ProjectVersion;
        $staging->forceFill([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'project_id' => $project->id,
            'slug' => 'latest',
            'kind' => 'channel',
            'language' => 'en',
            'active' => true,
            'published' => false,
            'visibility' => AccessLevel::Public->value,
        ])->save();

        $project->forceFill(['default_version_id' => $staging->id])->save();

        (new Mounts)->attach($staging, $component);

        $archive = (new ArchiveWriter)
            ->add('html/index.html', "<!doctype html><html><head></head><body>x</body></html>\n")
            ->toTarGz($this->fixtures.'/t-'.bin2hex(random_bytes(4)).'.tar.gz');

        $build = app(Publisher::class)->publishFrom(new RunnerArtifact($archive, $staging, null, []))->build;
        $this->assertInstanceOf(Build::class, $build);
        $build->forceFill(['commit_sha' => $commit ?? str_repeat('0', 40)])->save();

        return $build;
    }

    private function projectSlug(ProjectVersion $version): string
    {
        return (string) Project::query()->whereKey($version->project_id)->value('slug');
    }

    /** @param  list<Capability>  $capabilities */
    private function token(array $capabilities): string
    {
        [, $plaintext] = app(ApiTokens::class)->mint(
            user: $this->userWithRole(Role::OrgAdmin),
            organisation: $this->organisation,
            name: 'held-'.bin2hex(random_bytes(3)),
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
