<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Projects;

use App\Artifacts\Publisher;
use App\Auth\AccessLevel;
use App\Auth\ApiTokens;
use App\Auth\Capability;
use App\Auth\OrganisationContext;
use App\Auth\Role;
use App\Auth\SessionStamps;
use App\Composition\LockedComponents;
use App\Models\Component;
use App\Models\ComponentMount;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Models\User;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use Tests\Support\ArchiveWriter;
use Tests\TestCase;

/**
 * §8.7.7, RM-278: publish while the project is private, look, then open it.
 *
 * The pages stay locked, because a component's ceiling is its own. These tests
 * are about somebody being told, and given the way on.
 */
final class LockedComponentsTest extends TestCase
{
    use DatabaseTransactions;

    private OrganisationContext $context;

    private Organisation $organisation;

    private Project $project;

    private ProjectVersion $version;

    private string $host;

    private string $fixtures;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('artifacts');
        Cache::flush();

        $this->fixtures = sys_get_temp_dir().'/docup-locked-'.getmypid();

        if (! is_dir($this->fixtures)) {
            mkdir($this->fixtures, 0o755, true);
        }

        $this->context = app(OrganisationContext::class);
        $this->context->spanAllOrganisations();

        $this->organisation = Organisation::query()->create([
            'name' => 'Locked Co',
            'slug' => 'locked-'.bin2hex(random_bytes(4)),
        ]);
        $this->context->for($this->organisation->id);

        $slug = 'locked-'.bin2hex(random_bytes(3));
        $this->host = $slug.'.'.$this->docsApex();
        $this->project = $this->privateProject($slug);
        $this->version = $this->versionOf($this->project);
        $this->project->forceFill(['default_version_id' => $this->version->id])->save();
        $this->giveTheProjectADefaultSubdomain($slug);
        $this->publish($this->version, ['html/index.html' => '<!doctype html><title>Home</title><p>Home</p>']);
        $this->context->forget();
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

    /** 🛑 Publish first, open second: the whole journey, to a page anybody can read. */
    public function test_opening_a_project_says_what_is_still_locked_and_the_way_on_works(): void
    {
        $token = $this->token();

        // The project first. Its version is still closed, so nothing admits
        // a reader the component would refuse.
        $this->withToken($token)->putJson($this->api('/visibility'), ['visibility' => 'public'])
            ->assertOk()
            ->assertExactJsonStructure(['data', 'locked_components'])
            ->assertJsonPath('locked_components', []);

        $answer = $this->withToken($token)
            ->putJson($this->api('/versions/'.$this->version->uuid.'/visibility'), ['visibility' => 'public'])
            ->assertOk();

        $component = $this->homeComponent();
        $answer->assertJsonPath('locked_components', [[
            'component' => $component->uuid,
            'key' => $component->key,
            'name' => $component->name,
            'min_access' => 'members',
            'opens_to' => 'public',
            'other_projects' => 0,
            'versions' => [[
                'id' => $this->version->uuid,
                'slug' => 'latest',
                'language' => 'en',
                'mount_path' => '',
                'visibility' => 'public',
                'published' => true,
            ]],
        ]]);

        $this->assertSame(401, $this->read());

        $administrator = $this->userWithRole(Role::OrgAdmin);

        $this->actingAs($administrator)->get($this->screen())->assertOk()->assertInertia(
            static fn (AssertableInertia $page): AssertableInertia => $page
                ->component('Projects/Show')
                ->has('locked', 1)
                ->where('locked.0.opens_to', 'public')
                ->where('mayOpenComponents', true)
                ->where('opened', null),
        );

        $this->actingAs($administrator)->withSession($this->confirmed())
            ->put($this->screen('/components/'.$component->uuid.'/min-access'), ['min_access' => 'public'])
            ->assertRedirect($this->screen())
            ->assertSessionHas('component_opened', ['name' => $component->name, 'versions' => ['latest']]);

        $this->assertSame(AccessLevel::Public, $component->refresh()->min_access);
        $this->assertSame(1, DB::table('audit_events')
            ->where('action', 'component.ceiling.loosened')
            ->where('subject_id', $component->id)
            ->where('actor_id', $administrator->id)
            ->count());

        // Taken down, as the page said, until a person publishes again.
        $this->assertSame(404, $this->read());

        $this->context->for($this->organisation->id);
        $this->publish($this->version, ['html/index.html' => '<!doctype html><title>Home</title><p>Home</p>'], $administrator->id);
        $this->assertSame([], (new LockedComponents)->in($this->project->refresh()));
        $this->context->forget();

        $this->assertSame(200, $this->read());
    }

