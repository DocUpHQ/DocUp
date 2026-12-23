<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Search;

use App\Auth\AccessLevel;
use App\Search\Engines\MeilisearchEngine;
use App\Search\ScopeFact;
use App\Search\SearchTransport;
use App\Support\Uuid;
use Tests\TestCase;

/**
 * §8.16.8's filter arrays reach every section of a large build.
 *
 * 🛑 They were paged through a search, whose offset stops at Meilisearch's
 * `maxTotalHits`, 1,000 by default: the second page came back empty, and
 * every section after a build's first thousand kept empty project, version
 * and scope arrays (RM-795, B27-12). Paged through `documents/fetch` now,
 * which has no cap; the fake below answers as Meilisearch does, and gives a
 * search nothing past the cap.
 */
final class MeilisearchFilterArraysTest extends TestCase
{
    public function test_every_section_of_a_large_build_gets_its_filter_values(): void
    {
        $updated = [];
        $transport = new class($updated) implements SearchTransport
        {
            /** @param array<string, list<string>> $updated */
            public function __construct(private array &$updated) {}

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
                $offset = is_int($payload['offset'] ?? null) ? $payload['offset'] : 0;
                $limit = is_int($payload['limit'] ?? null) ? $payload['limit'] : 20;
                $page = static fn (int $cap): array => array_map(
                    static fn (int $i): array => ['id' => 'section-'.$i],
                    $offset >= min($cap, 1500) ? [] : range($offset, min($offset + $limit, $cap, 1500) - 1),
                );

                if ($method === 'PUT' && is_array($payload)) {
                    foreach ($payload as $document) {
                        if (is_array($document) && is_string($document['id'] ?? null) && is_array($document['projects'] ?? null)) {
                            $this->updated[$document['id']] = array_values(array_filter($document['projects'], is_string(...)));
                        }
                    }

                    return ['status' => 202, 'body' => ['taskUid' => 1]];
                }

                return match (true) {
                    str_ends_with($path, '/documents/fetch') => ['status' => 200, 'body' => ['results' => $page(PHP_INT_MAX)]],
                    // A search stops at maxTotalHits, as Meilisearch's does.
                    str_ends_with($path, '/search') => ['status' => 200, 'body' => ['hits' => $page(1000)]],
                    str_starts_with($path, '/tasks/') => ['status' => 200, 'body' => ['status' => 'succeeded']],
                    default => ['status' => 200, 'body' => []],
                };
            }
        };

        config()->set('docup.search.meilisearch.index', 'docup_search');
        $build = Uuid::toText(Uuid::v7());

        (new MeilisearchEngine($transport))->declareFilters($build, 1, [new ScopeFact(
            projectId: Uuid::toText(Uuid::v7()),
            projectSlug: 'handbook',
            versionId: Uuid::toText(Uuid::v7()),
            versionSlug: 'latest',
            manifestId: null,
            buildId: $build,
            buildGeneration: 1,
            language: 'en',
            scope: AccessLevel::Public,
            minAccess: null,
            channel: 'latest',
        )]);

        $this->assertCount(1500, $updated, 'sections past the first thousand kept empty filter arrays');
        $this->assertSame(['handbook'], $updated['section-1499'] ?? null);
    }
}
