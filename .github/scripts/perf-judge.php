<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

/*
|------------------------------------------------------------------------------
| The performance job's verdict on `docup:perf:measure --json` (SPEC 9.2)
|------------------------------------------------------------------------------
| RM-148 and RM-203: §9.2's resolution and authorisation figures existed only
| in the build log, hand-run once. `perf.yml` now seeds §9.2's scale on a
| clean runner, measures, and hands the output to this script. The script
| decides, and writes the figures to the job summary, where they are kept
| with the run.
|
| It fails when:
| - a budget is breached;
| - a row was measured with no samples;
| - any budget's row, or any search band, is missing;
| - the output holds no JSON.
| A figure nobody measured must not read as a pass.
|
| 🛑 No breach is excused today. A breach the maintainer has decided to live
| with for a while goes in KNOWN_BREACHES, naming its ticket: it is then a
| warning and does not fail the run. A ratchet: when a known breach stops
| breaching, the run FAILS until its entry is deleted, so the exception
| cannot outlive the problem it excuses.
|
| Usage in CI:
|   php .github/scripts/perf-judge.php <measure output> <summary file>
*/

final class PerfJudge
{
    /**
     * Budgets known to be breached, keyed by the row-name prefix, with the
     * ticket and the specification section that record the decision.
     *
     * 🛑 An entry here is a recorded failure, not a lowered budget. The
     * budget itself lives in PerfMeasureCommand::BUDGETS and is §9.2's.
     *
     * @var array<string, string>
     */
    public const array KNOWN_BREACHES = [];

    /** The rows every run must carry by name; search is checked by its band prefix. */
    private const array REQUIRED = ['resolution', 'authorisation', 'manifest', 'permission', 'mcp_fetch', 'mcp_token'];

    /**
     * The JSON object `docup:perf:measure --json` prints last.
     *
     * The command prints detail lines (the search scope) before the JSON
     * and, on a breach, its verdict after it. So the object is read from the
     * first line that is exactly `{` to the next line that is exactly `}`:
     * pretty-printed, those are its own braces and nothing nested's.
     *
     * @param  string  $output  the command's standard output
     * @return array<string, array{samples: int, p50: float, p95: float, p99: float, max: float, budget: float, gated: 'p95'|'p99'}>
     *
     * @throws RuntimeException when the output holds no JSON object, or a row lacks a figure
     */
    public static function parse(string $output): array
    {
        $lines = array_map('rtrim', preg_split('/\R/u', $output) ?: []);
        $start = array_search('{', $lines, true);
        $end = $start === false ? false : array_search('}', array_slice($lines, (int) $start, null, true), true);

        if ($start === false || $end === false) {
            throw new RuntimeException('the measurement printed no JSON object');
        }

        $decoded = json_decode(implode("\n", array_slice($lines, (int) $start, (int) $end - (int) $start + 1)), true, 16, JSON_THROW_ON_ERROR);

        if (! is_array($decoded) || $decoded === []) {
            throw new RuntimeException('the measurement printed an empty result');
        }

        $rows = [];

        foreach ($decoded as $name => $row) {
            foreach (['samples', 'p50', 'p95', 'p99', 'max', 'budget'] as $field) {
                if (! is_array($row) || ! is_numeric($row[$field] ?? null)) {
                    throw new RuntimeException("row `{$name}` has no {$field}");
                }
            }

            // A row is judged at its stated percentile (§9.2 gives the
            // manifest budget as p99), and p95 where it states none.
            $gated = $row['gated'] ?? 'p95';

            if ($gated !== 'p95' && $gated !== 'p99') {
                throw new RuntimeException("row `{$name}` is gated at an unknown percentile");
            }

            $rows[(string) $name] = [
                'gated' => $gated,
                'samples' => (int) $row['samples'],
                'p50' => (float) $row['p50'],
                'p95' => (float) $row['p95'],
                'p99' => (float) $row['p99'],
                'max' => (float) $row['max'],
                'budget' => (float) $row['budget'],
            ];
        }

        return $rows;
    }

