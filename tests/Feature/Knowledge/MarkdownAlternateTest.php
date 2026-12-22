<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Knowledge;

use App\Auth\OrganisationContext;
use App\Redirects\RedirectKind;
use App\Redirects\Redirects;
use App\Search\Indexer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\CommitsSearchDocuments;
use Tests\Support\SearchFixture;
use Tests\Support\SeedsKnowledge;
use Tests\TestCase;

/**
 * 🛑 §8.24.16: "Each indexed page's Markdown is served at `/_/md/<page path>`,
 * authorised exactly as the page, as `text/markdown; charset=utf-8`, and
 * `private, no-store` unless §9.3.2's three-way check makes it public. An
 * indexed page's HTML response carries `Link: <…>; rel="alternate";
 * type="text/markdown"`."
 *
 * Every assertion compares the Markdown's response with the page's own where
 * the two must agree — cache directives, cache tags, refusals — because
 * "exactly as the page" is a relation between two responses, not a property
 * of one.
 */
final class MarkdownAlternateTest extends TestCase
{
    use CommitsSearchDocuments;
    use SeedsKnowledge;

    private SearchFixture $fixture;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('artifacts');
        Cache::flush();

        $this->fixture = $this->searchFixture('md');
        $version = $this->fixture->version('v1');
        $this->fixture->publish($version, [
            'html/index.html' => '<html><body><main><h1 id="home">Home</h1><p>Welcome.</p></main></body></html>',
            'html/guide.html' => '<html><body><main><h1 id="guide">Guide</h1><p>Use <code>pip</code>.</p></main></body></html>',
            'html/topic/index.html' => '<html><body><main><h1 id="topic">Topic</h1><p>A directory page.</p></main></body></html>',
            'html/style.css' => 'body { color: black; }',
        ]);
        $this->fixture->channels(default: $version, stable: $version, latest: $version);

