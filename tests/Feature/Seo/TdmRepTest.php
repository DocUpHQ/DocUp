<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Seo;

use App\Auth\OrganisationContext;
use App\Models\Project;
use App\Projects\AiCrawlerSettings;
use App\Search\Indexer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\CommitsSearchDocuments;
use Tests\Support\SearchFixture;
use Tests\TestCase;

/**
 * §8.24.17: "Refusing training also sends `tdm-reservation: 1` on the
 * project's public responses and publishes `/.well-known/tdmrep.json` (W3C
 * TDMRep) on its canonical mount."
 */
final class TdmRepTest extends TestCase
{
    use CommitsSearchDocuments;

    private SearchFixture $fixture;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('artifacts');
        Cache::flush();

        $this->fixture = $this->searchFixture('tdm');
        $version = $this->fixture->version('v1');
        $this->fixture->publish($version, ['html/index.html' => '<html><body><main><h1 id="home">Home</h1><p>Text.</p></main></body></html>']);
        $this->fixture->channels(default: $version, stable: $version, latest: $version);
        app(Indexer::class)->indexProject($this->fixture->project);
    }

    protected function tearDown(): void
    {
        $this->cleanUpCommittedSearchData();

        parent::tearDown();
    }

    public function test_nothing_is_reserved_until_training_is_refused(): void
    {
        $this->assertNull($this->request('/en/v1/index.html')->headers->get('TDM-Reservation'));
        $this->assertSame(404, $this->request('/.well-known/tdmrep.json')->getStatusCode());
    }

    public function test_refusing_training_reserves_the_pages_and_publishes_the_file(): void
    {
        app(AiCrawlerSettings::class)->set(Project::withoutGlobalScopes()->findOrFail($this->fixture->project->id), ['training' => 'refuse'], null);

        $this->assertSame('1', $this->request('/en/v1/index.html')->headers->get('TDM-Reservation'));
        $this->assertSame('1', $this->request('/_/md/en/v1/index.html')->headers->get('TDM-Reservation'), 'the page\'s Markdown too');

        $file = $this->request('/.well-known/tdmrep.json');
        $file->assertOk();
        $this->assertSame('application/json', $file->headers->get('Content-Type'));
        $this->assertSame([['location' => '/*', 'tdm-reservation' => 1]], json_decode((string) $file->getContent(), true));
    }

    public function test_refusing_only_search_reserves_nothing(): void
    {
        app(AiCrawlerSettings::class)->set(Project::withoutGlobalScopes()->findOrFail($this->fixture->project->id), ['search' => 'refuse', 'user' => 'refuse'], null);

        $this->assertNull($this->request('/en/v1/index.html')->headers->get('TDM-Reservation'));
        $this->assertSame(404, $this->request('/.well-known/tdmrep.json')->getStatusCode());
    }

    /** @return TestResponse<Response> */
    private function request(string $path): TestResponse
    {
        app(OrganisationContext::class)->forget();

        return TestResponse::fromBaseResponse($this->app->handle(Request::create(
            'https://'.$this->fixture->host.$path,
            'GET',
            [],
            [],
            [],
            ['REMOTE_ADDR' => '127.0.0.1'],
        )));
    }
}
