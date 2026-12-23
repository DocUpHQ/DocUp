<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Search;

use App\Artifacts\ArtifactStore;
use App\Models\ProjectVersion;
use App\Search\Indexer;
use App\Search\Jobs\IndexPublishedProject;
use App\Search\SearchQuery;
use App\Search\SearchResult;
use App\Search\Section;
use App\Serving\ManifestReader;
use App\Support\Uuid;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\CommitsSearchDocuments;
use Tests\Support\SearchFixture;
use Tests\TestCase;

/**
 * §8.16.3 and §8.16.5: every project is indexed whatever another one publishes,
 * and a publish does not take a version's search away (RM-467, RM-468, RM-469).
 */
final class IndexAfterPublishTest extends TestCase
{
    use CommitsSearchDocuments;

    private SearchFixture $fixture;

    private ProjectVersion $version;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('artifacts');
        Cache::flush();

        $this->fixture = $this->searchFixture('aafter');
        $this->version = $this->fixture->version('v1');
        $this->fixture->channels(default: $this->version);
    }

    protected function tearDown(): void
    {
        $this->cleanUpCommittedSearchData();

        parent::tearDown();
    }

    /** RM-469: the page is in both builds, so a search finds it before the pass as well as after. */
    public function test_a_publish_does_not_empty_the_search_of_its_version(): void
    {
        $this->publish(['guide/index.html' => 'albatross stays', 'old/index.html' => 'albatross leaves']);
        $this->index();
        $this->assertSame(['/en/v1/guide/', '/en/v1/old/'], $this->found('albatross'));

        $this->publish(['guide/index.html' => 'albatross stays, reworded', 'new/index.html' => 'albatross arrives']);

        $this->assertSame(['/en/v1/guide/'], $this->found('albatross'), 'the page that is still there, and not the one that went');

        $this->index();

        $this->assertSame(['/en/v1/guide/', '/en/v1/new/'], $this->found('albatross'));
    }

    /** 🛑 §8.12.9: what the live manifest protects is not offered from the older index. */
    public function test_a_page_published_under_a_stricter_ceiling_is_not_found_from_the_older_index(): void
    {
        $this->publish(['guide/index.html' => 'cormorant']);
        $this->index();
        $this->assertCount(1, $this->found('cormorant'));

        $this->publish(['guide/index.html' => 'cormorant']);
        $this->fixture->mountExistingBuild($this->version, $this->fixture->buildIdOf($this->version), '', 'members');

        $this->assertSame([], $this->found('cormorant'));
    }

    /** RM-469: the pass is asked for by the publish, once for all that are waiting, and it does the work. */
    public function test_a_publish_asks_for_a_pass_over_its_project(): void
    {
        $this->publish(['index.html' => 'dunlin']);

        $jobs = Bus::dispatched(IndexPublishedProject::class);
        $this->assertCount(1, $jobs);
        $this->assertSame(Uuid::toText($this->fixture->project->id), $jobs[0]->uniqueId());
        $this->assertSame([], $this->found('dunlin'));

        $jobs[0]->handle();

        $this->assertSame(['/en/v1/'], $this->found('dunlin'));
    }

    /** Two passes at once would write one generation from two manifests. */
    public function test_one_pass_runs_over_a_project_at_a_time(): void
    {
        $this->publish(['index.html' => 'egret']);
        $lock = 'docup.search.'.bin2hex($this->fixture->project->id);
        $held = null;

        DB::listen(static function ($query) use (&$held, $lock): void {
            if ($held === null && str_contains((string) $query->sql, 'insert ignore into `search_mount_scopes`')) {
                $held = false;
                $held = DB::scalar('SELECT IS_USED_LOCK(?)', [$lock]) !== null;
            }
        });

        $this->index();

        $this->assertTrue($held);
        $this->assertEquals(1, DB::scalar('SELECT IS_FREE_LOCK(?)', [$lock]));
    }

    /** RM-467: text longer than its column, by a heading, a trail of them, or a path. */
    public function test_text_too_long_to_store_is_cut_and_a_path_too_long_leaves_its_page_out(): void
    {
        $trail = '';
        foreach (range(1, 6) as $level) {
            $trail .= sprintf('<h%1$d id="l%1$d">%2$s</h%1$d><p>fulmar%1$d</p>', $level, str_repeat('Heading ', 60));
        }

        $long = implode('/', array_fill(0, 7, str_repeat('p', 100)));

        $this->publish([
            'index.html' => 'gannet',
            'long/index.html' => '</p><h2 id="wide">'.str_repeat('Wide ', 200).'</h2><p>gannet</p>'.$trail.'<p>',
            $long.'/index.html' => 'gannet',
        ]);

        $outcome = app(Indexer::class)->indexProject($this->fixture->project);

        $this->assertSame(1, $outcome->skipped);
        $this->assertSame(['/en/v1/', '/en/v1/long/#wide'], $this->found('gannet'));
        $this->assertSame(['/en/v1/long/#l6'], $this->found('fulmar6'));
    }

    /** Every writer of a section passes here, so this is the bound for an API reference and a generator's index too. */
    public function test_a_section_is_held_to_what_can_be_stored(): void
    {
        $section = new Section(
            path: 'index.html',
            anchor: str_repeat('長', 300),
            title: str_repeat('長', 600),
            headingPath: str_repeat('長', 2_000),
            pageTitle: str_repeat('長', 600),
            content: "caf\xc3 closed",
            markdown: "caf\xc3 closed",
        );

        $fitted = $section->fitted();

        $this->assertNotNull($fitted);
        $this->assertSame([190, 512, 1_024, 512], array_map(mb_strlen(...), [(string) $fitted->anchor, $fitted->title, $fitted->headingPath, $fitted->pageTitle]));
        $this->assertTrue(mb_check_encoding($fitted->content.$fitted->markdown, 'UTF-8'));

        $this->assertNotNull((new Section(str_repeat('長', 512), null, '', '', '', 'x'))->fitted());
        $this->assertNull((new Section(str_repeat('p', 513), null, '', '', '', 'x'))->fitted());
        $this->assertNull((new Section("caf\xc3.html", null, '', '', '', 'x'))->fitted());
    }

    /** 🛑 §8.2.1, RM-467: one organisation's failure does not stop another's indexing. */
    public function test_a_project_that_cannot_be_indexed_does_not_stop_the_next(): void
    {
        $next = $this->searchFixture('zafter');
        $version = $next->version('v1');
        $next->channels(default: $version);
        $next->publish($version, $this->tree(['index.html' => 'heron']));

        $this->publish(['index.html' => 'heron']);
        $store = app(ArtifactStore::class);
        $manifest = $store->keyFor(Uuid::toBytes($this->fixture->buildIdOf($this->version)), 'manifest').'/manifest.json';
        chmod(Storage::disk('artifacts')->path($manifest), 0o644); // Written once, and read-only (§8.8.1).
        Storage::disk('artifacts')->put($manifest, 'not a manifest');
        Cache::flush();
        // And the copy decoded for this request (RM-535): a stored manifest never changes, so only a test must say so.
        ManifestReader::forgetDecoded();

        $this->assertSame(1, Artisan::call('docup:search-index'));
        $this->assertStringContainsString($this->fixture->project->slug.' was not indexed', Artisan::output());

        $this->assertSame(0, (int) DB::table('projects')->where('id', $this->fixture->project->id)->value('search_generation'));
        $this->assertSame(1, (int) DB::table('projects')->where('id', $next->project->id)->value('search_generation'));
    }

    /**
     * RM-468: the record of what is indexed is DocUp's, and the sections are the
     * engine's. Emptying the engine is what a switch to another one looks like.
     */
    public function test_a_build_the_engine_does_not_have_is_indexed_again(): void
    {
        $this->publish(['index.html' => 'ibis']);
        $this->index();
        $this->assertSame(1, app(Indexer::class)->indexProject($this->fixture->project)->buildsReused);

        DB::table('search_documents')->where('build_id', Uuid::toBytes($this->fixture->buildIdOf($this->version)))->delete();
        $this->assertSame([], $this->found('ibis'));

        $this->assertSame(0, Artisan::call('docup:search-index', ['--project' => $this->fixture->project->slug]));

        $this->assertSame(['/en/v1/'], $this->found('ibis'));
    }

    /** @param  array<string, string>  $pages  build-relative paths to the text of the page */
    private function publish(array $pages): void
    {
        $this->fixture->publish($this->version, $this->tree($pages));
    }

    /**
     * @param  array<string, string>  $pages
     * @return array<string, string>
     */
    private function tree(array $pages): array
    {
        $files = [];

        foreach ($pages as $path => $text) {
            $files['html/'.$path] = '<!doctype html><html><head><title>Page</title></head><body><main><p>'.$text.'</p></main></body></html>';
        }

        return $files + ['html/index.html' => '<!doctype html><html><body><main><p>Home.</p></main></body></html>'];
    }

    private function index(): void
    {
        app(Indexer::class)->indexProject($this->fixture->project);
    }

    /** @return list<string> the addresses an anonymous reader is given, sorted */
    private function found(string $term): array
    {
        $outcome = app(SearchQuery::class)->forMount($term, $this->fixture->mount('/'));
        $addresses = array_map(static fn (SearchResult $result): string => $result->href, $outcome->results);
        sort($addresses);

        return $addresses;
    }
}
