<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\OpenApi;

use App\Addons\ChromeReingest;
use App\Artifacts\ChromeInjector;
use App\Artifacts\Publisher;
use App\Artifacts\PublishOutcome;
use App\Auth\OrganisationContext;
use App\Models\ApiReference;
use App\Models\Build;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ArchiveWriter;
use Tests\TestCase;

/**
 * §10.10's `api_references`, written as a build is recorded, and §8.23.2's
 * ingest report, which reaches an upload's caller in its result.
 *
 * > "`api_references` — one row per reference in a build: name, OpenAPI
 * > version, title, operation count, and the bundled document's digest and
 * > size. Written at ingest and immutable with its build."
 */
final class OpenApiPublishTest extends TestCase
{
    use DatabaseTransactions;

    private OrganisationContext $context;

    private Organisation $organisation;

    private ProjectVersion $version;

    private string $fixtures;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('artifacts');

        $this->fixtures = sys_get_temp_dir().'/docup-openapi-publish-'.getmypid();

        if (! is_dir($this->fixtures)) {
            mkdir($this->fixtures, 0o755, true);
        }

        $this->context = app(OrganisationContext::class);
        $this->context->spanAllOrganisations();

        $this->organisation = Organisation::query()->create([
            'name' => 'OpenAPI Co',
            'slug' => 'openapi-'.bin2hex(random_bytes(4)),
        ]);

        $this->context->for($this->organisation->id);

        $project = Project::query()->create([
            'slug' => 'openapi-'.bin2hex(random_bytes(3)),
            'name' => 'OpenAPI Demo',
            'visibility' => 'public',
        ]);

        $this->version = new ProjectVersion;
        $this->version->forceFill([
            'organisation_id' => $this->organisation->id,
            'project_id' => $project->id,
            'slug' => 'latest',
            'kind' => 'channel',
            'language' => 'en',
            'visibility' => 'public',
        ])->save();

        $project->forceFill(['default_version_id' => $this->version->id])->save();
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

    public function test_a_published_upload_records_one_row_per_reference(): void
    {
        $outcome = $this->publish([
            'openapi/petstore.yaml' => self::fixture('petstore/petstore.yaml'),
            'openapi/paths/pets.yaml' => self::fixture('petstore/paths/pets.yaml'),
            'openapi/schemas/pet.yaml' => self::fixture('petstore/schemas/pet.yaml'),
            'openapi/legacy.json' => self::fixture('swagger-2.0.json'),
        ]);

        $this->assertTrue($outcome->published);
        $this->assertInstanceOf(Build::class, $outcome->build);

        $rows = ApiReference::withoutGlobalScopes()->where('build_id', $outcome->build->id)->orderBy('name')->get();

        $this->assertSame(['legacy', 'petstore'], $rows->pluck('name')->all());

        $petstore = $rows[1];
        $this->assertSame($this->organisation->id, $petstore->organisation_id, 'tenancy key (§8.2.1)');
        $this->assertSame('3.1.0', $petstore->openapi_version);
        $this->assertSame('Petstore', $petstore->title);
        $this->assertSame(3, $petstore->operation_count);
        $this->assertNull($petstore->advisory_findings);

        $stored = (string) Storage::disk('artifacts')->get('builds/'.Uuid::toText($outcome->build->id).'/html/openapi/petstore/openapi.json');
        $this->assertSame(hash('sha256', $stored), $petstore->bundle_sha256);
        $this->assertSame(strlen($stored), $petstore->bundle_bytes);

        $this->assertSame(
            ['html', 'manifest', 'openapi'],
            DB::table('build_outputs')->where('build_id', $outcome->build->id)->orderBy('format')->pluck('format')->all(),
            'build_outputs.format accepts openapi',
        );
    }

    /** §8.23.2: an upload has no build log, so its findings come back in its result. */
    public function test_the_upload_result_reports_each_reference_and_its_findings(): void
    {
        $outcome = $this->publish([
            'openapi/api.yaml' => "openapi: 3.1.0\ninfo: {title: Invalid, version: '1'}\npaths:\n  /a:\n    get:\n      responses: nope\n",
        ]);

        $references = $outcome->toArray()['api_references'];

        $this->assertIsArray($references);
        $this->assertCount(1, $references);
        $this->assertSame('api', $references[0]['name']);
        $this->assertSame('3.1.0', $references[0]['openapi_version']);
        $this->assertNotSame([], $references[0]['advisory_findings']);
    }

