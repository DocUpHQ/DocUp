<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\OpenApi;

use App\Auth\OrganisationContext;
use App\Projects\ApiReferenceSettings;
use App\Serving\DocumentationPolicy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\CommitsSearchDocuments;
use Tests\Support\SearchFixture;
use Tests\TestCase;

/**
 * §8.23.4 and §8.23.5 on the reader's side, through real requests with no
 * tenant context: the page's own Content-Security-Policy, the stable loader,
 * and a renderer change that reaches the next page load with no rebuild.
 */
final class ReferenceServingTest extends TestCase
{
    use CommitsSearchDocuments;

    private OrganisationContext $context;

    private SearchFixture $fixture;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('artifacts');
        Cache::flush();

        $this->context = app(OrganisationContext::class);
        $this->fixture = $this->searchFixture('serving');

        $version = $this->fixture->version('v1');
        $this->fixture->publish($version, [
            'html/index.html' => '<!doctype html><html><head><title>Guide</title></head><body><p>Guide</p></body></html>',
            'openapi/petstore.json' => (string) file_get_contents(dirname(__DIR__, 2).'/Fixtures/openapi/swagger-2.0.json'),
        ]);
        $this->fixture->channels(default: $version, stable: $version, latest: $version);
    }

    protected function tearDown(): void
    {
        $this->cleanUpCommittedSearchData();

        parent::tearDown();
    }

    /** 🛑 §8.23.5: "The page is served with its own Content-Security-Policy, not §8.14.15's permissive documentation default". */
    public function test_a_reference_page_carries_its_own_policy_and_a_guide_page_does_not(): void
    {
        $page = $this->read('/en/v1/openapi/petstore/');
        $page->assertOk();

        $policy = (string) $page->headers->get(DocumentationPolicy::HEADER);

        $this->assertStringContainsString("default-src 'self'", $policy);
        $this->assertStringContainsString("script-src 'self'", $policy);
        $this->assertStringContainsString("connect-src 'self'", $policy);
        $this->assertStringContainsString("object-src 'none'", $policy);
        $this->assertStringContainsString("base-uri 'none'", $policy);
        $this->assertStringContainsString('frame-ancestors ', $policy);
        $this->assertStringNotContainsString(DocumentationPolicy::FORBIDDEN_DIRECTIVE, $policy);
        $this->assertStringNotContainsString('unsafe-eval', $policy);

        $guide = (string) $this->read('/en/v1/')->headers->get(DocumentationPolicy::HEADER);
        $this->assertStringNotContainsString('default-src', $guide, 'the documentation default is untouched (§8.14.15)');

        // The bundle beside it is served, authorised, as the page is (§8.23.11).
        $this->read('/en/v1/openapi/petstore/openapi.json')->assertOk();

        /*
         * Authorised is the claim, so a private version too: the bundle is
         * refused an anonymous reader as the page is. Only a public project
         * was ever asked about (RM-770, B59-10).
         */
        DB::table('project_versions')->where('project_id', $this->fixture->project->id)->update(['visibility' => 'members']);
        Cache::flush();

        $this->read('/en/v1/openapi/petstore/openapi.json')->assertNotFound();
        $this->read('/en/v1/openapi/petstore/')->assertNotFound();
    }

    /**
     * §8.23.5: renderers "served content-addressed under `/_/openapi/`". Only
     * a file the release's manifest lists is served, and it may be cached
     * for ever, because a new release's file has a new name.
     */
    public function test_a_listed_renderer_file_is_served_immutable_and_nothing_else_is(): void
    {
        $directory = sys_get_temp_dir().'/docup-renderers-'.bin2hex(random_bytes(4));
        mkdir($directory.'/redoc', 0o755, true);
        file_put_contents($directory.'/redoc/0123456789abcdef0123.js', 'export function init() {}');
        file_put_contents($directory.'/redoc/fedcba9876543210fedc.js', 'unlisted');
        file_put_contents($directory.'/renderers.json', (string) json_encode([
            'redoc' => ['version' => '3.3.0', 'script' => '0123456789abcdef0123.js', 'style' => null],
        ]));
        config(['artifacts.openapi.renderers_directory' => $directory]);

        try {
            $listed = $this->read('/_/openapi/redoc/0123456789abcdef0123.js');
            $listed->assertOk();
            $this->assertStringStartsWith('text/javascript', (string) $listed->headers->get('Content-Type'));
            $this->assertStringContainsString('immutable', (string) $listed->headers->get('Cache-Control'));
            $this->assertStringContainsString('public', (string) $listed->headers->get('Cache-Control'));

            $this->read('/_/openapi/redoc/fedcba9876543210fedc.js')->assertNotFound();
            $this->read('/_/openapi/swagger_ui/0123456789abcdef0123.js')->assertNotFound();

            $payload = $this->payloadFor('/en/v1/openapi/petstore/');
            $this->assertSame('/_/openapi/redoc/0123456789abcdef0123.js', $payload['openapi']['renderers']['redoc']['script'] ?? null);
        } finally {
            foreach (glob($directory.'/redoc/*') ?: [] as $file) {
                @unlink($file);
            }
            @unlink($directory.'/renderers.json');
            @rmdir($directory.'/redoc');
            @rmdir($directory);
        }
    }

    public function test_the_loader_is_served_at_its_stable_path(): void
    {
        $loader = $this->read('/_/openapi/loader.js');

        $loader->assertOk();
        $this->assertStringStartsWith('text/javascript', (string) $loader->headers->get('Content-Type'));
        $this->assertSame('nosniff', $loader->headers->get('X-Content-Type-Options'));
        $this->assertStringContainsString('export async function boot()', (string) $loader->getContent());

        $this->read('/_/openapi/redoc/0123456789abcdef0123.js')->assertNotFound();
    }

    /**
     * 🛑 §8.23.4: the renderer "is server-side state … and changing it, like
     * rebranding, needs no rebuild (G5)". The same build, the next payload.
     */
    public function test_changing_the_renderer_changes_the_next_payload_with_no_rebuild(): void
    {
        $before = $this->payloadFor('/en/v1/openapi/petstore/');
        $this->assertSame('redoc', $before['openapi']['references']['petstore']['renderer'] ?? null);

        $this->context->for($this->fixture->project->organisation_id);
        app(ApiReferenceSettings::class)->setDefault($this->fixture->project, 'swagger_ui', null);

        $after = $this->payloadFor('/en/v1/openapi/petstore/');
        $this->assertSame('swagger_ui', $after['openapi']['references']['petstore']['renderer'] ?? null);
        $this->assertSame($before['build'], $after['build'], 'the same build');
        $this->assertSame([], $after['openapi']['references']['petstore']['try_it_out_origins']);
    }

    /**
     * 🛑 The serving path is the only place a non-default documentation
     * policy is built: a second caller would be a second judgement of what a
     * reference page is, and the default (§8.14.15) is what every other page
     * must keep.
     */
    public function test_only_the_serving_path_builds_the_reference_policy(): void
    {
        $callers = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(base_path('app'), \FilesystemIterator::SKIP_DOTS));

        foreach ($files as $file) {
            if ($file instanceof \SplFileInfo && $file->getExtension() === 'php' && str_contains((string) file_get_contents($file->getPathname()), 'forApiReference(')) {
                $callers[] = str_replace('\\', '/', substr($file->getPathname(), strlen(base_path()) + 1));
            }
        }

        sort($callers);

        $this->assertSame(['app/Http/Controllers/Serving/DocumentController.php', 'app/Serving/DocumentationPolicy.php'], $callers);
    }

    /** @return array<string, mixed> */
    private function payloadFor(string $path): array
    {
        $response = $this->read('/_/addons', ['path' => $path]);
        $response->assertOk();

        $payload = json_decode((string) $response->getContent(), true);
        $this->assertIsArray($payload);

        /** @var array<string, mixed> */
        return $payload;
    }

    /**
     * @param  array<string, string>  $parameters
     * @return TestResponse<Response>
     */
    private function read(string $path, array $parameters = []): TestResponse
    {
        $this->context->forget();

        $request = Request::create('https://'.$this->fixture->host.$path, 'GET', $parameters, [], [], ['REMOTE_ADDR' => '127.0.0.1']);

        return TestResponse::fromBaseResponse($this->app->handle($request));
    }
}
