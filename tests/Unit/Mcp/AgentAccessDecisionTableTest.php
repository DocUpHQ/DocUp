<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Unit\Mcp;

use App\Access\DecisionTable;
use App\Access\EffectiveAccess;
use App\Mcp\AgentAccess;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Access\DecisionTableTest;

/**
 * 🛑 §8.24.7's agent channel on §12.3's generated decision table.
 *
 * For every one of the table's cases and every pair of §8.24.1's settings,
 * an agent's outcome is the reader's outcome AND exposure: never more than
 * the reader, and nothing at all from a project agents may not see. The
 * reader's outcome comes from the real kernel; the exposure expectation is
 * written below from §8.24.1's wording rather than read back from
 * {@see AgentAccess::exposed()}, so the two cannot agree by construction.
 *
 * Unit, for the reason {@see DecisionTableTest} gives:
 * `EffectiveAccess` is pure, and only purity lets every case run.
 */
final class AgentAccessDecisionTableTest extends TestCase
{
    private const array ORGANISATION = ['off', 'opt_in', 'opt_out'];

    private const array PROJECT = ['inherit', 'exposed', 'hidden'];

    public function test_an_agent_reads_exactly_what_its_reader_reads_of_an_exposed_project(): void
    {
        $driven = 0;
        $wrong = [];
        $admitted = 0;

        foreach (DecisionTable::cases() as $case) {
            $readerMayRead = EffectiveAccess::decide(DecisionTable::requestFor($case))->allowed;

            foreach (self::ORGANISATION as $organisation) {
                foreach (self::PROJECT as $project) {
                    $driven++;
                    $expected = self::exposedBySpecification($organisation, $project) && $case['allowed'];
                    $actual = AgentAccess::admits($organisation, $project, $readerMayRead);
                    $admitted += $actual ? 1 : 0;

                    if ($actual !== $expected && count($wrong) < 20) {
                        $wrong[] = sprintf('case %d, %s/%s: expected %s', $case['case'], $organisation, $project, $expected ? 'allow' : 'deny');
                    }
                }
            }
        }

        $this->assertSame(DecisionTable::count() * 9, $driven, 'every case under every pair of settings');
        $this->assertSame([], $wrong, implode("\n", $wrong));
        $this->assertGreaterThan(0, $admitted, 'a sweep that admits nothing proves nothing');
    }

    /**
     * §8.24.1, as worded: `off` exposes nothing; `opt_in` exposes what a
     * project marks `exposed`; `opt_out` exposes everything not marked
     * `hidden`.
     */
    private static function exposedBySpecification(string $organisation, string $project): bool
    {
        if ($organisation === 'off') {
            return false;
        }

        if ($organisation === 'opt_in') {
            return $project === 'exposed';
        }

        return $project !== 'hidden';
    }
}
