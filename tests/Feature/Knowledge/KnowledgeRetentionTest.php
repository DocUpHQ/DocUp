<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Knowledge;

use App\Knowledge\KnowledgeSections;
use App\Search\Indexer;
use App\Search\SearchRetention;
use App\Support\Uuid;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\CommitsSearchDocuments;
use Tests\TestCase;

/**
 * §10.10: `knowledge_sections` is "swept with its build's search documents",
 * and §8.24.9's sections are "produced for the same versions (§8.16.9)".
 *
 * The failure each case guards against is quiet: knowledge rows that outlive
 * their search documents are text an agent could still be served from a build
 * nothing publishes, and a sweep that took the live generation's would leave
 * an agent with nothing to read while search still answers.
 */
final class KnowledgeRetentionTest extends TestCase
{
    use CommitsSearchDocuments;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('artifacts');
        Cache::flush();
    }

    protected function tearDown(): void
    {
        $this->cleanUpCommittedSearchData();

        parent::tearDown();
    }

    public function test_a_superseded_builds_knowledge_is_swept_with_its_search_documents(): void
    {
        $fixture = $this->searchFixture('know-ret');
        $version = $fixture->version('v1');

        $fixture->publish($version, ['html/index.html' => $this->page('firstknowword')]);
        $fixture->channels(default: $version, stable: $version, latest: $version);
        app(Indexer::class)->indexProject($fixture->project);
        $first = Uuid::toBytes($fixture->buildIdOf($version));

        $this->assertGreaterThan(0, DB::table('knowledge_sections')->where('build_id', $first)->count());

        $fixture->publish($version, ['html/index.html' => $this->page('secondknowword')]);
        app(Indexer::class)->indexProject($fixture->project);
        $second = Uuid::toBytes($fixture->buildIdOf($version));

        // Past the grace a freshly closed generation has (RM-796, B27-4).
        $this->travel(7)->hours();
        app(SearchRetention::class)->sweep();

        $this->assertSame(0, DB::table('search_documents')->where('build_id', $first)->count());
        $this->assertSame(0, DB::table('knowledge_sections')->where('build_id', $first)->count(), 'gone with its search documents');

        $live = DB::table('knowledge_sections')->where('build_id', $second)->pluck('markdown')->all();
        $this->assertNotSame([], $live, 'the live build keeps its knowledge');
        $this->assertStringContainsString('secondknowword', implode("\n", $live));
    }

    public function test_a_forced_reindex_replaces_a_builds_knowledge_generation(): void
    {
        $fixture = $this->searchFixture('know-gen');
        $version = $fixture->version('v1');

        $fixture->publish($version, ['html/index.html' => $this->page('genknowword')]);
        $fixture->channels(default: $version, stable: $version, latest: $version);
        app(Indexer::class)->indexProject($fixture->project);
        $build = Uuid::toBytes($fixture->buildIdOf($version));
        $before = DB::table('knowledge_sections')->where('build_id', $build)->distinct()->pluck('build_generation')->all();

        app(Indexer::class)->indexProject($fixture->project, force: true);
        app(SearchRetention::class)->sweep();

        $after = DB::table('knowledge_sections')->where('build_id', $build)->distinct()->pluck('build_generation')->all();

        $this->assertCount(1, $before);
        $this->assertCount(1, $after, 'one generation of knowledge at a time');
        $this->assertNotSame($before, $after, 'and it is the new one');
        $this->assertSame(
            DB::table('search_documents')->where('build_id', $build)->distinct()->pluck('build_generation')->all(),
            $after,
            'the same generation search serves',
        );
    }

    public function test_the_knowledge_delete_is_batched(): void
    {
        $build = Uuid::v7();
        $rows = [];

        for ($i = 0; $i < KnowledgeSections::DELETE_BATCH * 2 + 5; $i++) {
            $rows[] = [
                'id' => Uuid::v7(), 'build_id' => $build, 'build_generation' => 7, 'path' => 'p'.$i.'.html',
                'markdown' => 'x', 'source' => 'html', 'extractor_version' => 2,
            ];
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('knowledge_sections')->insert($chunk);
        }

        $deletes = 0;
        DB::listen(static function (QueryExecuted $query) use (&$deletes): void {
            if (str_starts_with(strtolower(ltrim($query->sql)), 'delete from `knowledge_sections`')) {
                $deletes++;
            }
        });

        $removed = (new KnowledgeSections)->forget(Uuid::toText($build), 7);

        $this->assertSame(KnowledgeSections::DELETE_BATCH * 2 + 5, $removed);
        $this->assertSame(3, $deletes, 'three bounded statements, not one unbounded one');
        $this->assertSame(0, DB::table('knowledge_sections')->where('build_id', $build)->count());
    }

    private function page(string $word): string
    {
        return '<html><body><main><h1 id="top">Title</h1><p>Body with '.$word.'.</p></main></body></html>';
    }
}
