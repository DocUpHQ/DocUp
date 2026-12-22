<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Knowledge;

use App\Knowledge\KnowledgeCap;
use App\Search\Indexer;
use App\Support\Uuid;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\CommitsSearchDocuments;
use Tests\Support\SearchFixture;
use Tests\TestCase;

/**
 * 🛑 §8.24.9: "At ingest, the extraction that feeds search (§8.16.3) MUST also
 * produce, per section, a structure-preserving Markdown rendering … These
 * knowledge sections are keyed as search documents are (build, relative path,
 * anchor) … It is one extraction, so the two cannot disagree about what a
 * section is."
 *
 * Through the real publish and the real indexer, per route: Sphinx and
 * Docusaurus pages take the HTML route, Material its `search_index.json`, an
 * API reference its bundle. Each case reads `knowledge_sections` as the MCP
 * server and `/_/md/` will.
 */
final class KnowledgeMarkdownTest extends TestCase
{
    use CommitsSearchDocuments;

    private SearchFixture $fixture;

    /** The build the test published, as bytes, for scoping every read to it. */
    private string $build = '';

    /** A Python function whose indentation is the thing being tested. */
    private const string CODE = "def greet(name):\n    if name:\n        return f\"Hello, {name}\"\n    return None";

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('artifacts');
        Cache::flush();