    /**
     * A version that is not published counts, because the publisher would
     * refuse it; one that is switched off does not, until it is asked about.
     */
    public function test_which_versions_count(): void
    {
        $this->context->for($this->organisation->id);
        $this->open();

        $this->version->refresh()->forceFill(['published' => false])->save();
        $rows = (new LockedComponents)->in($this->project);
        $this->assertFalse($rows[0]['versions'][0]['published']);

        $this->version->forceFill(['active' => false])->save();
        $this->assertSame([], (new LockedComponents)->in($this->project));
        $this->assertCount(1, (new LockedComponents)->in($this->project, $this->version));
    }

    /**
     * Two versions, opened to different levels: one answer, and the level that
     * opens both. Another project that shows the component is counted.
     */
    public function test_one_level_opens_every_version_it_is_locked_in(): void
    {
        $this->context->for($this->organisation->id);
        $component = $this->homeComponent();
        $component->forceFill(['min_access' => AccessLevel::Restricted->value])->save();
        $this->open();

        $signedIn = $this->versionOf($this->project, 'next', AccessLevel::Authenticated);
        $this->mount($component, $signedIn, 'shared');

        $elsewhere = $this->versionOf($this->privateProject('other-'.bin2hex(random_bytes(3))));
        $this->mount($component, $elsewhere, '');

        $rows = (new LockedComponents)->in($this->project);

        $this->assertCount(1, $rows);
        $this->assertSame('public', $rows[0]['opens_to']);
        $this->assertSame(1, $rows[0]['other_projects']);
        $this->assertEqualsCanonicalizing(['latest', 'next'], array_column($rows[0]['versions'], 'slug'));

        // The order the versions are read in must not decide it.
        $alone = (new LockedComponents)->in($this->project, $signedIn);
        $this->assertSame('authenticated', $alone[0]['opens_to']);
    }

    /**
     * 🛑 The button opens what the page offered and nothing wider, and it is
     * for somebody who may change components, with a recent confirmation.
     */
    public function test_who_may_open_one_and_to_what(): void
    {
        $this->context->for($this->organisation->id);
        $this->version->forceFill(['visibility' => 'authenticated'])->save();
        $this->project->forceFill(['visibility' => 'public'])->save();
        $component = $this->homeComponent();
        $this->context->forget();

        $url = $this->screen('/components/'.$component->uuid.'/min-access');
        $administrator = $this->userWithRole(Role::OrgAdmin);
        $auditor = $this->userWithRole(Role::OrgAuditor);

        $this->actingAs($administrator)->withSession($this->confirmed(minutesAgo: 60))
            ->put($url, ['min_access' => 'authenticated'])
            ->assertRedirect(route('password.confirm'));
        $this->assertSame(AccessLevel::Members, $component->refresh()->min_access, 'no recent confirmation');

        $this->actingAs($administrator)->withSession($this->confirmed())->from($this->screen())
            ->put($url, ['min_access' => 'public'])
            ->assertSessionHasErrors('min_access');
        $this->assertSame(AccessLevel::Members, $component->refresh()->min_access, 'wider than was offered');

        $this->actingAs($auditor)->withSession($this->confirmed())
            ->put($url, ['min_access' => 'authenticated'])
            ->assertNotFound();
        $this->assertSame(AccessLevel::Members, $component->refresh()->min_access, 'an auditor changes nothing');

        $this->actingAs($auditor)->get($this->screen())->assertOk()->assertInertia(
            static fn (AssertableInertia $page): AssertableInertia => $page
                ->has('locked', 1)
                ->where('mayOpenComponents', false),
        );

        // A component that is not locked here is not this route's to change.
        $this->actingAs($administrator)->withSession($this->confirmed())
            ->put($this->screen('/components/'.Uuid::toText(Uuid::v7()).'/min-access'), ['min_access' => 'authenticated'])
            ->assertNotFound();
    }