    /**
     * Judge the rows against their budgets and the known breaches.
     *
     * @param  array<string, array{samples: int, p50: float, p95: float, p99: float, max: float, budget: float, gated: 'p95'|'p99'}>  $rows
     * @param  array<string, string>  $known  KNOWN_BREACHES, or a test's own
     * @return array{failures: list<string>, warnings: list<string>}
     */
    public static function judge(array $rows, array $known = self::KNOWN_BREACHES): array
    {
        $failures = [];
        $warnings = [];

        foreach (self::REQUIRED as $name) {
            if (! isset($rows[$name])) {
                $failures[] = "{$name} was not measured";
            }
        }

        // §9.2 gives search two budgets, each measured by its own bands, and
        // an agent's search the same two plus 20 ms.
        foreach (['search', 'search_common', 'mcp_search', 'mcp_search_common'] as $budget) {
            if (array_filter(array_keys($rows), static fn (string $name): bool => str_starts_with($name, $budget.': ')) === []) {
                $failures[] = "no {$budget} band was measured";
            }
        }

        foreach ($known as $prefix => $reason) {
            $matching = array_filter($rows, static fn (string $name): bool => str_starts_with($name, $prefix), ARRAY_FILTER_USE_KEY);
            $breaching = array_filter($matching, static fn (array $row): bool => $row[$row['gated']] > $row['budget']);

            if ($matching !== [] && $breaching === []) {
                $failures[] = "every `{$prefix}` row now meets its budget: delete its KNOWN_BREACHES entry ({$reason})";
            }
        }

        foreach ($rows as $name => $row) {
            if ($row['samples'] <= 0) {
                $failures[] = "{$name} has no samples, so its figure was never measured";

                continue;
            }

            if ($row[$row['gated']] <= $row['budget']) {
                continue;
            }

            $breach = sprintf('%s %s %s, budget %s', $name, $row['gated'], self::ms($row[$row['gated']]), self::ms($row['budget']));
            $reason = self::knownReason($name, $known);

            if ($reason === null) {
                $failures[] = $breach;
            } else {
                $warnings[] = "{$breach}: known breach, {$reason}";
            }
        }

        return ['failures' => $failures, 'warnings' => $warnings];
    }

    /**
     * The figures as a Markdown table, for the job summary.
     *
     * @param  array<string, array{samples: int, p50: float, p95: float, p99: float, max: float, budget: float, gated: 'p95'|'p99'}>  $rows
     */
    public static function summary(array $rows): string
    {
        $out = "| Measurement | Samples | p50 | p95 | p99 | max | Budget | |\n|---|--:|--:|--:|--:|--:|--:|---|\n";

        foreach ($rows as $name => $row) {
            $out .= sprintf(
                "| %s | %d | %s | %s | %s | %s | %s | %s |\n",
                $name,
                $row['samples'],
                self::ms($row['p50']),
                self::ms($row['p95']),
                self::ms($row['p99']),
                self::ms($row['max']),
                $row['gated'].' < '.self::ms($row['budget']),
                $row[$row['gated']] <= $row['budget'] ? 'within' : 'OVER',
            );
        }

        return $out;
    }

    /** @param  array<string, string>  $known */
    private static function knownReason(string $name, array $known): ?string
    {
        foreach ($known as $prefix => $reason) {
            if (str_starts_with($name, $prefix)) {
                return $reason;
            }
        }

        return null;
    }

    private static function ms(float $seconds): string
    {
        return sprintf('%.3f ms', $seconds * 1000);
    }
}

if (PHP_SAPI === 'cli' && isset($argv) && realpath($argv[0]) === __FILE__) {
    [, $outputFile, $summaryFile] = $argv + [null, null, null];

    if (! is_string($outputFile) || ! is_string($summaryFile)) {
        fwrite(STDERR, "usage: perf-judge.php <measure output> <summary file>\n");
        exit(2);
    }

    try {
        $rows = PerfJudge::parse((string) file_get_contents($outputFile));
    } catch (Throwable $e) {
        echo "::error::{$e->getMessage()}\n";
        exit(1);
    }

    $verdict = PerfJudge::judge($rows);
    file_put_contents($summaryFile, "## §9.2 budgets at §9.2's scale\n\n".PerfJudge::summary($rows), FILE_APPEND);

    foreach ($verdict['warnings'] as $warning) {
        echo "::warning::{$warning}\n";
    }

    foreach ($verdict['failures'] as $failure) {
        echo "::error::{$failure}\n";
    }

    exit($verdict['failures'] === [] ? 0 : 1);
}
