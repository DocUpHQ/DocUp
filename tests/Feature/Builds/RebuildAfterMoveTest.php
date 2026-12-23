<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Builds;

use App\Artifacts\Publisher;
use App\Auth\AccessLevel;
use App\Auth\OrganisationContext;
use App\Builds\Jobs\RunBuild;
use App\Builds\RebuildAfterMove;
use App\Builds\RunnerArtifact;
use App\Builds\ServedAddress;
use App\Composition\Components;
use App\Composition\Mounts;
use App\Domains\Domains;
use App\Models\Build;
use App\Models\BuildRequest;
use App\Models\ComponentMount;
use App\Models\Domain;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Models\Repository;
use App\Models\User;
use App\Support\Invalidation;
use App\Support\Uuid;
use App\Versions\VersionOperations;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ArchiveWriter;
use Tests\TestCase;

/**
 * 🛑 RM-403, §8.7.11: a site built for one address is built again by itself
 * when its address moves.
 *
 * Docusaurus, VitePress and Starlight write the address they are served from
 * into every page, so a renamed version served its old build with no styles
 * until somebody pressed Build. Every move passes through
 * `Invalidation::bumpRouting()`, which asks {@see RebuildAfterMove} after the
 * commit; these tests move a version and look for the build request.
 */
final class RebuildAfterMoveTest extends TestCase
{
    use DatabaseTransactions;

    private OrganisationContext $context;

    private Organisation $organisation;

    private string $fixtures;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('artifacts');
        Queue::fake();
        config(['builds.enabled' => true]);

        $this->fixtures = sys_get_temp_dir().'/docup-moved-'.getmypid();

        if (! is_dir($this->fixtures)) {
            mkdir($this->fixtures, 0o755, true);
        }