    private function open(): void
    {
        $this->project->forceFill(['visibility' => 'public'])->save();
        $this->version->forceFill(['visibility' => 'public'])->save();
    }

    private function homeComponent(): Component
    {
        return $this->context->acrossAllOrganisations(
            fn (): Component => Component::query()->where('canonical_project_id', $this->project->id)->sole(),
        );
    }

    private function mount(Component $component, ProjectVersion $version, string $path): void
    {
        $mount = new ComponentMount;
        $mount->forceFill([
            'organisation_id' => $this->organisation->id,
            'project_version_id' => $version->id,
            'component_id' => $component->id,
            'mount_path' => $path,
            'is_primary' => $path === '',
            'min_access_snapshot' => $component->min_access->value,
        ])->save();
    }

    private function privateProject(string $slug): Project
    {
        return Project::query()->create(['slug' => $slug, 'name' => 'Locked Demo', 'visibility' => 'members']);
    }

    private function versionOf(Project $project, string $slug = 'latest', AccessLevel $level = AccessLevel::Members): ProjectVersion
    {
        $version = new ProjectVersion;
        $version->forceFill([
            'organisation_id' => $this->organisation->id,
            'project_id' => $project->id,
            'slug' => $slug,
            'kind' => 'channel',
            'language' => 'en',
            'active' => true,
            'visibility' => $level->value,
        ])->save();

        return $version;
    }

    /** The status an anonymous reader gets for the first page. */
    private function read(): int
    {
        return $this->app->handle(Request::create('http://'.$this->host.'/en/latest/', 'GET'))->getStatusCode();
    }

    /** @return array<string, int> a sign-in confirmed this long ago (§8.13.5) */
    private function confirmed(int $minutesAgo = 0): array
    {
        $at = now()->subMinutes($minutesAgo)->getTimestamp();

        return [SessionStamps::CONFIRMED_AT => $at, 'auth.password_confirmed_at' => $at];
    }

    private function api(string $path): string
    {
        return $this->appOrigin().'/api/v3/projects/'.Uuid::toText($this->project->id).$path;
    }

    private function screen(string $path = ''): string
    {
        return $this->appOrigin().'/o/'.$this->organisation->slug.'/projects/'.$this->project->slug.$path;
    }

    /** Absolute: a reader request moves `url()`'s root to the docs host. */
    private function appOrigin(): string
    {
        $url = config('app.url');

        return rtrim(is_string($url) && $url !== '' ? $url : 'http://localhost', '/');
    }

    private function token(): string
    {
        $user = $this->userWithRole(Role::OrgAdmin);
        $this->context->for($this->organisation->id);

        [, $plaintext] = app(ApiTokens::class)->mint(
            user: $user,
            organisation: $this->organisation,
            name: 'locked-'.bin2hex(random_bytes(3)),
            capabilities: [Capability::ProjectView, Capability::ProjectVisibilityUpdate],
        );

        $this->context->forget();

        return (string) $plaintext;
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

    /** @param array<string, string> $files */
    private function publish(ProjectVersion $version, array $files, ?string $actorId = null): void
    {
        $writer = new ArchiveWriter;

        foreach ($files as $path => $contents) {
            $writer->add($path, $contents);
        }

        $archive = $writer->toTarGz($this->fixtures.'/'.bin2hex(random_bytes(4)).'.tar.gz');

        $version->refresh();

        /** @var Publisher $publisher */
        $publisher = app(Publisher::class);
        $publisher->publishUpload($version, $archive, actorId: $actorId);
    }

    private function docsApex(): string
    {
        $apex = config('docup.origins.docs');

        return is_string($apex) && $apex !== '' ? $apex : 'docup-docs.test';
    }

    private function giveTheProjectADefaultSubdomain(string $slug): void
    {
        $domainId = Uuid::v7();

        DB::table('domains')->insert([
            'id' => $domainId,
            'organisation_id' => $this->organisation->id,
            'host' => $slug.'.'.$this->docsApex(),
            'kind' => 'default_subdomain',
            'state' => 'active',
            'verified_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('domain_mounts')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'domain_id' => $domainId,
            'project_id' => $this->project->id,
            'path_prefix' => '',
            'mode' => 'canonical',
            'mount_exposure' => 'inherit',
            'position' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
