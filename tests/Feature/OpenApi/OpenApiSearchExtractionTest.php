<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\OpenApi;

use App\Auth\OrganisationContext;
use App\Search\Indexer;
use App\Search\SearchContract;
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
 * §8.23.9: "Ingest MUST emit one search document per operation … and one
 * per tag description. Each is keyed to the build and the page's path, with
 * the operation's address as its anchor (§8.16.5), and extracted from the
 * bundled document, because a rendered reference holds no text until a
 * script runs."
 *
 * Through the reader's own `/_/search`, so a hit is proven to land where the
 * reader's browser will go: the reference page, at the operation's address.
 */
final class OpenApiSearchExtractionTest extends TestCase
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
        $this->fixture = $this->searchFixture('openapi');
    }

    protected function tearDown(): void
    {
        $this->cleanUpCommittedSearchData();

        parent::tearDown();
    }

    public function test_an_operation_summary_finds_the_operation_at_its_address(): void
    {
        $version = $this->fixture->version('v1');
        $this->fixture->publish($version, self::petstore());
        $this->fixture->channels(default: $version, stable: $version, latest: $version);

        app(Indexer::class)->indexProject($this->fixture->project);

        // Without "for" and "a", which MySQL's full-text index drops as stopwords.
        $results = $this->resultsOf($this->search('specific pet'));

        $this->assertNotSame([], $results);
        $this->assertSame('/en/v1/openapi/petstore/#op/showPetById', $results[0]['href']);
        $this->assertSame('Info for a specific pet', $results[0]['title']);
    }

    public function test_parameters_operation_ids_and_tag_descriptions_are_searchable(): void
    {
        $version = $this->fixture->version('v1');
        $this->fixture->publish($version, [
            'openapi/shop.yaml' => "openapi: 3.1.0\ninfo: {title: Shop, version: '1'}\n"
                ."tags:\n  - name: orders\n    description: Zanzibarite purchases and their refunds\n"
                ."paths:\n  /orders:\n    post:\n      operationId: placeQuixoticOrder\n      tags: [orders]\n"
                ."      requestBody:\n        content:\n          application/json:\n            schema:\n"
                ."              properties:\n                xylophoneCount: {type: integer}\n      responses: {}\n",
        ]);
        $this->fixture->channels(default: $version, stable: $version, latest: $version);

        app(Indexer::class)->indexProject($this->fixture->project);

        $this->assertSame('/en/v1/openapi/shop/#op/placeQuixoticOrder', $this->resultsOf($this->search('placeQuixoticOrder'))[0]['href'] ?? null);
        $this->assertSame('/en/v1/openapi/shop/#op/placeQuixoticOrder', $this->resultsOf($this->search('xylophoneCount'))[0]['href'] ?? null);
        $this->assertSame('/en/v1/openapi/shop/#tag/orders', $this->resultsOf($this->search('Zanzibarite'))[0]['href'] ?? null);

        $this->assertSame(
            ['openapi'],
            DB::table('search_documents')->where('path', 'openapi/shop/index.html')->distinct()->pluck('extracted_from')->all(),
            'the page itself is left to the reader of the bundle',
        );
    }

    /** @return TestResponse<Response> */
    private function search(string $query): TestResponse
    {
        $this->context->forget();

        $request = Request::create(
            'https://'.$this->fixture->host.SearchContract::PATH,
            'GET',
            [SearchContract::QUERY => $query],
            [],
            [],
            ['REMOTE_ADDR' => '127.0.0.1'],
        );

        return TestResponse::fromBaseResponse($this->app->handle($request));
    }

    /**
     * @param  TestResponse<Response>  $response
     * @return list<array<string, mixed>>
     */
    private function resultsOf(TestResponse $response): array
    {
        $response->assertOk();
        $payload = json_decode((string) $response->getContent(), true);
        $this->assertIsArray($payload);
        $this->assertIsArray($payload['results'] ?? null);

        /** @var list<array<string, mixed>> */
        return $payload['results'];
    }

    /** @return array<string, string> */
    private static function petstore(): array
    {
        $directory = dirname(__DIR__, 2).'/Fixtures/openapi/petstore/';

        return [
            'openapi/petstore.yaml' => (string) file_get_contents($directory.'petstore.yaml'),
            'openapi/paths/pets.yaml' => (string) file_get_contents($directory.'paths/pets.yaml'),
            'openapi/schemas/pet.yaml' => (string) file_get_contents($directory.'schemas/pet.yaml'),
        ];
    }
}
