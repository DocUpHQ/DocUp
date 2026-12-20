<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Support;

use App\Knowledge\KnowledgeSections;
use App\Models\Build;
use App\Models\ProjectVersion;
use App\Search\ExtractedFrom;
use App\Search\SearchBuildIndex;
use App\Search\Section;
use App\Search\SectionBatch;
use App\Search\SectionExtractor;
use App\Support\Uuid;

/**
 * A page's knowledge sections, written straight into a version's published
 * build as the indexer would leave them (§8.24.9).
 *
 * For tests about who may read Markdown rather than how it is made: running
 * the hourly indexing pass needs committed search rows, and a test that only
 * asks "is this page's Markdown refused?" needs a page that has some. Written
 * through the store and the build index, the same two writes the indexer
 * makes, so a reader finds it exactly where it finds an indexed page.
 */
trait SeedsKnowledge
{
    /**
     * @param  string  $path  relative to the build's `html/` root
     * @return string the build, as UUID text
     */
    protected function seedKnowledge(ProjectVersion $version, string $path, string $markdown): string
    {
        $build = Build::withoutGlobalScopes()
            ->where('project_version_id', $version->id)
            ->orderByDesc('id')
            ->firstOrFail();

        $buildId = Uuid::toText($build->id);
        $index = app(SearchBuildIndex::class);
        $generation = $index->nextGenerationFor($buildId);

        $index->begin($buildId, $generation, SectionExtractor::VERSION);

        (new KnowledgeSections)->write(new SectionBatch(
            buildId: $buildId,
            buildGeneration: $generation,
            language: $version->language !== '' ? $version->language : 'en',
            extractedFrom: ExtractedFrom::Html,
            extractorVersion: SectionExtractor::VERSION,
            sections: [new Section(
                path: $path,
                anchor: null,
                title: 'Seeded',
                headingPath: '',
                pageTitle: 'Seeded',
                content: 'seeded',
                markdown: $markdown,
            )],
        ));

        $index->finish(buildIdText: $buildId, generation: $generation, extractedFrom: ExtractedFrom::Html, sections: 1, documents: 1, skipped: 0);

        return $buildId;
    }
}
