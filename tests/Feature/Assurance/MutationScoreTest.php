<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Assurance;

use Illuminate\Process\Factory;
use PHPUnit\Framework\TestCase;

/**
 * 🛑 The mutation gate scores the executable lines a change made (SPEC 9.4,
 * as amended: the maintainer's Proposals A and C, RM-28).
 *
 * `.github/scripts/mutation-score.php` reads Pest's log, keeps the mutants on
 * lines the diff added or changed, drops those on constants, enum cases and
 * property defaults, and scores the rest. These tests hold the parts a
 * mistake in would raise the score: a mutant the parser misses, a line read
 * as changed that was not, a declaration that is really code, and a run
 * that left nothing to read.
 */
final class MutationScoreTest extends TestCase
{
    private const string ROOT = __DIR__.'/../../..';

    private const string SOURCE = <<<'PHP'
        <?php

        final class Ranking
        {
            public const int MIN = -10;

            public function clamp(int $rank): int
            {
                if ($rank < self::MIN) {
                    return self::MIN;
                }

                return $rank;
            }
        }
        PHP;

    protected function setUp(): void
    {
        parent::setUp();

        require_once self::ROOT.'/.github/scripts/mutation-score.php';
    }

    /** Each of Pest's four marks, as Pest prints them, under its file. */
    public function test_every_mutant_is_read_with_its_result(): void
    {
        $mutants = \MutationScore::parse(self::log([
            '   RUN  app/Ranking.php',
            '  ✓ Line 9: LessToLessOrEqual',
            '  ⨯ Line 10: RemoveEarlyReturn',
            '  - Line 5: IncrementInteger',
            '  t Line 13: AlwaysReturnNull',
        ], '1 untested, 1 uncovered, 1 timeout, 1 tested'));

        $this->assertSame([
            ['path' => 'app/Ranking.php', 'line' => 9, 'mutator' => 'LessToLessOrEqual', 'result' => 'killed'],
            ['path' => 'app/Ranking.php', 'line' => 10, 'mutator' => 'RemoveEarlyReturn', 'result' => 'untested'],
            ['path' => 'app/Ranking.php', 'line' => 5, 'mutator' => 'IncrementInteger', 'result' => 'uncovered'],
            ['path' => 'app/Ranking.php', 'line' => 13, 'mutator' => 'AlwaysReturnNull', 'result' => 'killed'],
        ], $mutants);
    }

    /**
     * 🛑 A mark the parser does not know would drop a mutant and raise the
     * score. The first version read `x` for untested, where Pest prints `⨯`,
     * and scored an 80% class at 97%. The count must match Pest's summary.
     */
    public function test_a_mutant_the_parser_cannot_read_is_an_error(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('the log lists 1 mutants and its summary counts 2');

        \MutationScore::parse(self::log([
            '   RUN  app/Ranking.php',
            '  ✓ Line 9: LessToLessOrEqual',
            '  x Line 10: RemoveEarlyReturn',
        ], '1 untested, 1 tested'));
    }

    /** 🛑 A log with no summary is a run that did not finish. */
    public function test_a_log_without_a_summary_is_an_error(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('the log has no `Mutations:` summary');

        \MutationScore::parse("   RUN  app/Ranking.php\n  ✓ Line 9: LessToLessOrEqual\n");
    }

    public function test_a_mutant_before_any_file_is_an_error(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('a mutant is reported before any file');

        \MutationScore::parse(self::log(['  ✓ Line 9: LessToLessOrEqual'], '1 tested'));
    }

    /** A file printed twice is one file: its second section is not counted again. */
    public function test_a_repeated_section_is_counted_once(): void
    {
        $mutants = \MutationScore::parse(self::log([
            '   RUN  app/Ranking.php',
            '  ✓ Line 9: LessToLessOrEqual',
            '   RUN  app/Ranking.php',
            '  ✓ Line 9: LessToLessOrEqual',
        ], '1 tested'));

        $this->assertCount(1, $mutants);
    }

    /**
     * The new file's lines in each hunk. A hunk of no lines is a deletion,
     * and a deleted file has nothing left to mutate.
     */
    public function test_the_changed_lines_are_the_new_side_of_each_hunk(): void
    {
        $diff = implode("\n", [
            'diff --git a/app/Ranking.php b/app/Ranking.php',
            '--- a/app/Ranking.php',
            '+++ b/app/Ranking.php',
            '@@ -9 +9,2 @@ final class Ranking',
            '@@ -20,3 +21 @@',
            '@@ -30,4 +30,0 @@',
            'diff --git a/app/Gone.php b/app/Gone.php',
            '--- a/app/Gone.php',
            '+++ /dev/null',
            '@@ -1,5 +0,0 @@',
        ]);

        $this->assertSame(['app/Ranking.php' => [9 => true, 10 => true, 21 => true]], \MutationScore::changedLines($diff));
    }

    /**
     * 🛑 Proposal A and C together: only the changed executable lines are
     * scored. A declaration is never scored, a line outside the diff is
     * listed but not scored, and the class score is reported beside them.
     */
    public function test_only_the_changed_executable_lines_are_scored(): void
    {
        $mutants = [
            self::mutant(5, 'uncovered'),  // a declaration, changed
            self::mutant(9, 'killed'),     // changed
            self::mutant(9, 'untested'),   // changed
            self::mutant(10, 'killed'),    // changed
            self::mutant(13, 'uncovered'), // not changed
            self::mutant(13, 'untested'),  // not changed
        ];

        $report = \MutationScore::measure($mutants, ['app/Ranking.php' => [5 => true, 9 => true, 10 => true]], fn (): string => self::SOURCE);

        $this->assertSame(3, $report['scored']);
        $this->assertSame(2, $report['killed']);
        $this->assertEqualsWithDelta(66.67, $report['score'], 0.01);
        $this->assertSame(['app/Ranking.php:9 LessToLessOrEqual (untested)'], $report['survivors']);
        $this->assertSame([], $report['uncovered']);
        $this->assertSame(1, $report['declarations']);
        $this->assertSame(2, $report['outside']);
        $this->assertSame(['app/Ranking.php:13 LessToLessOrEqual'], $report['outside_uncovered']);
        $this->assertEqualsWithDelta(33.33, $report['class_score'], 0.01);
    }

