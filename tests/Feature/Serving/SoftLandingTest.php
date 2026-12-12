<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Serving;

use App\Artifacts\Publisher;
use App\Auth\OrganisationContext;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Serving\ArtifactHandoff;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\ArchiveWriter;
use Tests\TestCase;

/**
 * 🛑 §8.8.6's soft landing, served (Phase 43, RM-44 B-21).
 *
 * > "The previous manifest stays resolvable for 5 minutes after a flip, so a
 * > page loaded before the flip can still fetch its relative assets."
 *
 * The window was recorded on every publish since Phase 08 and never read:
 * every publish that renamed a hashed asset 404'd it for each reader who had
 * the page open. The test is the reader's sequence: load, flip, fetch.
 */
final class SoftLandingTest extends TestCase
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

        $this->fixtures = sys_get_temp_dir().'/docup-softlanding-'.getmypid();

        if (! is_dir($this->fixtures)) {
            mkdir($this->fixtures, 0o755, true);
        }

        $this->context = app(OrganisationContext::class);
        $this->context->spanAllOrganisations();

        $slug = 'sl-'.bin2hex(random_bytes(3));
        $this->host = $slug.'.'.$this->docsApex();

        $this->organisation = Organisation::query()->create([
            'name' => 'Soft Landing Co',
            'slug' => 'softlanding-'.bin2hex(random_bytes(4)),
        ]);

        $this->context->for($this->organisation->id);

        $this->project = Project::query()->create([
            'slug' => $slug,
            'name' => 'Soft Landing',
            'visibility' => 'public',
        ]);

        $this->version = new ProjectVersion;
        $this->version->forceFill([
            'organisation_id' => $this->organisation->id,
            'project_id' => $this->project->id,
            'slug' => 'latest',
            'kind' => 'channel',
            'language' => 'en',
            'visibility' => 'public',
        ])->save();

        $this->project->forceFill(['default_version_id' => $this->version->id])->save();

        $this->mount($slug);
    }

    protected function tearDown(): void
    {
        $this->context->forget();

        foreach ((array) glob($this->fixtures.'/*') as $file) {
            if (is_string($file)) {
                @unlink($file);
            }
        }

        parent::tearDown();
    }

    public function test_an_asset_of_the_previous_build_is_served_inside_the_window(): void
    {
        $this->publish(['html/index.html' => '<script src="assets/app.1111.js"></script>', 'html/assets/app.1111.js' => 'old();']);
        $old = $this->getExactly("http://{$this->host}/en/latest/assets/app.1111.js");
        $old->assertOk();
        $oldKey = (string) $old->headers->get('X-Accel-Redirect');

        // The flip: the new build renamed the asset.
        $this->publish(['html/index.html' => '<script src="assets/app.2222.js"></script>', 'html/assets/app.2222.js' => 'new();']);

        $landed = $this->getExactly("http://{$this->host}/en/latest/assets/app.1111.js");

        $landed->assertOk();
        $this->assertSame($oldKey, (string) $landed->headers->get('X-Accel-Redirect'), 'the previous build\'s object');
        $this->assertStringStartsWith(ArtifactHandoff::INTERNAL_PREFIX.'/', $oldKey);
        $this->assertStringContainsString('no-store', (string) $landed->headers->get('Cache-Control'), 'never outlives the window in a cache');

        // The new build's own asset is served normally, and cacheably.
        $current = $this->getExactly("http://{$this->host}/en/latest/assets/app.2222.js");
        $current->assertOk();
        $this->assertStringNotContainsString('no-store', (string) $current->headers->get('Cache-Control'));
    }

    public function test_the_new_build_wins_where_both_have_the_path(): void
    {
        $this->publish(['html/index.html' => 'v1', 'html/assets/site.css' => 'old']);
        $before = (string) $this->getExactly("http://{$this->host}/en/latest/assets/site.css")->headers->get('X-Accel-Redirect');

        $this->publish(['html/index.html' => 'v2', 'html/assets/site.css' => 'new']);
        $after = $this->getExactly("http://{$this->host}/en/latest/assets/site.css");

        $after->assertOk();
        $this->assertNotSame($before, (string) $after->headers->get('X-Accel-Redirect'), 'a hit never consults the old build');
    }

    public function test_the_window_closes(): void
    {
        $this->publish(['html/index.html' => 'v1', 'html/assets/app.1111.js' => 'old();']);
        $this->publish(['html/index.html' => 'v2', 'html/assets/app.2222.js' => 'new();']);

        $this->travel(6)->minutes();
        Cache::flush();

        $this->getExactly("http://{$this->host}/en/latest/assets/app.1111.js")->assertNotFound();
    }

    public function test_a_first_publish_has_nothing_to_land_on(): void
    {
        $this->publish(['html/index.html' => 'v1']);

        $this->getExactly("http://{$this->host}/en/latest/assets/app.1111.js")->assertNotFound();
    }

    /**
     * @param  array<string, string>  $files
     */
    private function publish(array $files): void
    {
        $writer = new ArchiveWriter;

        foreach ($files as $path => $content) {
            $writer->add($path, $content);
        }

        $archive = $writer->toTarGz($this->fixtures.'/tree-'.bin2hex(random_bytes(3)).'.tar.gz');

        $this->context->for($this->organisation->id);

        // The publisher compares-and-swaps against the pointer it is handed,
        // so a stale model would lose to its own previous publish (§8.8.4).
        $this->version->refresh();
        app(Publisher::class)->publishUpload($this->version, $archive);
        $this->context->forget();

        // Manifests and the routing snapshot are cached forever (§10.4).
        Cache::flush();
    }

    private function mount(string $slug): void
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

        $this->context->forget();
    }

    /**
     * Through the kernel directly, as DocumentServingTest explains: the test
     * client's helpers rewrite raw paths, and the serving path is about them.
     *
     * @return TestResponse<Response>
     */
    private function getExactly(string $url): TestResponse
    {
        return TestResponse::fromBaseResponse($this->app->handle(Request::create($url, 'GET')));
    }

    private function docsApex(): string
    {
        $apex = config('docup.origins.docs');

        return is_string($apex) && $apex !== '' ? $apex : 'docup-docs.test';
    }
}
