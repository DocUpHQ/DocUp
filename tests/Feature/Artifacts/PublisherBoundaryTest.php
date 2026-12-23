<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Artifacts;

use App\Access\ReaderGate;
use App\Artifacts\ArtifactStore;
use App\Artifacts\Publisher;
use App\Auth\AccessLevel;
use App\Auth\OrganisationContext;
use App\Builds\PublishSource;
use App\Composition\Components;
use App\Composition\CompositionRefused;
use App\Composition\CompositionRejection;
use App\Composition\Mounts;
use App\Models\Build;
use App\Models\ComponentMount;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Seo\GeneratedArtifacts;
use App\Seo\GeneratedStore;
use App\Serving\ManifestReader;
use App\Support\Uuid;
use App\Versions\VersionOperations;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ArchiveWriter;
use Tests\TestCase;

/**
 * What the publisher does when something changed under it.
 *
 * A build can finish after its project was deleted; a caller can hold a
 * version loaded before somebody deleted it; the generated files can fail to
 * write after the pointer has moved. Each of these paths was unexecuted by
 * the suite when the publisher was split into named steps (RM-90), and §9.4's
 * mutation gate mutates a changed class whole, so each is proved here rather
 * than left as a branch nobody had seen run.
 */
final class PublisherBoundaryTest extends TestCase
{
    use DatabaseTransactions;

    private OrganisationContext $context;

    private Organisation $organisation;

    private Project $project;

    private ProjectVersion $version;

    private string $fixtures;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('artifacts');

        $this->fixtures = sys_get_temp_dir().'/docup-publisher-boundary-'.getmypid();

        if (! is_dir($this->fixtures)) {
            mkdir($this->fixtures, 0o755, true);
        }

        $this->context = app(OrganisationContext::class);
        $this->context->spanAllOrganisations();

        $this->organisation = Organisation::query()->create([
            'name' => 'Boundary Co',
            'slug' => 'boundary-'.bin2hex(random_bytes(4)),
        ]);

        $this->context->for($this->organisation->id);

        $this->project = Project::query()->create(['slug' => 'docs', 'name' => 'Docs', 'visibility' => 'public']);