        app(Indexer::class)->indexProject($this->fixture->project);
    }

    protected function tearDown(): void
    {
        $this->cleanUpCommittedSearchData();

        parent::tearDown();
    }

    public function test_a_public_pages_markdown_is_served_and_cached_as_the_page_is(): void
    {
        $markdown = $this->request('/_/md/en/v1/guide.html');
        $page = $this->request('/en/v1/guide.html');

        $markdown->assertOk();
        $this->assertSame("# Guide\n\nUse `pip`.", $markdown->getContent());
        $this->assertSame('text/markdown; charset=utf-8', $markdown->headers->get('Content-Type'));
        $this->assertSame('nosniff', $markdown->headers->get('X-Content-Type-Options'));
        $this->assertSame('noindex', $markdown->headers->get('X-Robots-Tag'), 'the HTML is the page a search engine indexes');

        foreach (['Cache-Control', 'CDN-Cache-Control', 'Cache-Tag', 'Surrogate-Key', 'Vary'] as $header) {
            $this->assertSame($page->headers->get($header), $markdown->headers->get($header), $header.' as the page has it');
        }

        $this->assertStringContainsString('public', (string) $markdown->headers->get('Cache-Control'));
    }

    public function test_a_matching_validator_is_answered_304(): void
    {
        $etag = (string) $this->request('/_/md/en/v1/guide.html')->headers->get('ETag');

        $this->assertStringStartsWith('"md-', $etag);
        $this->assertSame(304, $this->request('/_/md/en/v1/guide.html', ['HTTP_IF_NONE_MATCH' => $etag])->getStatusCode());
    }

    public function test_an_indexed_pages_html_names_its_markdown_and_an_asset_does_not(): void
    {
        $link = (string) $this->request('/en/v1/guide.html')->headers->get('Link');

        $this->assertStringContainsString('</_/md/en/v1/guide.html>; rel="alternate"; type="text/markdown"', $link);
        $this->assertStringNotContainsString('text/markdown', (string) $this->request('/en/v1/style.css')->headers->get('Link'));
    }

    public function test_a_directory_page_is_found_at_its_slash_form(): void
    {
        $redirect = $this->request('/_/md/en/v1/topic');

        $this->assertSame(302, $redirect->getStatusCode());
        $this->assertSame('/_/md/en/v1/topic/', $redirect->headers->get('Location'));
        $this->assertSame("# Topic\n\nA directory page.", $this->request('/_/md/en/v1/topic/')->getContent());
    }

    /**
     * A forced rule retires a page, and its Markdown with it, under every
     * address scheme (§8.6.9, RM-407): a rule for every version matches a path
     * by the segments its scheme puts there.
     */
    #[DataProvider('schemes')]
    public function test_a_page_a_forced_rule_retired_has_no_markdown(string $scheme, string $root): void
    {
        DB::table('projects')->where('id', $this->fixture->project->id)->update(['versioning_scheme' => $scheme]);
        DB::table('projects')->where('id', $this->fixture->project->id)->increment('routing_epoch');
        $this->assertSame(200, $this->request('/_/md'.$root.'guide.html')->getStatusCode());

        app(OrganisationContext::class)->for($this->fixture->organisation->id);
        app(Redirects::class)->create($this->fixture->project->refresh(), RedirectKind::VersionAgnostic, '/guide.html', '/topic/', forced: true);

        $this->assertSame(301, $this->request($root.'guide.html')->getStatusCode(), 'the page itself redirects');
        $this->assertSame(404, $this->request('/_/md'.$root.'guide.html')->getStatusCode());
    }

    /** @return iterable<string, array{string, string}> */
    public static function schemes(): iterable
    {
        yield 'language, then version' => ['lang_and_version', '/en/v1/'];
        yield 'version alone' => ['multi_version', '/v1/'];
        yield 'neither' => ['single_version', '/'];
    }

    public function test_a_page_with_no_markdown_is_a_404(): void
    {
        $this->assertSame(404, $this->request('/_/md/en/v1/missing.html')->getStatusCode());
        $this->assertSame(404, $this->request('/_/md/en/v1/style.css')->getStatusCode());
        $this->assertSame(404, $this->request('/_/md/en/nope/guide.html')->getStatusCode());
    }

    /**
     * 🛑 The acceptance criterion: a private page's Markdown, without
     * credentials, is refused with the page's own response.
     */
    public function test_a_private_pages_markdown_without_credentials_is_the_pages_own_refusal(): void
    {
        $private = $this->fixture->version('v2', 'members');
        $this->fixture->publish($private, ['html/index.html' => '<html><body><main><h1>Secret</h1></main></body></html>']);
        $this->seedKnowledge($private, 'index.html', "# Secret\n\nMembers only.");

        foreach (['/en/v2/', '/en/v2/index.html'] as $path) {
            $page = $this->request($path);
            $markdown = $this->request('/_/md'.$path);

            $this->assertNotSame(200, $markdown->getStatusCode(), $path);
            $this->assertSame($page->getStatusCode(), $markdown->getStatusCode(), $path);
            $this->assertSame($page->headers->get('Cache-Control'), $markdown->headers->get('Cache-Control'), $path);
            $this->assertStringNotContainsString('Members only', (string) $markdown->getContent(), $path);

            if ($page->getStatusCode() === 404) {
                $this->assertSame($page->getContent(), $markdown->getContent(), $path.': the same 404, byte for byte');
            }
        }
    }

    /**
     * @param  array<string, string>  $server
     * @return TestResponse<Response>
     */
    private function request(string $path, array $server = []): TestResponse
    {
        app(OrganisationContext::class)->forget();

        return TestResponse::fromBaseResponse($this->app->handle(Request::create(
            'https://'.$this->fixture->host.$path,
            'GET',
            [],
            [],
            [],
            ['REMOTE_ADDR' => '127.0.0.1', ...$server],
        )));
    }
}
