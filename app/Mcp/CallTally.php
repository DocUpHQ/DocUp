<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Mcp;

use App\Analytics\AnalyticsTarget;

/**
 * What one MCP call turned out to touch, for §8.24.14's rollups.
 *
 * A tool notes it here while it answers and the controller hands it to
 * {@see AgentUsage} afterwards, so a tool stays a read. 🛑 A project is noted
 * only once the reader's access to it is settled: a refused call names none,
 * or the usage page would confirm to an administrator of one project that
 * another exists.
 */
final class CallTally
{
    /** @var array<string, true> raw project ids */
    private array $projects = [];

    private int $results = 0;

    private ?string $query = null;

    /** @var list<array{target: AnalyticsTarget, results: int}> */
    private array $searched = [];

    /**
     * This call covered these projects.
     *
     * @param  string  ...$projectIds  raw 16 bytes each
     */
    public function about(string ...$projectIds): void
    {
        foreach ($projectIds as $projectId) {
            $this->projects[$projectId] = true;
        }
    }

    /** This call returned this many results. */
    public function found(int $results): void
    {
        $this->results = max(0, $results);
    }

    /**
     * This call was a search, of these projects.
     *
     * @param  string  $query  as the agent sent it; redacted before it is stored
     * @param  list<array{target: AnalyticsTarget, results: int}>  $searched
     */
    public function searched(string $query, array $searched): void
    {
        $this->query = $query;
        $this->searched = $searched;
    }

    /** The one project the call was about, raw 16 bytes; null when it covered several, or none. */
    public function projectId(): ?string
    {
        // PHP turns an all-digit array key into an integer; 16 raw bytes can be sixteen digits.
        return count($this->projects) === 1 ? (string) array_key_first($this->projects) : null;
    }

    /** How many results the call returned. */
    public function results(): int
    {
        return $this->results;
    }

    /** What was searched for, or null when the call was not a search's first page. */
    public function query(): ?string
    {
        return $this->query;
    }

    /** @return list<array{target: AnalyticsTarget, results: int}> the projects searched */
    public function searches(): array
    {
        return $this->searched;
    }
}
