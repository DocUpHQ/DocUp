<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

/*
|------------------------------------------------------------------------------
| The mutation gate's score, over the changed executable lines (SPEC 9.4)
|------------------------------------------------------------------------------
| SPEC 9.4 asks for "a mutation score ≥75% on changed domain code". Until
| RM-28 the gate handed `--min` to Pest, and Pest scores every mutant in
| a class. Two things followed, and the maintainer decided both on
| 2026-12-13 (RM-28, Proposals A and C; SPEC 9.4 amended in place):
|
|   A. A mutant on a constant, an enum case or a property default can never
|      be killed or even reached: no coverage driver records those lines
|      (mutation-uncovered.php says why). `DecisionTable`'s tables alone
|      held the Access group near 62%, whatever the tests did. Those mutants
|      are left out of the score and listed beside it.
|
|   C. A one-line change to a 1,500-line class carried the whole class's
|      score, so a pull request could fail on code it never touched, and
|      pass with an untested change hidden in a well-tested class. The
|      score is computed over the lines the diff added or changed, and the
|      class score is reported beside it.
|
| The uncovered count is taken over the same lines: an uncovered mutant on
| a changed executable line fails the gate. Outside them it is listed.
|
| A mutant is killed when Pest reports it tested or timed out, as in Pest's
| own score. Equivalent mutants are not exempted: they count as not killed.
|
| 🛑 Fails closed. A log with no mutant in it, or a mutant line before any
| file header, is an error. With no base (a new branch, a manual run) there
| is no diff, so every executable line is scored: an absent diff makes the
| gate stricter, never looser. A diff that git cannot compute is an error.
|
| Usage in CI:
|   php .github/scripts/mutation-score.php <log> <base, or empty> <min score> <max uncovered>
*/

require_once __DIR__.'/mutation-uncovered.php';
require_once __DIR__.'/gate-scope.php';

final class MutationScore
{
    /**
     * Every mutant in a Pest mutation log, in the order Pest ran them.
     *
     * Pest prints each mutant once, as `✓` (tested), `⨯` (untested), `-`
     * (uncovered) or `t` (timed out) and `Line N: Mutator`, under a `RUN
     * <path>` header for its file. A file whose header appears again is a
     * repeated print, and its second section is not counted twice.
     *
     * 🛑 The count is checked against Pest's own `Mutations:` summary. A
     * symbol this parser does not know would otherwise drop mutants
     * silently and raise the score: the first version read `x` for
     * untested, and scored a 80% class at 97%.
     *
     * @param  string  $log  the output of `pest --mutate` with colours off
     * @return list<array{path: string, line: int, mutator: string, result: 'killed'|'untested'|'uncovered'}>
     *
     * @throws RuntimeException when a mutant line comes before any file header, the log has no summary, or the count differs from it
     */
    public static function parse(string $log): array
    {
        $mutants = [];
        $path = null;
        $seen = [];
        $repeat = false;
        $summary = null;

        foreach (preg_split('/\R/u', $log) ?: [] as $line) {
            if (preg_match('/^\s*RUN\s+(\S+\.php)\s*$/u', $line, $header) === 1) {
                $path = $header[1];
                $repeat = isset($seen[$path]);
                $seen[$path] = true;

                continue;
            }

            if ($summary === null && preg_match('/^\s*Mutations:\s+(.+)$/u', $line, $counts) === 1) {
                preg_match_all('/(\d+) [a-z ]+?(?:,|$)/', $counts[1], $numbers);
                $summary = array_sum(array_map(intval(...), $numbers[1]));

                continue;
            }

            if (preg_match('/^\s*(✓|⨯|-|t) Line (\d+): (\S+)\s*$/u', $line, $mutant) !== 1) {
                continue;
            }

            if ($path === null) {
                throw new RuntimeException("a mutant is reported before any file: {$line}");
            }

            if ($repeat) {
                continue;
            }

            $mutants[] = [
                'path' => $path,
                'line' => (int) $mutant[2],
                'mutator' => $mutant[3],
                'result' => match ($mutant[1]) {
                    '✓', 't' => 'killed',
                    '⨯' => 'untested',
                    default => 'uncovered',
                },
            ];
        }

        if ($summary === null) {
            throw new RuntimeException('the log has no `Mutations:` summary, so the run did not finish');
        }

        if ($summary !== count($mutants)) {
            throw new RuntimeException('the log lists '.count($mutants)." mutants and its summary counts {$summary}");
        }

        return $mutants;
    }

    /**
     * The lines a unified diff with no context adds or changes, per path.
     *
     * A deleted line has no line in the new file, so it is in no hunk's
     * new range: there is nothing left on it to mutate.
     *
     * @param  string  $diff  the output of `git diff -U0`
     * @return array<string, array<int, true>>
     */
    public static function changedLines(string $diff): array
    {
        $changed = [];
        $path = null;

        foreach (preg_split('/\R/', $diff) ?: [] as $line) {
            if (preg_match('#^\+\+\+ (?:b/(.+)|/dev/null)$#', $line, $file) === 1) {
                $path = $file[1] ?? null;

                if ($path !== null) {
                    $changed[$path] ??= [];
                }

                continue;
            }

            if ($path === null || preg_match('/^@@ -\S+ \+(\d+)(?:,(\d+))? @@/', $line, $hunk) !== 1) {
                continue;
            }

            $start = (int) $hunk[1];
            $count = isset($hunk[2]) ? (int) $hunk[2] : 1;

            for ($at = $start; $at < $start + $count; $at++) {
                $changed[$path][$at] = true;
            }
        }

        return $changed;
    }

