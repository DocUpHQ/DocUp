<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Serving;

use App\Artifacts\ArtifactIngestor;
use App\Artifacts\Publisher;
use App\Auth\OrganisationContext;
use App\Models\Build;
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
 * 🛑 §8.11.5's build-supplied link, end to end in the application (Phase 43,
 * RM-49 B-60; ADR 0014).
 *
 * > "The 404 chain MUST be: … the matched mount's `404.html` → the primary
 * > mount's → the default version's → the branded built-in."
 *
 * And the trap ADR 0003 measured: a root-absolute `404.html` is skipped at a
 * prefix. Both halves were specified since Phase 17 and neither had a caller:
 * the ingestor recorded nothing, and every miss got DocUp's page. The edge's
 * half — that the handed-off page keeps its 404 — is deploy/verify-edge.sh's,
 * on both drivers, because only a real edge can show it.
 */
final class BuildNotFoundPageTest extends TestCase
{
    use DatabaseTransactions;

    private const MARKER = 'PROJECT-OWN-404';

    /** Inline style only: nothing that depends on where the page is served. */
    private const RELATIVE_PAGE = '<!doctype html><html><head><style>p{color:red}</style></head><body><p>'.self::MARKER.'</p></body></html>';

    /** What MkDocs Material emits: a stylesheet by a root-absolute path. */
    private const ROOT_ABSOLUTE_PAGE = '<!doctype html><html><head><link rel="stylesheet" href="/assets/main.css"></head><body><p>'.self::MARKER.'</p></body></html>';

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

        $this->fixtures = sys_get_temp_dir().'/docup-notfound-'.getmypid();

        if (! is_dir($this->fixtures)) {
            mkdir($this->fixtures, 0o755, true);
        }

        $this->context = app(OrganisationContext::class);
        $this->context->spanAllOrganisations();

        $slug = 'nf-'.bin2hex(random_bytes(3));
        $this->host = $slug.'.'.$this->docsApex();

        $this->organisation = Organisation::query()->create([
            'name' => 'Not Found Co',
            'slug' => 'notfound-'.bin2hex(random_bytes(4)),
        ]);

        $this->context->for($this->organisation->id);

