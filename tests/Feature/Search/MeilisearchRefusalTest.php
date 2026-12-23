<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Search;

use App\Auth\AccessLevel;
use App\Search\AuthorisedScope;
use App\Search\Engines\MeilisearchEngine;
use App\Search\ExtractedFrom;
use App\Search\ParsedQuery;
use App\Search\ScopeFact;
use App\Search\SearchRefused;
use App\Search\SearchTransport;
use App\Search\Section;
use App\Search\SectionBatch;
use App\Support\Uuid;
use Tests\TestCase;

/**
 * 🛑 A refusal from Meilisearch is a refusal, never success or "no results".
 *
 * RM-647 (§8.16.7): a write the engine refused with 401, 403 or 413 carried no
 * task, and was taken as done, so the build was marked indexed for good.
 * RM-648 (§8.16.1): a search the engine refused was read as no hits, so
 * readers saw "0 results" and each was recorded as a zero-result search.
 */
final class MeilisearchRefusalTest extends TestCase
{
    public function test_a_refused_write_throws(): void
    {
        $engine = $this->engineAnswering(403);
        $build = Uuid::toText(Uuid::v7());

        $this->expectException(SearchRefused::class);

        $engine->writeSections(new SectionBatch(
            buildId: $build,
            buildGeneration: 1,
            language: 'en',
            extractedFrom: ExtractedFrom::Html,
            extractorVersion: 1,
            sections: [new Section(path: 'index.html', anchor: null, title: 'Guide', headingPath: '', pageTitle: 'Guide', content: 'words')],
        ));
    }

    public function test_a_refused_search_throws_rather_than_answering_nothing(): void
    {
        $engine = $this->engineAnswering(400);
        $build = Uuid::toText(Uuid::v7());

        $this->expectException(SearchRefused::class);

        $engine->search(
            new ParsedQuery(terms: ['guide'], phrases: [], scopes: [], raw: 'guide'),
            new AuthorisedScope([new ScopeFact(
                projectId: Uuid::toText(Uuid::v7()),
                projectSlug: 'engine',
                versionId: Uuid::toText(Uuid::v7()),
                versionSlug: 'latest',
                manifestId: null,
                buildId: $build,
                buildGeneration: 1,
                language: 'en',
                scope: AccessLevel::Public,
                minAccess: null,
                channel: 'latest',
            )]),
            10,
        );
    }

    /** An engine whose every request but the health check answers with this status and no task. */
    private function engineAnswering(int $status): MeilisearchEngine
    {
        config()->set('docup.search.meilisearch.index', 'docup_search');

        return new MeilisearchEngine(new class($status) implements SearchTransport
        {
            public function __construct(private readonly int $status) {}

            public function isConfigured(): bool
            {
                return true;
            }

            /**
             * @param  array<array-key, mixed>|null  $payload
             * @return array{status: int, body: array<array-key, mixed>}
             */
            public function send(string $method, string $path, ?array $payload = null): array
            {
                return $path === '/health'
                    ? ['status' => 200, 'body' => ['status' => 'available']]
                    : ['status' => $this->status, 'body' => ['message' => 'refused']];
            }
        });
    }
}