        $this->fixture = $this->searchFixture('knowledge');
    }

    protected function tearDown(): void
    {
        $this->cleanUpCommittedSearchData();

        parent::tearDown();
    }

    public function test_a_sphinx_code_block_is_fenced_with_its_indentation_exact(): void
    {
        $markdown = $this->publishAndRead(['html/guide.html' => self::sphinxPage()])['guide.html#usage'];

        $this->assertStringContainsString("```python\n".self::CODE."\n```", $markdown);
        $this->assertStringStartsWith('## Usage', $markdown);
        $this->assertStringContainsString("> **Note**\n>\n> Mind the indentation.", $markdown);
        $this->assertStringNotContainsString('¶', $markdown, 'the permalink is stripped as it is for search');
    }

    public function test_a_material_index_entry_keeps_its_code_block(): void
    {
        $docs = [
            ['location' => 'guide/', 'title' => 'Guide', 'text' => '<p>Start <code>here</code>.</p>'],
            ['location' => 'guide/#usage', 'title' => 'Usage', 'text' => '<p>Call it:</p><pre><code>'.htmlspecialchars(self::CODE).'</code></pre><ul><li>one</li><li>two</li></ul>'],
        ];

        $sections = $this->publishAndRead([
            'html/guide/index.html' => '<html><body><main><h1 id="guide">Guide</h1></main></body></html>',
            'html/search/search_index.json' => (string) json_encode(['config' => [], 'docs' => $docs]),
        ]);

        $this->assertSame("# Guide\n\nStart `here`.", $sections['guide/index.html#']);
        $this->assertSame("## Usage\n\nCall it:\n\n```\n".self::CODE."\n```\n\n- one\n- two", $sections['guide/index.html#usage']);
        $this->assertSame(['material'], $this->knowledge()->distinct()->pluck('source')->all());

        $content = $this->search()->where('anchor', 'usage')->value('content');
        $this->assertIsString($content);
        $this->assertStringNotContainsString('<pre>', $content, "the index's markup is parsed, not searched as text");
        $this->assertStringContainsString('return None', $content);
    }

    /**
     * 🛑 §8.16.4 (RM-421): MkDocs' own search plugin writes a file of the same name and
     * shape as Material's, with every tag taken out. Read as Material's, it
     * gave DocUp's own manual to agents with no list, table or command in it.
     *
     * The index and the page are what MkDocs 1.6.1 wrote for one small site.
     */
    public function test_a_plain_mkdocs_site_is_read_from_its_pages_and_not_its_text_index(): void
    {
        $page = <<<'HTML'
            <html><body><div class="navbar"><ul class="nav"><li>Elsewhere</li></ul></div><div class="col-md-9" role="main">
            <h1 id="guide">Guide</h1>
            <p>Use <code>&lt;project&gt;</code> here.</p>
            <h2 id="install">Install</h2>
            <p>Run:</p>
            <pre><code class="language-bash">if true; then
                ls -la
            fi
            </code></pre>
            <ul>
            <li>one</li>
            <li>two</li>
            </ul>
            <table><thead><tr><th>A</th><th>B</th></tr></thead><tbody><tr><td>1</td><td>2</td></tr></tbody></table></div></body></html>
            HTML;
        $index = '{"config":{"indexing":"full","lang":["en"],"min_search_length":3,"prebuild_index":false,"separator":"[\\\\s\\\\-]+"},"docs":['
            .'{"location":"guide/","text":"Guide Use <project> here. Install Run: if true; then ls -la fi one two A B 1 2","title":"Guide"},'
            .'{"location":"guide/#guide","text":"Use <project> here.","title":"Guide"},'
            .'{"location":"guide/#install","text":"Run: if true; then ls -la fi one two A B 1 2","title":"Install"}]}';

        $this->assertJson($index, 'an unreadable index would be passed over for that alone');

        $sections = $this->publishAndRead([
            'html/guide/index.html' => $page,
            'html/404.html' => '<html><body><div role="main"><h1 id="404-page-not-found">404</h1><p>Page not found</p></div></body></html>',
            'html/search/search_index.json' => $index,
        ]);

        $this->assertSame("# Guide\n\nUse `<project>` here.", $sections['guide/index.html#guide']);
        $this->assertStringContainsString("Run:\n\n```bash\nif true; then\n    ls -la\nfi\n```\n\n- one\n- two", $sections['guide/index.html#install']);
        $this->assertStringContainsString('| 1 | 2 |', $sections['guide/index.html#install']);
        $this->assertSame(['guide/index.html#guide', 'guide/index.html#install', 'index.html#home'], array_keys($sections), 'no entry repeats a whole page, and the 404 page is not one');

        $this->assertSame(['html'], $this->knowledge()->distinct()->pluck('source')->all());
        $this->assertStringContainsString('<project>', (string) $this->search()->where('anchor', 'guide')->value('content'), 'a placeholder is text, and can be searched for');
    }

    public function test_a_docusaurus_code_block_drawn_line_by_line_is_fenced_exactly(): void
    {
        $lines = '';

        foreach (explode("\n", self::CODE) as $line) {
            $lines .= '<span class="token-line"><span class="token plain">'.htmlspecialchars($line).'</span><br></span>';
        }

        $page = '<html><body><main><article><h1>Greeting</h1>'
            .'<div class="language-python codeBlockContainer_x"><div class="codeBlockContent_x">'
            .'<pre class="prism-code language-python codeBlock_x"><code class="codeBlockLines_x">'.$lines.'</code></pre>'
            .'<div class="buttonGroup_x"><button type="button" aria-label="Copy code">Copy</button></div></div></div>'
            .'<div class="tabs-container"><ul role="tablist"><li role="tab">pip</li><li role="tab">conda</li></ul>'
            .'<div class="margin-top--md"><div role="tabpanel">Install with pip.</div>'
            .'<div role="tabpanel" hidden="">Install with conda from the forge channel.</div></div></div>'
            .'</article></main></body></html>';

        $markdown = $this->publishAndRead(['html/greeting.html' => $page])['greeting.html#'];

        $this->assertStringContainsString("```python\n".self::CODE."\n```", $markdown);
        $this->assertStringNotContainsString('Copy', $markdown, 'buttons are stripped as they are for search');
        $this->assertStringContainsString('Install with conda from the forge channel.', $markdown, "an inactive tab's content is kept");
    }

    public function test_tag_characters_and_a_bidi_override_reach_neither_rendering_and_flag_the_page(): void
    {
        $page = '<html><body><main><h1 id="top">Setup</h1><section><h2 id="config">Config</h2>'
            .'<p>Set the key.&#xE0049;&#xE0067;&#xE006E;&#xE006F;&#xE0072;&#xE0065; Then &#x202E;nur&#x202C; it.</p>'
            .'</section></main></body></html>';

        $this->publishAndRead(['html/setup.html' => $page]);

        $row = $this->knowledge()->where('anchor', 'config')->first();
        $this->assertNotNull($row);
        $this->assertSame("## Config\n\nSet the key. Then nur it.", $row->markdown);
        $this->assertSame(8, (int) $row->removed_code_points);
        $this->assertSame(8, (int) $row->flagged_code_points);

        $search = (string) $this->search()->where('anchor', 'config')->value('content');
        $this->assertSame('Set the key. Then nur it.', $search);
        $this->assertDoesNotMatchRegularExpression('/[\x{E0000}-\x{E007F}\x{202A}-\x{202E}]/u', $search);
    }

    public function test_thai_zero_width_spaces_do_not_flag_and_persian_keeps_its_joiner(): void
    {
        $thai = "\u{0E2A}\u{0E27}\u{0E31}\u{0E2A}\u{200B}\u{0E14}\u{0E35}";
        $persian = "\u{0645}\u{06CC}\u{200C}\u{062E}\u{0648}\u{0627}\u{0647}\u{0645}";

        $this->publishAndRead(['html/i18n.html' => '<html><body><main><h1 id="i18n">i18n</h1><p>'.$thai.' '.$persian.'</p></main></body></html>']);

        $row = $this->knowledge()->where('anchor', 'i18n')->first();
        $this->assertNotNull($row);
        $this->assertSame(0, (int) $row->flagged_code_points, 'a zero-width space alone never raises the flag');
        $this->assertSame(1, (int) $row->removed_code_points);
        $this->assertStringContainsString("\u{0E2A}\u{0E27}\u{0E31}\u{0E2A}\u{0E14}\u{0E35}", $row->markdown);
        $this->assertStringContainsString($persian, $row->markdown);

        $search = (string) $this->search()->where('anchor', 'i18n')->value('content');
        $this->assertStringContainsString("\u{0E2A}\u{0E27}\u{0E31}\u{0E2A} \u{0E14}\u{0E35}", $search, 'search keeps the word break');
    }

    public function test_an_api_operation_is_a_knowledge_section_with_its_tables(): void
    {
        $sections = $this->publishAndRead([
            'openapi/shop.yaml' => "openapi: 3.1.0\ninfo: {title: Shop, version: '1'}\n"
                ."paths:\n  /orders/{id}:\n    get:\n      operationId: getOrder\n      summary: Read an order\n"
                ."      tags: [orders]\n"
                ."      parameters:\n        - {name: id, in: path, required: true, schema: {type: string}, description: The order}\n"
                ."      responses:\n        '200': {description: The order itself}\n        '404': {description: No such order}\n",
        ]);

        $markdown = $sections['openapi/shop/index.html#op/getOrder'];

        $this->assertStringStartsWith("## GET /orders/{id}\n\nRead an order", $markdown);
        $this->assertStringContainsString('Operation ID: `getOrder`', $markdown);
        $this->assertStringContainsString('| `id` | path | yes | string | The order |', $markdown);
        $this->assertStringContainsString('| `404` | No such order |', $markdown);
        $this->assertSame(['openapi'], $this->knowledge()->where('path', 'like', 'openapi/%')->distinct()->pluck('source')->all());
    }

    public function test_knowledge_and_search_sections_match_one_to_one(): void
    {
        $this->publishAndRead([
            'html/guide.html' => self::sphinxPage(),
            'html/setup.html' => '<html><body><main><p>Lead.</p><h1 id="a">A</h1><p>x</p><h2>No id</h2><p>y</p><h2 id="b">B</h2></main></body></html>',
            'openapi/shop.yaml' => "openapi: 3.1.0\ninfo: {title: Shop, version: '1'}\npaths:\n  /a:\n    get: {operationId: a, responses: {}}\n",
        ]);

        $key = static fn (\stdClass $row): string => $row->path.'#'.($row->anchor ?? '').'@'.$row->position;
        $search = $this->search()->get(['path', 'anchor', 'position'])->map($key)->sort()->values()->all();
        $knowledge = $this->knowledge()->get(['path', 'anchor', 'position'])->map($key)->sort()->values()->all();

        $this->assertNotSame([], $search);
        $this->assertSame($search, $knowledge);
    }

    public function test_a_page_over_the_cap_is_truncated_with_a_marker_and_keeps_every_section(): void
    {
        $body = '';

        for ($i = 1; $i <= 30; $i++) {
            // Text that does not compress, or the upload's ratio check refuses it.
            $body .= '<h2 id="s'.$i.'">Section '.$i.'</h2><p>'.implode(' ', str_split(bin2hex(random_bytes(5600)), 8)).'</p>';
        }

        $this->publishAndRead(['html/long.html' => '<html><body><main><h1 id="long">Long</h1>'.$body.'</main></body></html>']);

        $rows = $this->knowledge()->where('path', 'long.html')->orderBy('position')->get(['anchor', 'markdown']);
        $total = 0;

        foreach ($rows as $row) {
            $total += strlen($row->markdown) + 2;
        }

        $this->assertCount(31, $rows, 'no section is dropped');
        $this->assertSame(31, $this->search()->where('path', 'long.html')->count());
        $this->assertLessThanOrEqual(KnowledgeCap::MAX_PAGE_BYTES + 31 * 300, $total);
        $this->assertSame(KnowledgeCap::marker('long.html'), $rows->last()?->markdown);
        $this->assertStringContainsString('[the page](long.html)', KnowledgeCap::marker('long.html'));
    }

    /**
     * Publish one version with these files, index it, and read its knowledge
     * sections back, keyed `path#anchor`.
     *
     * @param  array<string, string>  $files
     * @return array<string, string>
     */
    private function publishAndRead(array $files): array
    {
        $version = $this->fixture->version('v1');
        $this->fixture->publish($version, $files + ['html/index.html' => '<html><body><main><h1 id="home">Home</h1></main></body></html>']);
        $this->fixture->channels(default: $version, stable: $version, latest: $version);

        app(Indexer::class)->indexProject($this->fixture->project);

        $this->build = Uuid::toBytes($this->fixture->buildIdOf($version));
        $rows = $this->knowledge()->get(['path', 'anchor', 'markdown']);

        $sections = [];

        foreach ($rows as $row) {
            $sections[$row->path.'#'.($row->anchor ?? '')] = (string) $row->markdown;
        }

        return $sections;
    }

    /** This test's build's knowledge sections: other tests' committed rows share the table. */
    private function knowledge(): Builder
    {
        return DB::table('knowledge_sections')->where('build_id', $this->build);
    }

    /** This test's build's search documents. */
    private function search(): Builder
    {
        return DB::table('search_documents')->where('build_id', $this->build);
    }

    /** A Sphinx page as the HTML builder writes it, with a Python block and a note. */
    private static function sphinxPage(): string
    {
        $code = htmlspecialchars(self::CODE);

        return <<<HTML
            <!DOCTYPE html><html><head><title>Guide — Demo 1.0</title></head><body>
            <div class="sphinxsidebar" role="navigation"><ul><li>Nav</li></ul></div>
            <div class="body" role="main"><section id="guide"><h1>Guide<a class="headerlink" href="#guide">¶</a></h1>
            <p>An introduction.</p>
            <section id="usage"><h2>Usage<a class="headerlink" href="#usage">¶</a></h2>
            <div class="admonition note"><p class="admonition-title">Note</p><p>Mind the indentation.</p></div>
            <div class="highlight-python notranslate"><div class="highlight"><pre><span></span>{$code}
            </pre></div></div>
            </section></section></div></body></html>
            HTML;
    }
}
