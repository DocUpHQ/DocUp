<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Knowledge;

use App\Access\ReaderPolicies;
use App\Auth\OrganisationContext;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Search\Indexer;
use App\Seo\GeneratedArtifacts;
use App\Seo\GeneratedStore;
use App\Seo\LlmsTxt;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\CommitsSearchDocuments;
use Tests\Support\SearchFixture;
use Tests\TestCase;

/**
 * §8.24.16: "`llms-full.txt` includes each page's Markdown, up to 10 MiB per
 * domain mount, then a note pointing to the per-page Markdown … A `.md`
 * sibling that a generator emitted is served as before, and wins in
 * `llms.txt`." And §8.12.21: generated from the authorised view.
 *
 * Through a real publish and the real indexing pass, which is what
 * regenerates the files once a build's knowledge exists: the publish that
 * flips the pointer runs before the hourly pass has read the build.
 */
final class LlmsFullBodiesTest extends TestCase
{
    use CommitsSearchDocuments;

    private SearchFixture $fixture;

    private ProjectVersion $version;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('artifacts');
        Cache::flush();

        $this->fixture = $this->searchFixture('llms');
        $this->version = $this->fixture->version('v1');
        $this->fixture->publish($this->version, [
            'html/index.html' => '<html><body><main><h1 id="home">Home</h1><p>Welcome.</p></main></body></html>',
            'html/guide.html' => '<html><body><main><h1 id="guide">Guide</h1><p>Use <code>pip</code>.</p></main></body></html>',
            'html/setup.html' => '<html><body><main><h1 id="setup">Setup</h1><h2 id="config">Config</h2><p>Set zebrakey.</p></main></body></html>',
            'html/notes.html' => '<html><body><main><h1 id="notes">Notes</h1><p>Plain notes.</p></main></body></html>',
            'html/notes.md' => "# Notes\n\nThe generator's own Markdown.\n",
            'html/internal/runbook.html' => '<html><body><main><h1 id="runbook">Runbook</h1><p>Rotate the vaultsecret.</p></main></body></html>',
        ]);
        $this->fixture->channels(default: $this->version, stable: $this->version, latest: $this->version);

        DB::table('project_version_manifests')->where('id', $this->version->published_manifest_id)->update([
            'nav_json' => json_encode(['nodes' => [
                ['title' => 'Guide', 'href' => 'guide.html'],
                ['title' => 'Setup', 'href' => 'setup.html'],
                ['title' => 'Setup config', 'href' => 'setup.html#config'],
                ['title' => 'Notes', 'href' => 'notes.html'],
                ['title' => 'Runbook', 'href' => 'internal/runbook.html'],
            ]], JSON_THROW_ON_ERROR),
        ]);
        // The publish read the manifest, and its tree is cached with it.
        Cache::flush();

        // §8.12.9: `/internal` needs an identity; everything else is public.
        $context = app(OrganisationContext::class);
        $context->for($this->fixture->organisation->id);
        $policies = app(ReaderPolicies::class);
        $policies->createFor($this->fixture->project);
        $policies->addRule($this->fixture->project, label: 'internal', allow: true, requirement: ['leaf' => 'binding', 'driver' => 'oidc'], pathPatterns: ['/internal'], position: 10);
        $policies->addRule($this->fixture->project, label: 'public', allow: true, requirement: ['leaf' => 'public'], publicCacheMode: true, position: 20);
        $context->forget();

