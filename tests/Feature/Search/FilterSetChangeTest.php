<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Search;

use App\Search\Engines\MeilisearchEngine;
use App\Search\SearchEngine;
use App\Search\SearchTransport;
use Illuminate\Testing\PendingCommand;
use Tests\TestCase;

/**
 * §8.16.8's "migration event", which the operator now has a way to accept
 * (RM-151).
 *
 * `MeilisearchEngine::declareSettings()` refuses to rewrite a populated
 * index's filterable set unless told to, and nothing ever told it to. The
 * search guide promised the operator could "reindex deliberately". The
 * refusal was real, but no command performed the deliberate reindex. These
 * tests drive the command against a scripted engine holding a populated index
 * whose filterable set differs from the one this release declares.
 */
final class FilterSetChangeTest extends TestCase
{
    /** @var list<array{string, string, array<array-key, mixed>|null}> */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();

        $sent = &$this->sent;

        $transport = new class($sent) implements SearchTransport
        {
            /** @param list<array{string, string, array<array-key, mixed>|null}> $sent */
            public function __construct(private array &$sent) {}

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
                $this->sent[] = [$method, $path, $payload];

                return match (true) {
                    // A populated index from an older release, declaring one filter.
                    $path === '/indexes/docup_search' => ['status' => 200, 'body' => ['uid' => 'docup_search']],
                    str_ends_with($path, '/settings/filterable-attributes') => ['status' => 200, 'body' => ['project_id']],
                    str_ends_with($path, '/stats') => ['status' => 200, 'body' => ['numberOfDocuments' => 12]],
                    // An accepted write is a task, and the task finishes (RM-647).
                    $method === 'PATCH' => ['status' => 202, 'body' => ['taskUid' => 1]],
                    str_starts_with($path, '/tasks/') => ['status' => 200, 'body' => ['status' => 'succeeded']],
                    // Unreachable after the settings, so the pass stops before indexing.
                    default => ['status' => 503, 'body' => []],
                };
            }
        };

        config()->set('docup.search.meilisearch.index', 'docup_search');
        $this->app->instance(SearchEngine::class, new MeilisearchEngine($transport));
    }

    /** Without the flag the change is refused, and the index is left alone. */
    public function test_a_changed_filter_set_is_refused_without_the_flag(): void
    {
        /** @var PendingCommand $command */
        $command = $this->artisan('docup:search-index');
        $command->expectsOutputToContain('search.filter_set_changed');
        $command->expectsOutputToContain('run again with --accept-filter-change to reindex deliberately');
        $command->expectsOutputToContain('re-extract every build: no');
        $command->assertFailed();
        $command->run();

        $this->assertSame([], $this->patches());
    }

    /** With it, the full v1 set is declared over the old one. */
    public function test_the_flag_declares_the_new_set(): void
    {
        /** @var PendingCommand $command */
        $command = $this->artisan('docup:search-index', ['--accept-filter-change' => true]);
        $command->doesntExpectOutputToContain('search.filter_set_changed');
        // Documents indexed before the change lack the new attribute.
        $command->expectsOutputToContain('re-extract every build: yes');
        $command->run();

        $patches = $this->patches();

        $this->assertCount(1, $patches);
        $this->assertSame(MeilisearchEngine::FILTERABLE_ATTRIBUTES, $patches[0]['filterableAttributes'] ?? null);
    }

    /** `--force` alone re-extracts, and does not accept a filter change. */
    public function test_force_alone_re_extracts_and_still_refuses_the_change(): void
    {
        /** @var PendingCommand $command */
        $command = $this->artisan('docup:search-index', ['--force' => true]);
        $command->expectsOutputToContain('re-extract every build: yes');
        $command->expectsOutputToContain('search.filter_set_changed');
        $command->assertFailed();
        $command->run();

        $this->assertSame([], $this->patches());
    }

    /** @return list<array<array-key, mixed>> */
    private function patches(): array
    {
        $patches = [];

        foreach ($this->sent as [$method, , $payload]) {
            if ($method === 'PATCH') {
                $patches[] = $payload ?? [];
            }
        }

        return $patches;
    }
}
