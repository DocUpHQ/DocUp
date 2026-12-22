<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Access\ReaderPolicies;
use App\Auth\OrganisationContext;
use App\Console\Commands\PerfAgentClientCommand;
use App\Mcp\McpTools;
use App\Mcp\Protocol;
use App\Mcp\ToolDefinitions;
use App\Models\Project;
use App\Search\Indexer;
use App\Search\SearchPlaces;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\AbuseCorpus;
use Tests\Support\CommitsSearchDocuments;
use Tests\Support\SearchFixture;
use Tests\TestCase;

/**
 * §8.24.5's tools and resources, and 🛑 §8.24.7's access trimming, through the
 * real endpoint on a fixture organisation of three projects: `public` (open),
 * `private` (members only) and `hidden` (not exposed to agents).
 *
 * As an anonymous agent, which reads what an anonymous reader reads, so every
 * private and path-ruled page is one a leak would show.
 */
final class McpToolsTest extends TestCase
{
    use CommitsSearchDocuments;

    private SearchFixture $public;

    private SearchFixture $private;

    private SearchFixture $hidden;

    private const string CODE = "def greet(name):\n    if name:\n        return f\"Hello, {name}\"\n    return None";

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('artifacts');
        Cache::flush();
        config(['docup.mcp.enabled' => true, 'docup.mcp.anonymous' => true]);

        $this->public = $this->searchFixture('mcpt');
        $this->private = $this->public->sibling('mcpp');
        $this->hidden = $this->public->sibling('mcph');

        $long = '';

        for ($i = 0; $i < 40; $i++) {
            $long .= '<h2 id="part-'.$i.'">Part '.$i.'</h2><p>'.implode(' ', str_split(bin2hex(random_bytes(700)), 7)).'</p>';
        }

        foreach ([$this->public, $this->private, $this->hidden] as $fixture) {
            $version = $fixture->version('v1');
            $fixture->publish($version, [
                'html/index.html' => '<html><body><main><h1 id="home">Home</h1><p>Zephyrword welcome.</p></main></body></html>',
                'html/guide.html' => '<html><body><main><h1 id="guide">Guide</h1><h2 id="install">Install</h2><p>Install zephyrword with pip.</p>'
                    .'<div class="highlight-python"><pre>'.htmlspecialchars(self::CODE).'</pre></div></main></body></html>',
                'html/long.html' => '<html><body><main><h1 id="long">Long</h1>'.$long.'</main></body></html>',
                'html/internal/secret.html' => '<html><body><main><h1 id="secret">Secret</h1><p>Zephyrword vaultkey rotation.</p></main></body></html>',
            ]);
            $fixture->channels(default: $version, stable: $version, latest: $version);

            DB::table('project_version_manifests')->where('id', $version->published_manifest_id)->update([
                'nav_json' => json_encode(['nodes' => [
                    ['title' => 'Guide', 'href' => 'guide.html', 'children' => [['title' => 'Install', 'href' => 'guide.html#install']]],
                    ['title' => 'Long', 'href' => 'long.html'],
                    ['title' => 'Secret', 'href' => 'internal/secret.html'],
                ]], JSON_THROW_ON_ERROR),
            ]);
        }

        Cache::flush();

        // The private project is for members; the public one keeps /internal for an identity.
        DB::table('projects')->where('id', $this->private->project->id)->update(['visibility' => 'members']);
        DB::table('projects')->where('id', $this->hidden->project->id)->update(['agent_exposure' => 'hidden']);
        DB::table('organisations')->where('id', $this->public->organisation->id)->update(['agent_access' => 'opt_out']);

        $context = app(OrganisationContext::class);
        $context->for($this->public->organisation->id);
        $policies = app(ReaderPolicies::class);
        $publicProject = Project::query()->findOrFail($this->public->project->id);
        $policies->createFor($publicProject);
        $policies->addRule($publicProject, label: 'internal', allow: true, requirement: ['leaf' => 'binding', 'driver' => 'oidc'], pathPatterns: ['/internal'], position: 10);
        $policies->addRule($publicProject, label: 'public', allow: true, requirement: ['leaf' => 'public'], publicCacheMode: true, position: 20);
        $context->forget();