        $this->version = new ProjectVersion;
        $this->version->forceFill([
            'organisation_id' => $this->organisation->id,
            'project_id' => $this->project->id,
            'slug' => 'latest',
            'kind' => 'channel',
            'language' => 'en',
            'visibility' => 'public',
            'publish_mode' => ProjectVersion::defaultPublishModeFor('channel'),
        ])->save();
    }

    protected function tearDown(): void
    {
        $this->context->forget();

        if (is_dir($this->fixtures)) {
            foreach ((array) glob($this->fixtures.'/*') as $file) {
                if (is_string($file)) {
                    @unlink($file);
                }
            }

            @rmdir($this->fixtures);
        }

        parent::tearDown();
    }

    /** A build that finishes after its project was deleted publishes nothing. */
    public function test_a_tree_for_a_deleted_project_is_refused_before_anything_is_written(): void
    {
        $version = $this->fresh();
        $this->project->delete();

        try {
            $this->publisher()->publishUpload($version, $this->tree('orphan'));
            $this->fail('A tree for a deleted project was published.');
        } catch (\RuntimeException $refused) {
            $this->assertSame('A version without a project cannot be published.', $refused->getMessage());
        }

        $this->assertSame(0, Build::query()->where('project_version_id', $this->version->id)->count());
        $this->assertNull($this->fresh()->published_manifest_id);
    }

    /**
     * §11.4's seam: a source that is not the built-in runner describes its
     * tree as an upload, naming who published it and what they said about it,
     * and never an image or a plan it did not have.
     */
    public function test_a_source_other_than_the_runner_records_upload_provenance(): void
    {
        $actor = Uuid::v7();
        $source = new readonly class($this->fresh(), $this->tree('seam'), $actor) implements PublishSource
        {
            public function __construct(
                private ProjectVersion $version,
                private string $archive,
                private string $actor,
            ) {}

            public function archivePath(): string
            {
                return $this->archive;
            }

            public function version(): ProjectVersion
            {
                return $this->version;
            }

            public function actorId(): string
            {
                return $this->actor;
            }

            /** @return array<string, mixed> */
            public function provenanceFacts(): array
            {
                return ['pipeline' => 'external-ci'];
            }
        };

        $outcome = $this->publisher()->publishFrom($source);

        $this->assertTrue($outcome->published);
        $this->assertInstanceOf(Build::class, $outcome->build);

        $store = app(ArtifactStore::class);
        $document = $store->get($store->prefixFor($outcome->build->id).'/provenance.json');
        $this->assertIsString($document);

        /** @var array<string, mixed> $provenance */
        $provenance = json_decode($document, true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame('upload', $provenance['origin'] ?? null);
        $this->assertSame('external-ci', $provenance['pipeline'] ?? null);
        $this->assertSame(bin2hex($actor), $provenance['actor'] ?? null);
        $this->assertArrayNotHasKey('image', $provenance);
        $this->assertArrayNotHasKey('plan_digest', $provenance);
    }

    /** Unpinning what is not pinned is not an act, so it leaves no record. */
    public function test_unpinning_a_version_that_is_not_pinned_records_nothing(): void
    {
        $this->publisher()->unpin($this->fresh(), Uuid::v7());

        $this->assertFalse((bool) $this->fresh()->pinned);
        $this->assertSame(0, $this->auditCount('version.unpinned'));
    }

    /** Unpublishing what is not published answers false and pins nothing. */
    public function test_unpublishing_a_version_that_is_not_published_answers_false(): void
    {
        $this->assertFalse($this->publisher()->unpublish($this->fresh(), 'test.not_published', 'nothing is served'));

        $version = $this->fresh();
        $this->assertFalse((bool) $version->published);
        $this->assertFalse((bool) $version->pinned);
        $this->assertSame(0, $this->auditCount('version.unpublished'));
    }

    /**
     * A version that mounts the project's own component only below the root
     * gets no second mount of it from an upload. The build is recorded
     * against the mount the version has, and publication is refused because
     * nothing owns the root (§8.7.3).
     */
    public function test_an_upload_does_not_mount_again_what_a_version_mounts_below_the_root(): void
    {
        $component = app(Components::class)->register(
            organisationId: $this->organisation->id,
            key: 'docs',
            name: 'Docs',
            minAccess: AccessLevel::Public,
        );
        app(Mounts::class)->attach($this->fresh(), $component, 'handbook', isPrimary: false);

        try {
            $this->publisher()->publishUpload($this->fresh(), $this->tree('mounted'));
            $this->fail('A version with no primary mount was published.');
        } catch (CompositionRefused $refused) {
            $this->assertSame(CompositionRejection::PrimaryMountMissing->value, $refused->identifier());
        }

        $mounts = ComponentMount::query()->where('project_version_id', $this->version->id)->get();
        $this->assertCount(1, $mounts, 'the version still mounts the component once');
        $this->assertSame('handbook', $mounts->sole()->mount_path);
        $this->assertSame(
            [$component->id],
            Build::query()->where('project_version_id', $this->version->id)->pluck('component_id')->all(),
        );
        $this->assertNull($this->fresh()->published_manifest_id);
    }

    /**
     * 🛑 A reused build gets the publish-time checks an upload gets. With its
     * only mount below the root, an upload was refused and a reuse of the
     * same build was accepted (RM-790, B11-21).
     */
    public function test_a_reused_build_is_held_to_the_same_checks_as_an_upload(): void
    {
        $this->publisher()->publishUpload($this->fresh(), $this->tree('first'));
        $build = Build::query()->where('project_version_id', $this->version->id)->firstOrFail();

        ComponentMount::query()->where('project_version_id', $this->version->id)->update(['is_primary' => false]);

        try {
            $this->publisher()->publishExistingBuild($this->fresh(), $build, actorId: null);
            $this->fail('a reused build was published with no primary mount');
        } catch (CompositionRefused $refused) {
            $this->assertSame(CompositionRejection::PrimaryMountMissing->value, $refused->identifier());
        }
    }

    /**
     * A pipeline build keeps the start its row was opened with. Publishing
     * gave it a new one, so a ten-minute build was recorded as one second
     * (RM-790, B13-18).
     */
    public function test_a_pipeline_build_keeps_its_start_time(): void
    {
        $this->publisher()->publishUpload($this->fresh(), $this->tree('opened'));
        $component = (string) Build::query()->where('project_version_id', $this->version->id)->value('component_id');

        $started = now()->subMinutes(10)->startOfSecond();
        $build = new Build;
        $build->forceFill([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'project_version_id' => $this->version->id,
            'component_id' => $component,
            'content_key' => hash('sha256', 'opened-by-the-pipeline'),
            'kind' => 'full',
            'state' => 'running',
            'started_at' => $started,
        ])->save();

        $this->publisher()->publishUpload($this->fresh(), $this->tree('built'), buildId: $build->id);

        $this->assertSame($started->toDateTimeString(), $build->fresh()?->started_at?->toDateTimeString());
    }

    /**
     * 🛑 A wipe during a version's first build asks the build to stop rather
     * than deleting its files, and the build does not go live. The files were
     * deleted while it stored the rest, and its compare-and-swap expected the
     * null pointer the wipe had written, so it published pages that answered
     * errors (RM-794, B11-22).
     */
    public function test_a_wipe_during_a_first_build_stops_it_from_going_live(): void
    {
        $this->publisher()->publishUpload($this->fresh(), $this->tree('earlier'));
        $component = (string) Build::query()->where('project_version_id', $this->version->id)->value('component_id');
        app(VersionOperations::class)->wipe($this->fresh());

        $build = new Build;
        $build->forceFill([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'project_version_id' => $this->version->id,
            'component_id' => $component,
            'content_key' => hash('sha256', 'running-during-the-wipe'),
            'kind' => 'full',
            'state' => 'running',
            'started_at' => now(),
        ])->save();

        app(VersionOperations::class)->wipe($this->fresh());

        $this->assertNotNull($build->refresh()->cancel_requested_at, 'the running build was not asked to stop');
        $this->assertNull($build->refresh()->artifacts_removed_at, 'the running build\'s files were taken from under it');

        $outcome = $this->publisher()->publishUpload($this->fresh(), $this->tree('during'), buildId: $build->id);

        $this->assertFalse($outcome->published, 'a build stopped by the wipe went live');
        $this->assertNull($this->fresh()->published_manifest_id);
        $this->assertSame('cancelled', $build->refresh()->state);
    }

    /**
     * 🛑 RM-444: a version that needs two components is uploaded one at a time.
     * The first is refused, because the second has nothing yet. It was left
     * running for ever, and every later upload to the version answered 500.
     */
    public function test_a_refused_upload_is_kept_and_the_next_one_completes_the_version(): void
    {
        $api = app(Components::class)->register(organisationId: $this->organisation->id, key: 'api', name: 'API', minAccess: AccessLevel::Public);
        $this->publisher()->publishUpload($this->fresh(), $this->tree('zero'));
        app(Mounts::class)->attach($this->fresh(), $api, 'api', isPrimary: false);

        foreach (['one', 'two'] as $marker) {
            try {
                $this->publisher()->publishUpload($this->fresh(), $this->tree($marker));
                $this->fail('A version with an unresolved required mount was published.');
            } catch (CompositionRefused $refused) {
                $this->assertSame(CompositionRejection::RequiredMountUnresolved->value, $refused->identifier());
            }
        }

        $this->assertSame(['published', 'success_unpublished', 'success_unpublished'], Build::query()->where('project_version_id', $this->version->id)->orderBy('id')->pluck('state')->all());

        ComponentMount::query()->where('project_version_id', $this->version->id)->where('component_id', $api->id)->update(['is_required' => false]);
        $this->assertTrue($this->publisher()->publishUpload($this->fresh(), $this->tree('three'))->published);
    }

    /**
     * 🛑 RM-444, RM-445: anything else that goes wrong before the flip leaves
     * the version as it was, a failed build, and no files. Provenance is one
     * such thing, and it used to be written after readers were on the build.
     */
    public function test_a_failure_before_the_flip_leaves_what_readers_have(): void
    {
        $served = $this->publisher()->publishUpload($this->fresh(), $this->tree('served'));
        $source = new readonly class($this->fresh(), $this->tree('late')) implements PublishSource
        {
            public function __construct(private ProjectVersion $version, private string $archive) {}

            public function archivePath(): string
            {
                return $this->archive;
            }

            public function version(): ProjectVersion
            {
                return $this->version;
            }

            public function actorId(): ?string
            {
                return null;
            }

            /** @return array<string, mixed> */
            public function provenanceFacts(): array
            {
                throw new \RuntimeException('the disk is full');
            }
        };

        try {
            $this->publisher()->publishFrom($source);
            $this->fail('the failure was swallowed');
        } catch (\RuntimeException $failure) {
            $this->assertSame('the disk is full', $failure->getMessage());
        }

        $this->assertSame($served->manifest?->id, $this->fresh()->published_manifest_id);
        $late = Build::query()->where('project_version_id', $this->version->id)->where('state', 'failed')->sole();
        $this->assertSame('infra.unexpected_error', $late->failure_identifier);
        $store = app(ArtifactStore::class);
        $this->assertSame([], $store->list($store->prefixFor($late->id)));
        $this->assertNotSame([], $store->list($store->prefixFor((string) $served->build?->id)));
    }

    /**
     * A rollback asked of a version loaded before it was deleted stops at
     * the lock, where the deletion is visible, and moves no pointer.
     */
    public function test_a_rollback_of_a_version_deleted_since_it_was_loaded_is_refused(): void
    {
        $this->publisher()->publishUpload($this->fresh(), $this->tree('one'));
        $this->publisher()->publishUpload($this->fresh(), $this->tree('two'));

        $stale = $this->fresh();
        $serving = $stale->published_manifest_id;
        $this->fresh()->delete();

        try {
            $this->publisher()->rollback($stale, 'undo a bad release');
            $this->fail('A deleted version was rolled back.');
        } catch (\RuntimeException $refused) {
            $this->assertSame('The version disappeared while publishing.', $refused->getMessage());
        }

        $this->assertSame(
            $serving,
            DB::table('project_versions')->where('id', $this->version->id)->value('published_manifest_id'),
        );
    }

    /**
     * Regenerating the generated files is the last step of a publish and
     * the least important: a failure there is reported and the publish,
     * already committed, stands.
     */
    public function test_a_failure_regenerating_the_generated_files_is_reported_and_the_publish_stands(): void
    {
        Exceptions::fake();
        $this->mountOnADomain();
        $this->breakTheGeneratedStore();

        $outcome = $this->publisher()->publishUpload($this->fresh(), $this->tree('reported'));

        $this->assertTrue($outcome->published);
        $this->assertNotNull($this->fresh()->published_manifest_id);
        Exceptions::assertReported(\InvalidArgumentException::class);
    }

    /**
     * Unpublishing a version whose project was deleted meanwhile has no
     * project to regenerate files for, so it does not try: the broken store
     * below would have reported the attempt.
     */
    public function test_unpublishing_a_version_of_a_deleted_project_regenerates_nothing(): void
    {
        $this->publisher()->publishUpload($this->fresh(), $this->tree('live'));
        $this->mountOnADomain();

        Exceptions::fake();
        $this->breakTheGeneratedStore();
        $version = $this->fresh();
        $this->project->delete();

        $this->assertTrue($this->publisher()->unpublish($version, 'test.withdrawn', 'withdrawn'));

        $this->assertFalse((bool) DB::table('project_versions')->where('id', $this->version->id)->value('published'));
        Exceptions::assertNothingReported();
    }

    private function publisher(): Publisher
    {
        return app(Publisher::class);
    }

    private function fresh(): ProjectVersion
    {
        return ProjectVersion::query()->whereKey($this->version->id)->firstOrFail();
    }

    private function tree(string $marker): string
    {
        return (new ArchiveWriter)
            ->add('html/index.html', '<p>'.$marker."</p>\n")
            ->toTarGz($this->fixtures.'/tree-'.$marker.'.tar.gz');
    }

    private function auditCount(string $action): int
    {
        return DB::table('audit_events')
            ->where('action', $action)
            ->where('subject_id', $this->version->id)
            ->count();
    }

    /** The project at the root of a verified host, so it has files to generate. */
    private function mountOnADomain(): void
    {
        $domainId = Uuid::v7();

        DB::table('domains')->insert([
            'id' => $domainId,
            'organisation_id' => $this->organisation->id,
            'host' => 'boundary-'.bin2hex(random_bytes(3)).'.example.test',
            'kind' => 'custom',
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

    /** Generated files written to a disk that is not configured, so every write throws. */
    private function breakTheGeneratedStore(): void
    {
        $this->app->instance(GeneratedArtifacts::class, new GeneratedArtifacts(
            new GeneratedStore('a-disk-nobody-configured'),
            app(ManifestReader::class),
            app(ReaderGate::class),
        ));
    }
}
