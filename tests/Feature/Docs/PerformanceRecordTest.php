<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Docs;

use App\Console\Commands\PerfMeasureCommand;
use Tests\TestCase;

/**
 * The operator guide's "Performance, as measured" section (RM-148, D2-16).
 *
 * The review found §9.2's figures "not recorded in the repository": they lived
 * in a gitignored build log. The guide now records the last measured run. These
 * tests keep that record in step with the command that produces it, so a budget
 * added to, retuned in or removed from `PerfMeasureCommand` cannot leave the
 * guide stating a different one.
 */
final class PerformanceRecordTest extends TestCase
{
    private function section(): string
    {
        $page = (string) file_get_contents(base_path('docs/operator/docs/operations.md'));
        $start = strpos($page, "## Performance, as measured\n");
        $this->assertNotFalse($start, 'operations.md has no "Performance, as measured" section');

        $end = strpos($page, "\n## ", $start + 1);

        return substr($page, $start, $end === false ? null : $end - $start);
    }

    /**
     * Every budget the command measures has a row, at the command's limit and
     * the command's percentile.
     */
    public function test_every_measured_budget_has_a_row_at_the_commands_limit(): void
    {
        $section = $this->section();
        $class = new \ReflectionClass(PerfMeasureCommand::class);

        /** @var array<string, float> $budgets */
        $budgets = $class->getConstant('BUDGETS');
        /** @var array<string, string> $gated */
        $gated = $class->getConstant('GATED');

        $this->assertNotEmpty($budgets);

        foreach ($budgets as $name => $seconds) {
            $limit = sprintf('%s < %s ms', $gated[$name] ?? 'p95', rtrim(rtrim(sprintf('%.3f', $seconds * 1000), '0'), '.'));

            $this->assertStringContainsString(
                "| `{$name}` | {$limit} | `docup:perf:measure` |",
                $section,
                "the guide must record {$name} at the command's own limit, {$limit}",
            );
        }
    }

    /** The guide says no more budgets are measured by the command than the command measures. */
    public function test_the_guide_names_no_budget_the_command_does_not_measure(): void
    {
        preg_match_all('/^\| `([a-z]+)` \| [^|]+ \| `docup:perf:measure` \|/m', $this->section(), $rows);

        /** @var array<string, float> $budgets */
        $budgets = (new \ReflectionClass(PerfMeasureCommand::class))->getConstant('BUDGETS');

        $this->assertSame(array_keys($budgets), $rows[1]);
    }

    /**
     * The byte handoff is recorded as the edge job's, at 500 MB under a limit
     * the script enforces, and the search breach is stated as one.
     */
    public function test_the_handoff_and_the_search_breach_are_stated_as_they_are(): void
    {
        $section = $this->section();

        $this->assertStringContainsString('| byte handoff | PHP memory flat | `deploy/verify-edge.sh` | 500 MB under a 128M limit', $section);
        $this->assertStringContainsString('LARGE_MB="${EDGE_LARGE_MB:-500}"', (string) file_get_contents(base_path('deploy/verify-edge.sh')));
        $this->assertMatchesRegularExpression('/\| `search` \| p95 < 200 ms \| `docup:perf:measure` \| [^|]*\*\*over\*\* \|/', $section);
    }
}