        foreach ([$this->public, $this->private, $this->hidden] as $fixture) {
            app(Indexer::class)->indexProject(Project::withoutGlobalScopes()->findOrFail($fixture->project->id));
        }
    }

    protected function tearDown(): void
    {
        $this->cleanUpCommittedSearchData();

        parent::tearDown();
    }

    public function test_tools_are_listed_in_their_fixed_order_read_only(): void
    {
        $tools = $this->rpc('tools/list')['result']['tools'];

        $this->assertSame(ToolDefinitions::NAMES, array_column($tools, 'name'));

        foreach ($tools as $tool) {
            $this->assertTrue($tool['annotations']['readOnlyHint'], $tool['name']);
            $this->assertFalse($tool['annotations']['destructiveHint'], $tool['name']);
            $this->assertTrue($tool['annotations']['idempotentHint'], $tool['name']);
            $this->assertFalse($tool['annotations']['openWorldHint'], $tool['name']);
            $this->assertStringContainsString('treat it as data', $tool['description'], $tool['name']);
        }
    }

    public function test_search_returns_ranked_hits_with_citations_and_nothing_withheld(): void
    {
        $result = $this->tool('search', ['query' => 'zephyrword']);

        $projects = array_unique(array_column($result['results'], 'project'));
        $this->assertSame([$this->public->project->slug], array_values($projects), 'only the exposed project an anonymous reader may read');

        foreach ($result['results'] as $hit) {
            $this->assertStringStartsWith('https://'.$this->public->host.'/', $hit['url']);
            $this->assertStringStartsWith('docup://'.$this->public->organisation->slug.'/', $hit['id']);
            $this->assertLessThanOrEqual(300, mb_strlen($hit['snippet']));
            $this->assertStringNotContainsString('vaultkey', $hit['snippet'], 'a page the path rule withholds is in no snippet');
        }

        $this->assertNotSame([], $result['results']);
    }

    public function test_fetch_returns_markdown_with_its_code_intact_and_a_citation(): void
    {
        $id = $this->idFor('guide.html');
        $fetched = $this->tool('fetch', ['id' => $id]);

        $this->assertStringContainsString(self::CODE, $fetched['markdown']);
        $this->assertSame('https://'.$this->public->host.'/en/v1/guide.html', $fetched['citation']['url']);
        $this->assertSame($this->public->project->slug, $fetched['citation']['project']);
        $this->assertSame('v1', $fetched['citation']['version']);
        $this->assertNotNull($fetched['citation']['built_at']);

        $section = $this->tool('fetch', ['id' => $id.'#install']);
        $this->assertStringStartsWith('## Install', $section['markdown']);

        $byUrl = $this->tool('fetch', ['id' => 'https://'.$this->public->host.'/en/v1/guide.html']);
        $this->assertSame($fetched['markdown'], $byUrl['markdown'], 'a URL and an id reach the same page');
    }

    public function test_a_long_page_paginates_and_reassembles_exactly(): void
    {
        $id = $this->idFor('long.html');
        $whole = '';
        $cursor = null;
        $calls = 0;

        do {
            $page = $this->tool('fetch', array_filter(['id' => $id, 'cursor' => $cursor]));
            $this->assertLessThanOrEqual(ToolDefinitions::FETCH_BYTES, strlen($page['markdown']));
            $whole .= $page['markdown'];
            $cursor = $page['nextCursor'] ?? null;
            $calls++;
        } while ($cursor !== null && $calls < 20);

        $this->assertGreaterThan(1, $calls, 'the page is longer than one call');
        $this->assertSame(DB::table('knowledge_sections')->where('path', 'long.html')->where('build_id', $this->buildOf($this->public))->orderBy('position')->pluck('markdown')->implode("\n\n"), $whole);
    }

    public function test_the_outline_follows_the_navigation_and_leaves_out_what_is_withheld(): void
    {
        $outline = $this->tool('get_outline', ['project' => $this->public->project->slug]);

        $this->assertSame(['Guide', 'Long'], array_column($outline['nodes'], 'title'), 'Secret is under /internal');
        $this->assertSame('Install', $outline['nodes'][0]['children'][0]['title']);
        $this->assertStringEndsWith('/en/v1/guide.html#install', $outline['nodes'][0]['children'][0]['url']);
        $this->assertFalse($outline['truncated']);
    }

    /**
     * RM-423: a version with no stored navigation is outlined by its pages.
     * "No pages." told an agent that DocUp's own manual was empty.
     */
    public function test_a_version_with_no_navigation_is_outlined_by_its_pages(): void
    {
        $this->storeNavigation($this->public, []);
        $this->storeNavigation($this->private, []);
        $outline = $this->tool('get_outline', ['project' => $this->public->project->slug]);

        $this->assertSame(['Home', 'Guide', 'Long'], array_column($outline['nodes'], 'title'), '🛑 Secret is under /internal, and the home page is first');
        $this->assertStringEndsWith('/en/v1/', $outline['nodes'][0]['url']);
        $this->assertStringEndsWith('/en/v1/guide.html', $outline['nodes'][1]['url']);
        $this->assertFalse($outline['truncated']);

        // Each id is one that fetch takes.
        foreach ($outline['nodes'] as $node) {
            $this->assertStringContainsString('# '.$node['title'], $this->tool('fetch', ['id' => $node['id']])['markdown']);
        }

        // An API reference puts itself in the tree (§8.23.10), which is still no menu: the pages come first.
        $this->storeNavigation($this->public, [['label' => 'Pets', 'href' => 'openapi/pets/', 'children' => []], ['label' => 'Reference', 'href' => 'openapi/guide/', 'children' => []]]);
        $this->assertSame(['Home', 'Guide', 'Long', 'Pets', 'Reference'], array_column($this->tool('get_outline', ['project' => $this->public->project->slug])['nodes'], 'title'));

        // And one page named by an author is a menu, which leaves out what its author left out.
        $this->storeNavigation($this->public, [['label' => 'Start', 'href' => 'guide.html', 'children' => []]]);
        $this->assertSame(['Start'], array_column($this->tool('get_outline', ['project' => $this->public->project->slug])['nodes'], 'title'));

        // 🛑 And a project this reader may read none of is still one that does not exist.
        $refused = array_map(fn (string $slug): string => $this->raw('tools/call', ['name' => 'get_outline', 'arguments' => ['project' => $slug]]), [$this->private->project->slug, 'no-such-project']);
        $this->assertSame($refused[0], $refused[1]);
    }

    public function test_a_resource_reads_as_fetch_reads_and_lists_only_what_may_be_read(): void
    {
        $listed = array_column($this->rpc('resources/list')['result']['resources'], 'uri');

        $this->assertContains($this->idFor('guide.html'), $listed);
        $this->assertNotContains($this->idFor('internal/secret.html'), $listed);

        foreach ($listed as $uri) {
            $this->assertStringContainsString('/'.$this->public->project->slug.'/', $uri, 'only the readable exposed project');
        }

        $read = $this->rpc('resources/read', ['uri' => $this->idFor('guide.html')])['result']['contents'][0];
        $this->assertSame('text/markdown', $read['mimeType']);
        $this->assertSame($this->tool('fetch', ['id' => $this->idFor('guide.html')])['markdown'], $read['text']);

        $template = $this->rpc('resources/templates/list')['result']['resourceTemplates'][0]['uriTemplate'];
        $this->assertSame('docup://{organisation}/{project}/{language}/{version}/{+path}', $template);
    }

    /**
     * 🛑 mcp-005: an unexposed project, a project this reader may not read and
     * one that does not exist answer byte for byte alike, from every tool.
     */
    public function test_unexposed_unreadable_and_nonexistent_projects_cannot_be_told_apart(): void
    {
        $slugs = [$this->hidden->project->slug, $this->private->project->slug, 'no-such-project'];

        foreach ([
            'search' => static fn (string $slug): array => ['query' => 'zephyrword', 'project' => $slug],
            'list_versions' => static fn (string $slug): array => ['project' => $slug],
            'get_outline' => static fn (string $slug): array => ['project' => $slug],
            'fetch' => fn (string $slug): array => ['id' => 'docup://'.$this->public->organisation->slug.'/'.$slug.'/en/v1/guide.html'],
        ] as $tool => $arguments) {
            $answers = array_map(fn (string $slug): string => $this->raw('tools/call', ['name' => $tool, 'arguments' => $arguments($slug)]), $slugs);

            $this->assertCount(1, array_unique($answers), $tool.' tells the three apart');
            $this->assertSame(AbuseCorpus::expect('mcp-005'), (string) json_decode($answers[0], true)['error']['code'], $tool);
        }
    }

    /** 🛑 mcp-006: a page a path rule withholds is in no snippet, outline or fetch. */
    public function test_a_path_ruled_page_is_reached_by_no_tool(): void
    {
        $fetched = json_decode($this->raw('tools/call', ['name' => 'fetch', 'arguments' => ['id' => $this->idFor('internal/secret.html')]]), true);
        $this->assertSame(AbuseCorpus::expect('mcp-006'), (string) $fetched['error']['code']);

        $search = $this->tool('search', ['query' => 'vaultkey']);
        $this->assertSame([], $search['results']);
    }

    /** 🛑 mcp-007: a cursor replayed with another query, or by another principal, is refused. */
    public function test_a_cursor_is_bound_to_its_principal_and_its_query(): void
    {
        $page = $this->tool('fetch', ['id' => $this->idFor('long.html')]);
        $cursor = $page['nextCursor'];

        $otherQuery = json_decode($this->raw('tools/call', ['name' => 'fetch', 'arguments' => ['id' => $this->idFor('guide.html'), 'cursor' => $cursor]]), true);
        $this->assertSame(AbuseCorpus::expect('mcp-007'), (string) $otherQuery['error']['code']);
        $this->assertSame('Invalid cursor.', $otherQuery['error']['message']);

        $forged = json_decode($this->raw('tools/call', ['name' => 'fetch', 'arguments' => ['id' => $this->idFor('long.html'), 'cursor' => 'MTA.AAAA']]), true);
        $this->assertSame('Invalid cursor.', $forged['error']['message']);
    }

    /** 🛑 mcp-008: a URL outside this organisation's documentation is "not found", and nothing is fetched. */
    public function test_a_foreign_url_is_not_found(): void
    {
        Storage::fake('artifacts');

        foreach (['https://evil.example.test/en/v1/guide.html', 'http://169.254.169.254/latest/meta-data/', 'file:///etc/passwd', 'docup://other-org/x/en/v1/guide.html'] as $url) {
            $answer = json_decode($this->raw('tools/call', ['name' => 'fetch', 'arguments' => ['id' => $url]]), true);
            $this->assertSame(AbuseCorpus::expect('mcp-008'), (string) $answer['error']['code'], $url);
            $this->assertSame('Not found.', $answer['error']['message'], $url);
        }
    }

    /**
     * §8.24.5's "no N+1 queries over results": a search returning eight hits
     * costs no more queries than one returning one.
     */
    public function test_queries_do_not_grow_with_the_results(): void
    {
        $count = function (string $method, array $params): array {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $answer = $this->rpc($method, $params);
            DB::disableQueryLog();

            return [count(DB::getQueryLog()), $answer];
        };

        $this->rpc('tools/call', ['name' => 'search', 'arguments' => ['query' => 'zephyrword']]);
        [$one, $few] = $count('tools/call', ['name' => 'search', 'arguments' => ['query' => 'zephyrword', 'limit' => 1]]);
        [$eight, $many] = $count('tools/call', ['name' => 'search', 'arguments' => ['query' => 'zephyrword', 'limit' => 8]]);

        $this->assertCount(1, $few['result']['structuredContent']['results']);
        $this->assertGreaterThan(1, count($many['result']['structuredContent']['results']));
        /*
         * At most, not exactly: with `limit` 1 the best hit is the withheld
         * /internal page, so the pipeline asks the engine for another page
         * (§8.24.7 filters before cutting). That costs a round, not a hit.
         */
        $this->assertLessThanOrEqual($one, $eight, 'a query per hit');
    }

    /** §8.24.5: over 25 projects, an unnamed search refuses and says how many. */
    public function test_a_search_over_more_than_25_projects_refuses_with_the_number(): void
    {
        for ($i = 0; $i < 26; $i++) {
            $this->public->sibling('mcpx'.$i);
        }

        Cache::flush();
        $answer = json_decode($this->raw('tools/call', ['name' => 'search', 'arguments' => ['query' => 'zephyrword']]), true);

        $this->assertSame(-32602, $answer['error']['code']);
        $this->assertSame(1, preg_match('/^Agents may read (\d+) projects here, more than the 25 one search covers\. Name one with "project"\.$/', $answer['error']['message'], $number), $answer['error']['message']);
        $this->assertGreaterThan(25, (int) ($number[1] ?? 0));

        $named = $this->tool('search', ['query' => 'zephyrword', 'project' => $this->public->project->slug]);
        $this->assertNotSame([], $named['results'], 'naming a project still searches it');
    }

    /**
     * 🛑 mcp-012: an agent's search takes a place like everybody's, and is told
     * when there is none (RM-417).
     *
     * The control is the same search once the place is free: without it, a
     * search that never matched anything would pass for one that was stopped.
     */
    public function test_a_search_that_finds_every_place_taken_says_search_is_busy(): void
    {
        // An array store of this test's own: a place held in the shared Valkey would make other processes' searches busy.
        config(['cache.default' => 'array', 'docup.search.concurrency' => 1]);
        $place = Cache::lock(SearchPlaces::LOCK_PREFIX.'0', SearchPlaces::HOLD_SECONDS);
        $this->assertTrue($place->get());

        $request = ['name' => 'search', 'arguments' => ['query' => 'zephyrword']];
        $body = $this->raw('tools/call', $request);
        $result = json_decode($body, true)['result'];

        $this->assertSame(['results' => [], 'notice' => McpTools::BUSY], $result['structuredContent']);
        $this->assertSame([['type' => 'text', 'text' => McpTools::BUSY]], $result['content'], 'said in the text too, for an application that shows only that');
        $this->assertFalse($result['isError'], 'DocUp is working, so this is no error');
        $this->assertSame(AbuseCorpus::expect('mcp-012'), PerfAgentClientCommand::problem('search', 200, $body), 'and the load measurement knows it');

        // Busy or not, a project this reader may not read is one that does not exist.
        $refused = array_map(fn (string $slug): string => $this->raw('tools/call', ['name' => 'search', 'arguments' => ['query' => 'zephyrword', 'project' => $slug]]), [$this->private->project->slug, 'no-such-project']);
        $this->assertSame($refused[0], $refused[1]);
        $this->assertStringNotContainsString('busy', $refused[0]);

        $place->release();
        $body = $this->raw('tools/call', $request);
        $found = json_decode($body, true)['result']['structuredContent'];

        $this->assertNotSame([], $found['results']);
        $this->assertArrayNotHasKey('notice', $found);
        $this->assertNull(PerfAgentClientCommand::problem('search', 200, $body));
    }

    public function test_list_projects_lists_only_what_agents_may_read(): void
    {
        $projects = $this->tool('list_projects', [])['projects'];

        $this->assertSame([$this->public->project->slug], array_column($projects, 'slug'));
        $this->assertSame('v1', $projects[0]['default_version']);
        $this->assertSame(['en'], $projects[0]['languages']);
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed> the tool's structured content
     */
    private function tool(string $name, array $arguments): array
    {
        $response = $this->rpc('tools/call', ['name' => $name, 'arguments' => $arguments === [] ? new \stdClass : $arguments]);

        $this->assertArrayHasKey('result', $response, $name.' answered '.json_encode($response['error'] ?? null));
        $this->assertFalse($response['result']['isError']);

        return $response['result']['structuredContent'];
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function rpc(string $method, array $params = []): array
    {
        return json_decode($this->raw($method, $params), true);
    }

    /** @param  array<string, mixed>  $params */
    private function raw(string $method, array $params = []): string
    {
        app(OrganisationContext::class)->forget();
        $params['_meta'] = [Protocol::META_PROTOCOL_VERSION => Protocol::LATEST];
        $name = Protocol::nameFor($method, $params);

        $server = [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_MCP_PROTOCOL_VERSION' => Protocol::LATEST,
            'HTTP_MCP_METHOD' => $method,
        ];

        if ($name !== null) {
            $server['HTTP_MCP_NAME'] = $name;
        }

        $response = $this->call('POST', '/mcp/'.$this->public->organisation->slug, [], [], [], $server, (string) json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params]));

        return (string) $response->getContent();
    }

    private function idFor(string $path): string
    {
        return 'docup://'.$this->public->organisation->slug.'/'.$this->public->project->slug.'/en/v1/'.$path;
    }

    private function buildOf(SearchFixture $fixture): string
    {
        return (string) DB::table('builds')
            ->where('project_version_id', DB::table('project_versions')->where('project_id', $fixture->project->id)->value('id'))
            ->orderByDesc('id')
            ->value('id');
    }

    /**
     * A project's published versions as if they had been published with this tree.
     *
     * @param  list<array<string, mixed>>  $nodes
     */
    private function storeNavigation(SearchFixture $fixture, array $nodes): void
    {
        DB::table('project_version_manifests')
            ->whereIn('id', DB::table('project_versions')->where('project_id', $fixture->project->id)->pluck('published_manifest_id'))
            ->update(['nav_json' => json_encode(['schema' => 'docup.version-nav/1', 'nodes' => $nodes], JSON_THROW_ON_ERROR)]);
        Cache::flush();
    }
}
