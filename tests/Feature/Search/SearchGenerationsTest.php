<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Search;

use App\Search\SearchGenerations;
use App\Support\Uuid;
use Tests\TestCase;

/**
 * 🛑 §8.12.21's generations, for a project that is not there.
 *
 * The caller holds a routing snapshot naming the project, so a missing row
 * means it was deleted between that load and this read. Its search index is
 * then the last thing that should still answer.
 */
final class SearchGenerationsTest extends TestCase
{
    public function test_a_project_that_is_not_there_reads_as_never_indexed(): void
    {
        $generations = SearchGenerations::forProject(Uuid::v7());

        $this->assertSame(0, $generations->searchGeneration);
        $this->assertSame(0, $generations->searchPolicyGeneration);
        $this->assertSame(0, $generations->policyGeneration);
        $this->assertFalse($generations->isIndexed());
        $this->assertFalse($generations->lagsPolicy());
    }

    /** Read together, a missing project still answers for itself, and closed. */
    public function test_several_projects_are_read_at_once_and_a_missing_one_is_never_indexed(): void
    {
        $missing = [Uuid::v7(), Uuid::v7()];
        $generations = SearchGenerations::forProjects($missing);

        $this->assertSame($missing, array_keys($generations));
        $this->assertFalse($generations[$missing[0]]->isIndexed());
        $this->assertFalse($generations[$missing[1]]->isIndexed());
        $this->assertSame([], SearchGenerations::forProjects([]));
    }

    /** Generation 1 is the first live index; the comparison is strict. */
    public function test_the_first_generation_is_indexed(): void
    {
        $this->assertTrue((new SearchGenerations(1, 1, 1))->isIndexed());
        $this->assertFalse((new SearchGenerations(0, 1, 1))->isIndexed());
        $this->assertTrue((new SearchGenerations(1, 1, 2))->lagsPolicy());
        $this->assertFalse((new SearchGenerations(1, 2, 1))->lagsPolicy());
    }
}
