<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Search;

use App\Search\Engines\MeilisearchEngine;
use App\Search\SearchRefused;
use App\Search\SearchRejection;
use App\Search\SearchTransport;
use Tests\TestCase;

/**
 * 🛑 §8.16.8's "migration event": a changed filter set on an index that holds
 * documents is refused, not applied (RM-264).
 *
 * Changing Meilisearch's `filterableAttributes` forces a full reindex. So
 * {@see MeilisearchEngine::declareSettings()} applies
 * {@see MeilisearchEngine::FILTERABLE_ATTRIBUTES} by itself only where nothing
 * is lost: an empty index, or one that already declares the same set.
 * Anywhere else it refuses with {@see SearchRejection::FilterSetChanged}, and
 * the operator runs the reindex as an upgrade step.
 *
 * Driven against a stub of the engine's API, because the decision rests on
 * three of its answers — the index exists, the filter set it declares, the
 * documents it holds — and a stub gives each one directly.
 */
final class MeilisearchSettingsTest extends TestCase
{
    /** @var list<string> the method of every request the engine sent, in order */
    private array $sent = [];

    public function test_a_changed_filter_set_on_a_populated_index_is_refused(): void
    {
        try {
            $this->engineOver(['build_id', 'language'], documents: 12)->declareSettings();
            $this->fail('a changed filter set on an index holding documents was applied');
        } catch (SearchRefused $refused) {
            $this->assertSame(SearchRejection::FilterSetChanged, $refused->rejection);
        }

        // 🛑 Refused before the settings were written: the index still answers as it did.
        $this->assertNotContains('PATCH', $this->sent);
    }

    public function test_the_operator_may_allow_the_reindex(): void
    {
        $this->engineOver(['build_id', 'language'], documents: 12)->declareSettings(allowReindex: true);

        $this->assertContains('PATCH', $this->sent);
    }

    public function test_an_empty_index_takes_the_new_set_without_asking(): void
    {
        $this->engineOver(['build_id', 'language'], documents: 0)->declareSettings();

        $this->assertContains('PATCH', $this->sent);
    }

    /** The same set in another order is the same set, and asks for no reindex. */
    public function test_the_declared_set_in_any_order_is_not_a_change(): void
    {
        $this->engineOver(array_reverse(MeilisearchEngine::FILTERABLE_ATTRIBUTES), documents: 12)->declareSettings();

        $this->assertContains('PATCH', $this->sent);
    }

    /**
     * An engine over an index that exists, declares this filter set and holds
     * this many documents. Writes answer with a task that has already
     * finished, as Meilisearch's do once they are done (RM-647).
     *
     * @param  list<string>  $filterable
     */
    private function engineOver(array $filterable, int $documents): MeilisearchEngine
    {
        $record = function (string $method): void {
            $this->sent[] = $method;
        };

        return new MeilisearchEngine(new class($filterable, $documents, $record) implements SearchTransport
        {
            /**
             * @param  list<string>  $filterable
             * @param  \Closure(string): void  $record
             */
            public function __construct(
                private readonly array $filterable,
                private readonly int $documents,
                private readonly \Closure $record,
            ) {}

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
                ($this->record)($method);

                return match (true) {
                    $method === 'GET' && str_ends_with($path, '/settings/filterable-attributes') => ['status' => 200, 'body' => $this->filterable],
                    $method === 'GET' && str_ends_with($path, '/stats') => ['status' => 200, 'body' => ['numberOfDocuments' => $this->documents]],
                    str_starts_with($path, '/tasks/') => ['status' => 200, 'body' => ['status' => 'succeeded']],
                    $method !== 'GET' => ['status' => 202, 'body' => ['taskUid' => 1]],
                    default => ['status' => 200, 'body' => []],
                };
            }
        });
    }
}