        $this->context = app(OrganisationContext::class);
        $this->context->spanAllOrganisations();
        $this->organisation = Organisation::query()->create([
            'name' => 'Moved Co',
            'slug' => 'moved-'.bin2hex(random_bytes(4)),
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

    public function test_a_renamed_version_built_for_its_old_address_is_built_again(): void
    {
        $version = $this->servedFrom('/en/v2/');
        $renamer = User::factory()->create();

        app(VersionOperations::class)->rename($version, 'v3', $renamer->id);

        $request = BuildRequest::query()->where('project_version_id', $version->id)->sole();
        $this->assertSame('manual', $request->trigger, 'the person who moved it asked, in effect');
        $this->assertSame($renamer->id, $request->requested_by);
        $this->assertSame('queued', $request->state);
        Queue::assertPushed(RunBuild::class, 1);
    }

    /** 🛑 §8.8.5 (RM-446): the rebuild is of the newest commit, which is what a rollback withdrew. */
    public function test_a_pinned_version_that_moves_is_not_built_over_its_pin(): void
    {
        $version = $this->servedFrom('/en/v2/');
        $version->forceFill(['pinned' => true])->save();

        app(VersionOperations::class)->rename($version, 'v3', User::factory()->create()->id);

        $this->assertSame(0, BuildRequest::query()->where('project_version_id', $version->id)->count());
    }

    public function test_a_build_with_no_address_works_anywhere_and_is_left_alone(): void
    {
        $version = $this->servedFrom(null);

        app(VersionOperations::class)->rename($version, 'v3');

        $this->assertSame(0, BuildRequest::query()->count());
        Queue::assertNothingPushed();
    }

    public function test_a_routing_change_that_moves_nothing_asks_for_nothing(): void
    {
        $version = $this->servedFrom('/en/v2/');

        Invalidation::bumpRouting($version->project_id, 'version pointer change', $version->organisation_id);

        $this->assertFalse(app(RebuildAfterMove::class)->moved($version->refresh()));
        $this->assertSame(0, BuildRequest::query()->count());
    }

    /**
     * 🛑 A publish moves nothing and asks nothing, even where the build and
     * the address disagree: asked after every publish, a disagreement would
     * be a build loop. Only the operations that move an address ask.
     */
    public function test_a_publish_asks_for_nothing_and_a_domain_move_does(): void
    {
        $version = $this->servedFrom('/en/elsewhere/');

        // What a publish does to routing, with the same cause a rename uses.
        Invalidation::bumpRouting($version->project_id, 'version pointer change', $version->organisation_id);
        $this->assertSame(0, BuildRequest::query()->count(), 'a publish moves nothing');

        $domain = new Domain;
        $domain->forceFill([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'host' => 'docs.'.bin2hex(random_bytes(4)).'.example',
            'kind' => 'custom',
            'state' => 'active',
            'verified_at' => now(),
        ])->save();
        $project = Project::query()->whereKey($version->project_id)->sole();

        app(Domains::class)->mount($domain, $project, 'docs');

        $this->assertSame('/docs/en/v2/', ServedAddress::of($version->refresh(), ComponentMount::query()->where('project_version_id', $version->id)->sole()));
        $this->assertSame(1, BuildRequest::query()->where('project_version_id', $version->id)->count(), 'a domain move does');
    }

    public function test_with_building_off_nothing_is_asked(): void
    {
        $version = $this->servedFrom('/en/v2/');
        config(['builds.enabled' => false]);

        app(VersionOperations::class)->rename($version, 'v3');

        $this->assertSame(0, BuildRequest::query()->count());
        Queue::assertNothingPushed();
    }

    public function test_a_build_already_on_its_way_is_not_asked_for_twice(): void
    {
        $version = $this->servedFrom('/en/v2/');

        app(VersionOperations::class)->rename($version, 'v3');
        app(VersionOperations::class)->rename($version->refresh(), 'v4');

        $this->assertSame(1, BuildRequest::query()->where('project_version_id', $version->id)->count());
    }

    public function test_a_rename_that_rolls_back_asks_for_nothing(): void
    {
        $version = $this->servedFrom('/en/v2/');

        try {
            DB::transaction(static function () use ($version): never {
                app(VersionOperations::class)->rename($version, 'v3');

                throw new \RuntimeException('rolled back');
            });
        } catch (\RuntimeException) {
            // The rename never happened.
        }

        $this->assertSame(0, BuildRequest::query()->count());
    }

    /**
     * A published version, served by a build of a component with a
     * repository, made for `$basePath`.
     */
    private function servedFrom(?string $basePath): ProjectVersion
    {
        $component = (new Components)->register(
            organisationId: $this->organisation->id,
            key: 'site-'.bin2hex(random_bytes(3)),
            name: 'Site',
            minAccess: AccessLevel::Public,
        );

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

        $project = Project::query()->create([
            'slug' => 'site-'.bin2hex(random_bytes(3)),
            'name' => 'Site',
            'visibility' => 'public',
        ]);

        $version = new ProjectVersion;
        $version->forceFill([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'project_id' => $project->id,
            'slug' => 'v2',
            'kind' => 'release',
            'language' => 'en',
            'active' => true,
            'listed' => true,
            'published' => false,
            'visibility' => AccessLevel::Public->value,
        ])->save();
        $project->forceFill(['default_version_id' => $version->id])->save();

        (new Mounts)->attach($version, $component);

        $archive = (new ArchiveWriter)
            ->add('html/index.html', "<!doctype html><html><head></head><body>x</body></html>\n")
            ->toTarGz($this->fixtures.'/t-'.bin2hex(random_bytes(4)).'.tar.gz');
        $build = app(Publisher::class)->publishFrom(new RunnerArtifact($archive, $version, null, []))->build;
        $this->assertInstanceOf(Build::class, $build);
        $build->forceFill(['base_path' => $basePath])->save();

        $version->refresh();
        $this->assertTrue($version->published, 'the fixture publishes');

        return $version;
    }
}