        $this->project = Project::query()->create([
            'slug' => $slug,
            'name' => 'Lost and Found',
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

    public function test_a_missing_page_is_the_builds_own_404_with_status_404(): void
    {
        $this->publish(self::RELATIVE_PAGE);

        $response = $this->getExactly("http://{$this->host}/en/latest/no-such-page/");

        $response->assertStatus(404);
        $handoff = (string) $response->headers->get('X-Accel-Redirect');
        $this->assertStringStartsWith(ArtifactHandoff::INTERNAL_PREFIX.'/', $handoff, 'the bytes cross the edge, never PHP (§4.3/2)');
        $this->assertStringEndsWith('/'.ArtifactIngestor::NOTFOUND_PAGE, $handoff);
        $this->assertStringStartsWith('text/html', (string) $response->headers->get('Content-Type'));
        $this->assertSame('', (string) $response->getContent(), 'PHP read none of it');
    }

    public function test_the_ingestor_records_what_the_page_references(): void
    {
        $this->publish(self::ROOT_ABSOLUTE_PAGE);
        $this->assertTrue($this->latestBuild()->notfound_root_absolute);

        $this->publish(self::RELATIVE_PAGE);
        $this->assertFalse($this->latestBuild()->notfound_root_absolute);

        $this->publish(null);
        $this->assertNull($this->latestBuild()->notfound_root_absolute, 'no page, no answer');
    }

    public function test_a_root_absolute_page_is_served_at_the_origin_root(): void
    {
        $this->publish(self::ROOT_ABSOLUTE_PAGE);

        $response = $this->getExactly("http://{$this->host}/en/latest/gone.html");

        $response->assertStatus(404);
        $this->assertNotNull($response->headers->get('X-Accel-Redirect'), 'at the root its references resolve where they were written to');
    }

    /**
     * 🛑 ADR 0003's trap: at `/docs/`, `/assets/main.css` is somebody else's
     * file, and the reader would get a stylesheet-less page.
     */
    public function test_a_root_absolute_page_is_skipped_under_a_path_prefix(): void
    {
        $this->prefix('docs');
        $this->publish(self::ROOT_ABSOLUTE_PAGE);

        $response = $this->getExactly("http://{$this->host}/docs/en/latest/gone.html");

        $response->assertStatus(404);
        $this->assertNull($response->headers->get('X-Accel-Redirect'), '🛑 §8.11.5: skipped at a prefix');
        $this->assertStringContainsString('<html lang="en">', (string) $response->getContent(), 'DocUp\'s own page instead');
    }

    public function test_a_page_with_no_root_absolute_reference_is_served_under_a_prefix(): void
    {
        $this->prefix('docs');
        $this->publish(self::RELATIVE_PAGE);

        $response = $this->getExactly("http://{$this->host}/docs/en/latest/gone.html");

        $response->assertStatus(404);
        $this->assertStringEndsWith('/'.ArtifactIngestor::NOTFOUND_PAGE, (string) $response->headers->get('X-Accel-Redirect'));
    }

    public function test_without_a_page_the_built_in_answers(): void
    {
        $this->publish(null);

        $response = $this->getExactly("http://{$this->host}/en/latest/gone.html");

        $response->assertStatus(404);
        $this->assertNull($response->headers->get('X-Accel-Redirect'));
        $this->assertStringContainsString('<html lang="en">', (string) $response->getContent());
    }

    /**
     * nginx serves an `X-Accel-Redirect` target with that location's status,
     * so its driver names the location that keeps the 404 (ADR 0014).
     */
    public function test_the_nginx_driver_hands_off_through_the_not_found_location(): void
    {
        config(['docup.edge.driver' => 'nginx-accel']);
        $this->app->forgetInstance(ArtifactHandoff::class);

        $this->publish(self::RELATIVE_PAGE);

        $response = $this->getExactly("http://{$this->host}/en/latest/gone.html");

        $response->assertStatus(404);
        $this->assertStringStartsWith(ArtifactHandoff::NOTFOUND_PREFIX.'/', (string) $response->headers->get('X-Accel-Redirect'));
    }

    /**
     * 🛑 Inside a scope whose existence is private the miss is concealed
     * (S2-08), and a project's own page would name the project.
     */
    public function test_a_private_version_never_serves_its_own_page(): void
    {
        $this->version->forceFill(['visibility' => 'members'])->save();
        $this->publish(self::RELATIVE_PAGE);

        $response = $this->getExactly("http://{$this->host}/en/latest/gone.html");

        $this->assertNotSame(200, $response->getStatusCode());
        $this->assertNull($response->headers->get('X-Accel-Redirect'));
        $this->assertStringNotContainsString(self::MARKER, (string) $response->getContent());
    }

    /**
     * Publish a tree, with `html/404.html` when one is given.
     */
    private function publish(?string $notFoundPage): void
    {
        $writer = (new ArchiveWriter)
            ->add('html/index.html', "<!doctype html><html><head></head><body>home</body></html>\n");

        if ($notFoundPage !== null) {
            $writer->add(ArtifactIngestor::NOTFOUND_PAGE, $notFoundPage);
        }

        $archive = $writer->toTarGz($this->fixtures.'/tree-'.bin2hex(random_bytes(3)).'.tar.gz');

        $this->context->for($this->organisation->id);
        app(Publisher::class)->publishUpload($this->version, $archive);
        $this->context->forget();

        // Manifests and the routing snapshot are cached forever (§10.4).
        Cache::flush();
    }

    private function latestBuild(): Build
    {
        return $this->context->acrossAllOrganisations(
            fn (): Build => Build::withoutGlobalScopes()
                ->where('project_version_id', $this->version->id)
                ->orderByDesc('id')
                ->firstOrFail(),
        );
    }

    private function prefix(string $prefix): void
    {
        DB::table('domain_mounts')->where('project_id', $this->project->id)->update(['path_prefix' => $prefix]);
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
