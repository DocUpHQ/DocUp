<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Knowledge;

use App\Search\SectionBatch;
use App\Support\Uuid;
use Illuminate\Support\Facades\DB;

/**
 * §8.24.9's knowledge sections: the one writer and the one sweeper of
 * `knowledge_sections`.
 *
 * 🛑 The indexer writes here in the same batch it hands the search engine, so
 * a build's knowledge and search sections are written together, one to one,
 * under the same generation. Whatever the search driver — the MySQL FULLTEXT
 * table or Meilisearch — knowledge text lives in the database, because
 * §8.24.6 serves it from there and from nowhere else. An architecture test
 * holds this class as the table's only writer.
 */
final readonly class KnowledgeSections
{
    /** Rows per delete statement, as the search sweep batches its own. */
    public const int DELETE_BATCH = 1_000;

    /**
     * Write one batch of sections.
     *
     * An upsert on the (build, generation, path, anchor) key, exactly as
     * `MysqlFulltextEngine::writeSections()` writes `search_documents`: a pass
     * that died halfway re-runs idempotently, and two sections with one
     * anchor resolve to the same survivor in both tables.
     */
    public function write(SectionBatch $batch): void
    {
        if ($batch->isEmpty()) {
            return;
        }

        $buildKey = Uuid::tryToBytes($batch->buildId) ?? str_repeat("\xff", 16);
        $now = now();
        $rows = [];

        foreach ($batch->sections as $section) {
            $rows[] = [
                'id' => Uuid::v7(),
                'build_id' => $buildKey,
                'build_generation' => $batch->buildGeneration,
                'language' => $batch->language,
                'path' => $section->path,
                'anchor' => $section->anchor,
                'title' => mb_substr($section->title, 0, 512),
                'heading_path' => mb_substr($section->headingPath, 0, 1024),
                'page_title' => mb_substr($section->pageTitle, 0, 512),
                'markdown' => $section->markdown,
                'position' => $section->position,
                'source' => $batch->extractedFrom->value,
                'extractor_version' => $batch->extractorVersion,
                'removed_code_points' => $section->removedCodePoints,
                'flagged_code_points' => $section->flaggedCodePoints,
                'created_at' => $now,
            ];
        }

        DB::table('knowledge_sections')->upsert(
            $rows,
            ['build_id', 'build_generation', 'path', 'anchor'],
            [
                'language', 'title', 'heading_path', 'page_title', 'markdown', 'position',
                'source', 'extractor_version', 'removed_code_points', 'flagged_code_points',
            ],
        );
    }

    /**
     * Delete one (build, generation)'s sections, in batches.
     *
     * @return int how many rows went
     */
    public function forget(string $buildId, int $buildGeneration): int
    {
        $key = Uuid::tryToBytes($buildId) ?? str_repeat("\xff", 16);
        $removed = 0;

        do {
            $deleted = DB::table('knowledge_sections')
                ->where('build_id', $key)
                ->where('build_generation', $buildGeneration)
                ->limit(self::DELETE_BATCH)
                ->delete();

            $removed += $deleted;
        } while ($deleted >= self::DELETE_BATCH);

        return $removed;
    }
}