    /** An uncovered mutant on a changed executable line is counted against the allowance. */
    public function test_an_uncovered_mutant_on_a_changed_line_counts(): void
    {
        $report = \MutationScore::measure([self::mutant(10, 'uncovered')], ['app/Ranking.php' => [10 => true]], fn (): string => self::SOURCE);

        $this->assertSame(['app/Ranking.php:10 LessToLessOrEqual'], $report['uncovered']);
    }

    /**
     * 🛑 No diff scores every executable line: an absent base makes the gate
     * stricter, never looser. A source that cannot be read has no
     * declarations, so every mutant in it is scored.
     */
    public function test_with_no_diff_every_executable_line_is_scored(): void
    {
        $mutants = [self::mutant(5, 'uncovered'), self::mutant(9, 'killed'), self::mutant(13, 'untested')];

        $report = \MutationScore::measure($mutants, null, fn (): string => self::SOURCE);
        $this->assertSame(2, $report['scored']);
        $this->assertSame(1, $report['declarations']);

        $unreadable = \MutationScore::measure($mutants, null, fn (): ?string => null);
        $this->assertSame(3, $unreadable['scored']);
        $this->assertSame(['app/Ranking.php:5 LessToLessOrEqual'], $unreadable['uncovered']);
    }

    /** A change that touched no executable line has no score, and nothing to fail. */
    public function test_nothing_changed_is_no_score(): void
    {
        $report = \MutationScore::measure([self::mutant(9, 'untested')], ['app/Ranking.php' => [5 => true]], fn (): string => self::SOURCE);

        $this->assertNull($report['score']);
        $this->assertSame(0, $report['scored']);
    }

    /**
     * The step: below the minimum fails and names each survivor, at or above
     * it passes, an uncovered mutant over the allowance fails, and an empty
     * log or a minimum under 1 is refused rather than passed. Run with no
     * base, so every executable line is scored and no `git` is needed.
     */
    public function test_the_script_fails_below_the_minimum_and_on_an_uncovered_mutant(): void
    {
        $directory = sys_get_temp_dir().'/docup-mscore-'.bin2hex(random_bytes(4));
        mkdir($directory.'/app', 0o700, true);
        file_put_contents($directory.'/app/Ranking.php', self::SOURCE);
        file_put_contents($directory.'/half.log', self::log(['   RUN  app/Ranking.php', '  ✓ Line 9: LessToLessOrEqual', '  ⨯ Line 10: RemoveEarlyReturn'], '1 untested, 1 tested'));
        file_put_contents($directory.'/uncovered.log', self::log(['   RUN  app/Ranking.php', '  ✓ Line 9: LessToLessOrEqual', '  - Line 10: RemoveEarlyReturn', '  - Line 5: IncrementInteger'], '2 uncovered, 1 tested'));
        file_put_contents($directory.'/empty.log', '');
        symlink(realpath(self::ROOT.'/vendor') ?: self::ROOT.'/vendor', $directory.'/vendor');

        try {
            $run = function (string $log, string $min, string $allowed = '0') use ($directory): array {
                $result = (new Factory)->path($directory)->run([PHP_BINARY, self::ROOT.'/.github/scripts/mutation-score.php', $log, '', $min, $allowed]);

                return [$result->exitCode(), $result->output()];
            };

            [$status, $output] = $run('half.log', '75');
            $this->assertSame(1, $status, $output);
            $this->assertStringContainsString('::error::mutation score 50.00% on the changed executable lines, below 75%', $output);
            $this->assertStringContainsString('not killed: app/Ranking.php:10 RemoveEarlyReturn (untested)', $output);

            [$status, $output] = $run('half.log', '50');
            $this->assertSame(0, $status, $output);
            $this->assertStringContainsString('class score, every mutant, reported only: 50.00%', $output);

            // The declaration's uncovered mutant is not scored and not counted.
            [$status, $output] = $run('uncovered.log', '50');
            $this->assertSame(1, $status, $output);
            $this->assertStringContainsString('::error::uncovered mutant: app/Ranking.php:10 RemoveEarlyReturn', $output);
            $this->assertStringNotContainsString('app/Ranking.php:5 IncrementInteger', $output);

            [$status, $output] = $run('uncovered.log', '50', '1');
            $this->assertSame(0, $status, $output);

            [$status] = $run('empty.log', '75');
            $this->assertSame(1, $status);

            [$status] = $run('half.log', '0');
            $this->assertSame(1, $status);
        } finally {
            (new Factory)->run(['rm', '-rf', $directory]);
        }
    }

    /** @return array{path: string, line: int, mutator: string, result: 'killed'|'untested'|'uncovered'} */
    private static function mutant(int $line, string $result): array
    {
        /** @var 'killed'|'untested'|'uncovered' $result */
        return ['path' => 'app/Ranking.php', 'line' => $line, 'mutator' => 'LessToLessOrEqual', 'result' => $result];
    }

    /** @param  list<string>  $lines */
    private static function log(array $lines, string $summary): string
    {
        return implode("\n", [...$lines, '', "  Mutations: {$summary}", '  Score:     0.00%', '']);
    }
}
