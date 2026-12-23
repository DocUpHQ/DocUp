<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Edge;

use App\Auth\OrganisationContext;
use App\Search\Indexer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\AbuseCorpus;
use Tests\Support\CommitsSearchDocuments;
use Tests\TestCase;

/**
 * 🛑 §9.3.4: "Wildcard CORS MUST NOT be emitted on documentation or
 * documentation APIs" (D1-11).
 *
 * Once there was no `config/cors.php`, so Laravel's default applied:
 * `Access-Control-Allow-Origin: *` on `api/*`, the documentation search API
 * included. And §8.14.17's two rules for documentation hosts held only
 * because nothing happened to emit those headers; no test pinned either.
 */
final class CorsTest extends TestCase
{
    use CommitsSearchDocuments;

    /** The search fixture commits its rows, so they are removed here, pass or fail. */
    protected function tearDown(): void
    {
        $this->cleanUpCommittedSearchData();

        parent::tearDown();
    }

    private const string FOREIGN = 'https://evil.example';

    /** 🛑 `header-007`: a preflight from another site is answered without an allowance. */
    public function test_a_preflight_to_the_api_is_not_allowed_from_another_origin(): void
    {
        $preflight = $this->call('OPTIONS', '/api/v3/projects', server: [
            'HTTP_ORIGIN' => self::FOREIGN,
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET',
            'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'authorization',
        ]);

        $this->assertSame(AbuseCorpus::expect('header-007'), $this->allowance($preflight));
        $this->assertNull($preflight->headers->get('Access-Control-Allow-Headers'));
        $this->assertNull($preflight->headers->get('Access-Control-Allow-Methods'));
    }

    /** The token API and the documentation search API answer with no allowance either. */
    public function test_the_api_and_the_search_api_carry_no_allowance(): void
    {
        foreach (['/api/v3/projects', '/api/v3/projects/anything/search?q=install'] as $path) {
            $response = $this->call('GET', $path, server: ['HTTP_ORIGIN' => self::FOREIGN]);

            $this->assertSame('none', $this->allowance($response), '🛑 §9.3.4: '.$path.' allowed another origin');
        }
    }

    /**
     * §8.14.17 on a documentation host: no allowance, and never
     * `Clear-Site-Data`, whose scope on a shared registrable domain spans
     * tenants (§8.1.4).
     */
    public function test_a_documentation_host_carries_no_allowance_and_no_clear_site_data(): void
    {
        $apex = config('docup.origins.docs');
        $apex = is_string($apex) && $apex !== '' ? $apex : 'docup-docs.test';

        foreach (['/', '/en/latest/', '/_/addons?path=/en/latest/', '/_/search?q=install'] as $path) {
            $response = $this->call('GET', 'https://acme.'.$apex.$path, server: ['HTTP_ORIGIN' => self::FOREIGN]);

            $this->assertSame('none', $this->allowance($response), '🛑 §9.3.4: '.$path.' allowed another origin');
            $this->assertNull($response->headers->get('Clear-Site-Data'), '🛑 §8.14.17: '.$path);
        }
    }

    /**
     * 🛑 §9.3.4 on pages that are really served: a public project's page,
     * its add-ons payload and its search answer, each 200, and none allows a
     * foreign origin. The test above only met a host with no project behind
     * it, so it saw refusals and nothing else (RM-766, B57-3).
     */
    public function test_a_served_documentation_page_carries_no_allowance(): void
    {
        Storage::fake('artifacts');
        Cache::flush();

        $fixture = $this->searchFixture('cors');
        $version = $fixture->version('v1');
        $fixture->publish($version, [
            'html/index.html' => '<!DOCTYPE html><html><head><title>T</title></head><body><main><h1 id="i">Install</h1><p>install it</p></main></body></html>',
        ]);
        $fixture->channels(default: $version, stable: $version, latest: $version);
        app(Indexer::class)->indexProject($fixture->project);

        // §8.9.4: a documentation request carries no tenant context of its own.
        app(OrganisationContext::class)->forget();

        foreach (['/en/v1/', '/_/addons?path=/en/v1/', '/_/search?q=install'] as $path) {
            // Built exactly: the test client's call() trims a trailing slash, which is a 302 of its own.
            $response = TestResponse::fromBaseResponse($this->app->handle(
                Request::create('https://'.$fixture->host.$path, 'GET', server: ['HTTP_ORIGIN' => self::FOREIGN, 'REMOTE_ADDR' => '127.0.0.1']),
            ));

            $this->assertSame(200, $response->getStatusCode(), 'the premise: '.$path.' is served');
            $this->assertSame('none', $this->allowance($response), '🛑 §9.3.4: '.$path.' allowed another origin');
        }
    }

    /**
     * The allowance a response grants, or `none`.
     *
     * @param  TestResponse<Response>  $response
     */
    private function allowance(TestResponse $response): string
    {
        $origin = $response->headers->get('Access-Control-Allow-Origin');

        return $origin === null ? 'none' : $origin;
    }
}