    /**
     * The score over the scored lines, and the class score beside it.
     *
     * @param  list<array{path: string, line: int, mutator: string, result: 'killed'|'untested'|'uncovered'}>  $mutants
     * @param  ?array<string, array<int, true>>  $changed  the diff's lines per path, or null to score every executable line
     * @param  callable(string): ?string  $source  a reported path's source, or null when it cannot be read
     * @return array{
     *     scored: int,
     *     killed: int,
     *     score: ?float,
     *     survivors: list<string>,
     *     uncovered: list<string>,
     *     declarations: int,
     *     outside: int,
     *     outside_uncovered: list<string>,
     *     total: int,
     *     class_score: ?float,
     * } a score of null when nothing was scored; mutants as `path:line Mutator`
     */
    public static function measure(array $mutants, ?array $changed, callable $source): array
    {
        $declarations = [];
        $report = [
            'scored' => 0, 'killed' => 0, 'score' => null, 'survivors' => [], 'uncovered' => [],
            'declarations' => 0, 'outside' => 0, 'outside_uncovered' => [], 'total' => count($mutants), 'class_score' => null,
        ];
        $killedAnywhere = 0;

        foreach ($mutants as $mutant) {
            ['path' => $path, 'line' => $line, 'result' => $result] = $mutant;
            $name = "{$path}:{$line} {$mutant['mutator']}";
            $killedAnywhere += $result === 'killed' ? 1 : 0;

            // A — never scored: no test can reach the line (SPEC 9.4).
            $declarations[$path] ??= UncoveredMutants::declarationLinesOf($source($path));

            if (isset($declarations[$path][$line])) {
                $report['declarations']++;

                continue;
            }

            // C — scored only where the diff changed the line (SPEC 9.4).
            if ($changed !== null && ! isset($changed[$path][$line])) {
                $report['outside']++;

                if ($result === 'uncovered') {
                    $report['outside_uncovered'][] = $name;
                }

                continue;
            }

            $report['scored']++;

            if ($result === 'killed') {
                $report['killed']++;

                continue;
            }

            $report['survivors'][] = "{$name} ({$result})";

            if ($result === 'uncovered') {
                $report['uncovered'][] = $name;
            }
        }

        if ($report['scored'] > 0) {
            $report['score'] = $report['killed'] / $report['scored'] * 100;
        }

        if ($report['total'] > 0) {
            $report['class_score'] = $killedAnywhere / $report['total'] * 100;
        }

        return $report;
    }
}

if (PHP_SAPI === 'cli' && isset($argv) && realpath($argv[0]) === __FILE__) {
    require_once 'vendor/autoload.php';

    [$log, $base, $min, $allowed] = [$argv[1] ?? '', $argv[2] ?? '', $argv[3] ?? '', $argv[4] ?? ''];

    if (! is_file($log) || filesize($log) === 0 || preg_match('/^\d+$/', $min) !== 1 || (int) $min < 1 || preg_match('/^\d+$/', $allowed) !== 1) {
        fwrite(STDOUT, "::error::usage: mutation-score.php <non-empty log> <base, or empty> <min score, at least 1> <allowed uncovered>\n");
        exit(1);
    }

    try {
        $mutants = MutationScore::parse((string) file_get_contents($log));
    } catch (RuntimeException $e) {
        fwrite(STDOUT, "::error::{$e->getMessage()}\n");
        exit(1);
    }

    if ($mutants === []) {
        fwrite(STDOUT, "::error::the log reports no mutant, so there is nothing to score\n");
        exit(1);
    }

    $changed = null;

    // An empty or all-zero base is a new branch or a manual run, as in
    // mutation-scope.php: no diff, so every executable line is scored.
    if ($base !== '' && trim($base, '0') !== '') {
        $paths = array_values(array_unique(array_column($mutants, 'path')));
        [$status, $diff] = gate_scope_git(['diff', '-U0', '--no-color', '--no-ext-diff', $base.'...HEAD', '--', ...$paths]);

        if ($status !== 0) {
            fwrite(STDOUT, "::error::could not diff {$base}...HEAD, so the changed lines are unknown\n");
            exit(1);
        }

        $changed = MutationScore::changedLines($diff);
    }

    $report = MutationScore::measure(
        $mutants,
        $changed,
        static fn (string $path): ?string => is_file($path) ? (string) file_get_contents($path) : null,
    );

    $format = static fn (?float $score): string => $score === null ? 'none' : sprintf('%.2f%%', $score);

    echo 'scored: '.($changed === null ? 'every executable line (no base to diff against)' : "the executable lines {$base}...HEAD changed")."\n";
    echo "mutants: {$report['total']}; scored {$report['scored']}, killed {$report['killed']}; "
        ."on declarations {$report['declarations']}, outside the diff {$report['outside']}\n";
    echo 'score over the scored lines: '.$format($report['score']).", minimum {$min}%\n";
    echo 'class score, every mutant, reported only: '.$format($report['class_score'])."\n";

    foreach ($report['outside_uncovered'] as $mutant) {
        echo "uncovered outside the diff, listed only: {$mutant}\n";
    }

    $failed = false;

    if ($report['score'] === null) {
        echo "::notice::no mutant is on a changed executable line, so no score applies\n";
    } elseif ($report['score'] < (int) $min) {
        $failed = true;
        echo '::error::mutation score '.$format($report['score'])." on the changed executable lines, below {$min}%\n";

        foreach ($report['survivors'] as $survivor) {
            echo "not killed: {$survivor}\n";
        }
    }

    echo 'uncovered on the scored lines: '.count($report['uncovered']).", allowed: {$allowed}\n";

    if (count($report['uncovered']) > (int) $allowed) {
        $failed = true;

        foreach ($report['uncovered'] as $mutant) {
            echo "::error::uncovered mutant: {$mutant}\n";
        }
    }

    exit($failed ? 1 : 0);
}