    /**
     * 🛑 §8.23.3 reserves `html/openapi/`, and the chrome re-ingest (§8.15.4)
     * republishes a build from its own stored bytes. It must leave out what
     * DocUp wrote there and let the ingest write it again, or every version
     * with a reference could never be re-injected.
     */
    public function test_the_chrome_reingest_republishes_a_build_with_references(): void
    {
        $outcome = $this->publish([
            'html/index.html' => '<!doctype html><html><head></head><body><p>Home</p></body></html>',
            'openapi/api.json' => self::fixture('swagger-2.0.json'),
        ]);
        $this->assertInstanceOf(Build::class, $outcome->build);

        DB::table('builds')->where('id', $outcome->build->id)->update(['injector_version' => ChromeInjector::VERSION - 1]);

        $newBuildId = app(ChromeReingest::class)->reingest($this->version, $this->fixtures);

        $this->assertIsString($newBuildId);
        $this->assertNotSame(Uuid::toText($outcome->build->id), $newBuildId);
        $this->assertSame(
            ['api'],
            ApiReference::withoutGlobalScopes()->where('build_id', Uuid::toBytes($newBuildId))->pluck('name')->all(),
            'the reference is ingested again from its source',
        );
    }

    /** §8.23.10: the reference composes into the version's navigation like any generator's fragment. */
    public function test_the_reference_appears_in_the_published_navigation(): void
    {
        $outcome = $this->publish([
            'openapi/petstore.yaml' => self::fixture('petstore/petstore.yaml'),
            'openapi/paths/pets.yaml' => self::fixture('petstore/paths/pets.yaml'),
            'openapi/schemas/pet.yaml' => self::fixture('petstore/schemas/pet.yaml'),
        ]);

        $nav = (string) json_encode($outcome->manifest?->nav_json, JSON_UNESCAPED_SLASHES);

        $this->assertStringContainsString('"label":"Petstore"', $nav);
        $this->assertStringContainsString('openapi/petstore/#op/listPets', $nav);
        $this->assertStringContainsString('"label":"List all pets"', $nav);
    }

    /** A root page DocUp wrote is written again by a re-ingest, never copied as the artifact's own. */
    public function test_a_generated_root_page_is_regenerated_by_the_chrome_reingest(): void
    {
        $outcome = $this->publish(['openapi/api.json' => self::fixture('swagger-2.0.json')]);
        $this->assertInstanceOf(Build::class, $outcome->build);
        $this->assertTrue($outcome->build->refresh()->openapi_index_generated);

        DB::table('builds')->where('id', $outcome->build->id)->update(['injector_version' => ChromeInjector::VERSION - 1]);

        $newBuildId = app(ChromeReingest::class)->reingest($this->version, $this->fixtures);

        $this->assertIsString($newBuildId);
        $this->assertTrue(
            (bool) DB::table('builds')->where('id', Uuid::toBytes($newBuildId))->value('openapi_index_generated'),
            'still DocUp\'s own page after the re-ingest',
        );
    }

    /** @param  array<string, string>  $files */
    private function publish(array $files): PublishOutcome
    {
        $writer = new ArchiveWriter;

        foreach ($files as $path => $contents) {
            $writer->add($path, $contents);
        }

        $archive = $writer->toTarGz($this->fixtures.'/tree-'.bin2hex(random_bytes(3)).'.tar.gz');

        $this->context->for($this->organisation->id);

        /** @var Publisher $publisher */
        $publisher = app(Publisher::class);
        $outcome = $publisher->publishUpload($this->version, $archive);
        $this->version->refresh();

        return $outcome;
    }

    private static function fixture(string $name): string
    {
        return (string) file_get_contents(dirname(__DIR__, 2).'/Fixtures/openapi/'.$name);
    }
}