        $this->fixture->project->refresh();
        app(Indexer::class)->indexProject($this->fixture->project);
    }

    protected function tearDown(): void
    {
        $this->cleanUpCommittedSearchData();

        parent::tearDown();
    }

    public function test_llms_full_carries_each_listed_pages_markdown_once(): void
    {
        $full = $this->read('llms-full.txt');

        $this->assertStringContainsString("# Guide\n\nUse `pip`.", $full);
        $this->assertSame(1, substr_count($full, 'Set zebrakey.'), 'a page linked twice is included once');
        $this->assertStringContainsString('<!-- source: https://'.$this->fixture->host.'/en/v1/guide.html -->', $full);
    }

    public function test_a_page_a_path_rule_withholds_has_no_body_and_no_entry(): void
    {
        foreach (['llms.txt', 'llms-full.txt'] as $file) {
            $text = $this->read($file);

            $this->assertStringNotContainsString('vaultsecret', $text, $file);
            $this->assertStringNotContainsString('Runbook', $text, $file);
        }
    }

    public function test_llms_txt_links_to_markdown_and_a_generators_own_wins(): void
    {
        $index = $this->read('llms.txt');
        $origin = 'https://'.$this->fixture->host;

        $this->assertStringContainsString('[Guide]('.$origin.'/_/md/en/v1/guide.html)', $index);
        $this->assertStringContainsString('[Notes]('.$origin.'/en/v1/notes.md)', $index, "the generator's own .md sibling wins");
    }

    /**
     * RM-407, for the links §8.24.16 adds: they carry the address in force, or
     * an agent is sent to a page that answers 404.
     */
    #[DataProvider('schemes')]
    public function test_markdown_links_follow_the_projects_address_scheme(string $scheme, string $root): void
    {
        DB::table('projects')->where('id', $this->fixture->project->id)->update(['versioning_scheme' => $scheme]);
        DB::table('projects')->where('id', $this->fixture->project->id)->increment('routing_epoch');
        Cache::flush();
        GeneratedArtifacts::forProject(Project::withoutGlobalScopes()->findOrFail($this->fixture->project->id));

        $address = 'https://'.$this->fixture->host.'/_/md'.$root.'guide.html';

        $this->assertStringContainsString('[Guide]('.$address.')', $this->read('llms.txt'));
        $this->assertStringContainsString("# Guide\n\nUse `pip`.", $this->read('llms-full.txt'));

        $answer = $this->app->handle(Request::create($address, 'GET'));
        $this->assertSame(200, $answer->getStatusCode());
        $this->assertSame("# Guide\n\nUse `pip`.", trim((string) $answer->getContent()));
    }

    /** @return iterable<string, array{string, string}> */
    public static function schemes(): iterable
    {
        yield 'language, then version' => ['lang_and_version', '/en/v1/'];
        yield 'version alone' => ['multi_version', '/v1/'];
        yield 'neither' => ['single_version', '/'];
    }

    public function test_bodies_stop_at_ten_mebibytes_with_a_note(): void
    {
        $big = str_repeat('x', 6 * 1024 * 1024);
        $sections = [['heading' => 'v1 (en)', 'links' => [
            ['title' => 'One', 'url' => 'https://d.test/en/v1/one.html'],
            ['title' => 'Two', 'url' => 'https://d.test/en/v1/two.html'],
            ['title' => 'Three', 'url' => 'https://d.test/en/v1/three.html'],
        ]]];

        $full = LlmsTxt::full('Docs', null, $sections, [
            'https://d.test/en/v1/one.html' => $big,
            'https://d.test/en/v1/two.html' => $big,
            'https://d.test/en/v1/three.html' => 'small and last',
        ]);

        $this->assertLessThanOrEqual(LlmsTxt::MAX_FULL_BYTES + 512, strlen($full));
        $this->assertSame(1, substr_count($full, '<!-- source: https://d.test/en/v1/one.html -->'));
        $this->assertStringNotContainsString('<!-- source: https://d.test/en/v1/two.html -->', $full);
        $this->assertStringContainsString('small and last', $full, 'a page that still fits is included');
        $this->assertStringContainsString('Some pages are not included above, to keep this file under 10 MiB.', $full);
    }

    private function read(string $file): string
    {
        $mount = DB::table('domain_mounts')->where('project_id', $this->fixture->project->id)->first();
        $this->assertNotNull($mount);

        $contents = app(GeneratedStore::class)->get((string) $mount->id, (int) $mount->generated_revision, $file);
        $this->assertIsString($contents, $file.' was written');

        return $contents;
    }
}
