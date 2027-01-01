<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Assurance;

use App\Console\Commands\PerfMeasureCommand;
use Illuminate\Filesystem\Filesystem;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;

/**
 * 🛑 §9.2's budgets are measured in CI, and a figure nobody measured is not a
 * pass (RM-148, RM-203).
 *
 * `perf.yml` seeds §9.2's scale and runs `docup:perf:measure`.
 * `.github/scripts/perf-judge.php` decides the verdict. These tests hold the
 * judge to failing on a breach, a missing row and an empty row. They hold an
 * accepted breach to a warning that becomes a failure once the breach goes
 * away, and the shipped list of accepted breaches to being empty (RM-30). They also hold the workflow to measuring at
 * the seeder's full scale and to raising an issue on a scheduled failure.
 */
final class PerformanceJobTest extends TestCase
{
    private const string ROOT = __DIR__.'/../../..';

    private const array KNOWN = ['search: ' => 'RM-30'];

    protected function setUp(): void
    {
        parent::setUp();

        require_once self::ROOT.'/.github/scripts/perf-judge.php';
    }

    #[Test]
    public function the_figures_are_read_after_the_detail_lines(): void
    {
        $rows = \PerfJudge::parse("  search scope ........ 20 builds\n".self::json(self::rows()));

        $this->assertSame(['resolution', 'authorisation', 'search: rare term', 'search_common: corpus-wide term', 'manifest', 'permission', 'mcp_token', 'mcp_fetch', 'mcp_search: rare term', 'mcp_search_common: corpus-wide term'], array_keys($rows));
        $this->assertSame('p95', $rows['resolution']['gated'], 'a row that states no percentile is judged at p95');
        $this->assertSame('p99', $rows['manifest']['gated']);
        $this->assertSame(200, $rows['resolution']['samples']);
        $this->assertSame(0.0015, $rows['resolution']['p95']);
    }

    /** The command prints its breach verdict after the JSON, as CI's first full run showed. */
    #[Test]
    public function the_figures_are_read_before_the_verdict_lines(): void
    {
        $rows = \PerfJudge::parse(self::json(self::rows())."\n   ERROR  §9.2 budget breached: search: rare term.\n");

        $this->assertCount(10, $rows);
    }

    #[Test]
    public function output_with_no_figures_is_an_error(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('no JSON object');

        \PerfJudge::parse('§9.2 budget breached: resolution.');
    }

    #[Test]
    public function a_row_without_a_figure_is_an_error(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('row `resolution` has no p95');

        \PerfJudge::parse(self::json(['resolution' => ['samples' => 1, 'p50' => 0, 'p99' => 0, 'max' => 0, 'budget' => 0.015]]));
    }

    #[Test]
    public function every_budget_within_its_limit_passes(): void
    {
        $rows = self::rows();
        $rows['search: rare term']['p95'] = 0.150;

        $this->assertSame(['failures' => [], 'warnings' => []], \PerfJudge::judge(self::typed($rows), []));
    }

    #[Test]
    public function a_resolution_breach_fails(): void
    {
        $rows = self::rows();
        $rows['resolution']['p95'] = 0.0151;

        $verdict = \PerfJudge::judge(self::typed($rows), self::KNOWN);

        $this->assertSame(['resolution p95 15.100 ms, budget 15.000 ms'], $verdict['failures']);
    }

    /** At exactly the budget, the figure is within it: §9.2 says "under", and a tie is not a breach worth a page. */
    #[Test]
    public function a_figure_at_exactly_the_budget_passes(): void
    {
        $rows = self::rows();
        $rows['authorisation']['p95'] = 0.010;

        $this->assertSame([], \PerfJudge::judge(self::typed($rows), self::KNOWN)['failures']);
    }

    /** §9.2 states the manifest budget at p99: a p95 inside it does not pass a p99 over it. */
    #[Test]
    public function a_row_gated_at_p99_is_judged_at_p99(): void
    {
        $rows = self::rows();
        $rows['manifest']['p99'] = 0.0012;

        $this->assertSame(['manifest p99 1.200 ms, budget 1.000 ms'], \PerfJudge::judge(self::typed($rows), self::KNOWN)['failures']);
    }

    #[Test]
    public function an_unknown_percentile_is_an_error(): void
    {
        $rows = self::rows();
        $rows['manifest']['gated'] = 'p90';

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('row `manifest` is gated at an unknown percentile');

        self::typed($rows);
    }

    #[Test]
    public function the_known_search_breach_warns_and_names_its_ticket(): void
    {
        $verdict = \PerfJudge::judge(self::typed(self::rows()), self::KNOWN);

        $this->assertSame([], $verdict['failures']);
        $this->assertSame(['search: rare term p95 774.450 ms, budget 200.000 ms: known breach, RM-30'], $verdict['warnings']);
    }

    /** The ratchet: the exception goes when the problem does. */
    #[Test]
    public function a_known_breach_that_no_longer_breaches_fails_until_it_is_deleted(): void
    {
        $rows = self::rows();
        $rows['search: rare term']['p95'] = 0.150;

        $verdict = \PerfJudge::judge(self::typed($rows), self::KNOWN);

        $this->assertSame(['every `search: ` row now meets its budget: delete its KNOWN_BREACHES entry (RM-30)'], $verdict['failures']);
    }

    #[Test]
    public function a_row_with_no_samples_fails(): void
    {
        $rows = self::rows();
        $rows['authorisation']['samples'] = 0;
        $rows['authorisation']['p95'] = 0.0;

        $this->assertSame(
            ['authorisation has no samples, so its figure was never measured'],
            \PerfJudge::judge(self::typed($rows), self::KNOWN)['failures'],
        );
    }

    #[Test]
    public function a_missing_measurement_fails(): void
    {
        $rows = self::rows();
        unset($rows['authorisation'], $rows['search: rare term'], $rows['search_common: corpus-wide term'], $rows['permission']);
        unset($rows['mcp_token'], $rows['mcp_fetch'], $rows['mcp_search: rare term'], $rows['mcp_search_common: corpus-wide term']);

        $this->assertSame(
            [
                'authorisation was not measured',
                'permission was not measured',
                'mcp_fetch was not measured',
                'mcp_token was not measured',
                'no search band was measured',
                'no search_common band was measured',
                'no mcp_search band was measured',
                'no mcp_search_common band was measured',
            ],
            \PerfJudge::judge(self::typed($rows), self::KNOWN)['failures'],
        );
    }

    #[Test]
    public function the_summary_shows_every_figure_and_its_verdict(): void
    {
        $summary = \PerfJudge::summary(self::typed(self::rows()));

        $this->assertStringContainsString('| resolution | 200 | 1.000 ms | 1.500 ms | 2.000 ms | 3.000 ms | p95 < 15.000 ms | within |', $summary);
        $this->assertStringContainsString('| search: rare term | 200 | 700.000 ms | 774.450 ms | 800.000 ms | 900.000 ms | p95 < 200.000 ms | OVER |', $summary);
        $this->assertStringContainsString('| manifest | 200 | 0.050 ms | 0.060 ms | 0.080 ms | 0.100 ms | p99 < 1.000 ms | within |', $summary);
    }

    /** Every §9.2 budget gates: an over-budget search fails the run like any other row. */
    #[Test]
    public function no_breach_is_excused(): void
    {
        $this->assertSame([], \PerfJudge::KNOWN_BREACHES);
        $this->assertSame(
            ['search: rare term p95 774.450 ms, budget 200.000 ms'],
            \PerfJudge::judge(self::typed(self::rows()))['failures'],
        );
    }

    /**
     * 🛑 §9.2 as amended (RM-30): 200 ms for a rare or mid-frequency term,
     * and five seconds for the one band whose term is in nearly every
     * section. The higher figure must not reach the other two bands, where
     * it would hide a twenty-fold regression.
     */
    #[Test]
    public function only_the_corpus_wide_band_has_the_higher_search_budget(): void
    {
        $command = new \ReflectionClass(PerfMeasureCommand::class);

        /** @var array<string, float> $budgets */
        $budgets = $command->getConstant('BUDGETS');
        /** @var array<string, list<string>> $bands */
        $bands = $command->getConstant('SEARCH_BANDS');

        $this->assertSame(0.2, $budgets['search']);
        $this->assertSame(5.0, $budgets['search_common']);

        $this->assertSame(
            ['search', 'search', 'search_common'],
            array_map(PerfMeasureCommand::searchBudget(...), array_keys($bands)),
        );
        $this->assertSame('corpus-wide term (>95%)', array_key_last($bands));
    }

    /**
     * 🛑 RM-284: a p95 from forty samples is decided by two of them, so only
     * the band whose queries take seconds is held to forty. In the job, which
     * asks for 200, the 200 ms budget is judged on the 190th.
     */
    #[Test]
    public function only_the_corpus_wide_band_is_held_to_forty_samples(): void
    {
        /** @var array<string, list<string>> $bands */
        $bands = (new \ReflectionClass(PerfMeasureCommand::class))->getConstant('SEARCH_BANDS');
        $samples = static fn (int $asked): array => array_map(
            static fn (string $band): int => PerfMeasureCommand::searchSamples($band, $asked),
            array_keys($bands),
        );

        $this->assertSame([200, 200, 40], $samples(200));
        $this->assertSame([400, 400, 40], $samples(2000), 'and an unattended default still ends');
        $this->assertSame([20, 20, 20], $samples(1), 'below which a percentile means nothing');
    }

    /**
     * 🛑 The workflow measures at the seeder's full scale, judges with the
     * script, keeps the figures, and raises an issue on an unwatched failure.
     */
    #[Test]
    public function the_workflow_seeds_full_scale_measures_and_judges(): void
    {
        $workflow = Yaml::parse((string) file_get_contents(self::ROOT.'/.github/workflows/perf.yml'));
        $this->assertIsArray($workflow);

        $triggers = $workflow['on'] ?? $workflow[true] ?? [];
        $this->assertArrayHasKey('schedule', $triggers);
        $this->assertArrayHasKey('workflow_dispatch', $triggers);

        $runs = array_column($workflow['jobs']['measure']['steps'], 'run');
        $script = implode("\n", array_map(strval(...), $runs));

        $this->assertMatchesRegularExpression('/artisan docup:perf:seed\s*$/m', $script, 'the seed must run at its defaults, §9.2\'s scale');
        $this->assertStringContainsString('artisan docup:perf:measure --json', $script);
        $this->assertStringContainsString('php .github/scripts/perf-judge.php "$figures"', $script);
        $this->assertStringNotContainsString('continue-on-error', (string) file_get_contents(self::ROOT.'/.github/workflows/perf.yml'));

        $uses = array_column($workflow['jobs']['measure']['steps'], 'uses');
        $this->assertNotEmpty(array_filter($uses, static fn (string $use): bool => str_starts_with($use, 'actions/upload-artifact@')));

        $this->assertSame(['measure'], $workflow['jobs']['notify']['needs']);
        $this->assertSame(['issues' => 'write'], $workflow['jobs']['notify']['permissions']);
        $this->assertSame(['contents' => 'read'], $workflow['permissions']);
    }

    /**
     * 🛑 A breach is measured once more, and only a second breach fails the
     * run (RM-302). The job's own shell, against a stand-in for `docker` whose
     * judge answers in the order each case gives.
     *
     * @param  string  $verdicts  the judge's exit statuses, in order
     * @param  int  $measured  how many measurements the case must take
     */
    #[Test]
    #[TestWith(['0', 1, 0, 'OK'], 'within budget: measured once')]
    #[TestWith(['1 0', 2, 0, '::warning::First measurement, to be repeated: mid is over'], 'one bad moment: passes, and says so')]
    #[TestWith(['1 1', 2, 1, '::error::mid is over'], 'slow both times: fails')]
    public function only_a_breach_that_repeats_fails_the_run(string $verdicts, int $measured, int $exit, string $says): void
    {
        $steps = Yaml::parse((string) file_get_contents(self::ROOT.'/.github/workflows/perf.yml'))['jobs']['measure']['steps'];
        $script = array_column($steps, 'run', 'name')['Measure, and judge against §9.2'];
        $dir = sys_get_temp_dir().'/docup-perf-job-'.bin2hex(random_bytes(6));
        mkdir($dir.'/storage/logs', recursive: true);
        file_put_contents($dir.'/verdicts', str_replace(' ', "\n", $verdicts)."\n");

        $run = new Process(['bash', '-c', <<<'SH'
            docker() {
                case "$*" in
                    *perf-judge*)
                        next=$(head -n 1 verdicts); sed -i 1d verdicts
                        if [ "$next" = 0 ]; then echo OK; else echo '::error::mid is over'; fi
                        return "$next" ;;
                    *) echo measured >> measured ;;
                esac
            }
            sleep() { :; }
            SH."\n".$script], $dir, ['GITHUB_STEP_SUMMARY' => $dir.'/summary']);

        try {
            $run->run();

            $this->assertSame($exit, $run->getExitCode(), $run->getOutput().$run->getErrorOutput());
            $this->assertCount($measured, (array) file($dir.'/measured'));
            $this->assertStringContainsString($says, $run->getOutput());
            $this->assertSame($exit !== 0, str_contains($run->getOutput(), '::error::'));
        } finally {
            (new Filesystem)->deleteDirectory($dir);
        }
    }

    /**
     * §9.2's byte-handoff budget, "PHP memory flat" at 500 MB with `Range`,
     * is proven by the edge job on both drivers, not by this command: no byte
     * of it traverses PHP, so only a running edge can show it.
     *
     * 🛑 Each assertion pins a part of the proof. Without the size default the
     * leg can shrink to nothing. Without the memory guard a limit of -1 makes
     * it prove nothing. Without the byte comparisons a truncated or wrong body
     * passes on its status alone.
     */
    #[Test]
    public function the_edge_job_proves_the_byte_handoff_at_500_mb(): void
    {
        $script = (string) file_get_contents(self::ROOT.'/deploy/verify-edge.sh');

        $this->assertStringContainsString('LARGE_MB="${EDGE_LARGE_MB:-500}"', $script);
        $this->assertStringContainsString('ini_get("memory_limit")', $script);
        $this->assertStringContainsString('if [[ "$LIMIT_BYTES" -le 0 ]] || [[ $((LIMIT_BYTES * 2)) -gt "$LARGE_BYTES" ]]; then', $script);
        $this->assertStringContainsString('cmp -s "$LARGE_DIR/got.bin" "$LARGE_DIR/tree/html/large.bin"', $script);
        $this->assertStringContainsString("-H 'Range: bytes=1048576-1048585'", $script);
        $this->assertStringContainsString('^Content-Range: bytes 1048576-1048585/${LARGE_BYTES}', $script);
        $this->assertStringContainsString('head -c "$LARGE_BYTES" /dev/urandom', $script);

        $gate = (string) file_get_contents(self::ROOT.'/.github/workflows/gate.yml');

        $this->assertStringContainsString('bash deploy/verify-edge.sh', $gate);
        $this->assertStringNotContainsString('EDGE_LARGE_MB', $gate, 'CI runs the 500 MB default; a smaller size is for local runs only');
    }

    /** @return array<string, array<string, int|float|string>> */
    private static function rows(): array
    {
        return [
            'resolution' => ['samples' => 200, 'p50' => 0.001, 'p95' => 0.0015, 'p99' => 0.002, 'max' => 0.003, 'budget' => 0.015],
            'authorisation' => ['samples' => 200, 'p50' => 0.0002, 'p95' => 0.00026, 'p99' => 0.0003, 'max' => 0.0005, 'budget' => 0.010],
            'search: rare term' => ['samples' => 200, 'p50' => 0.700, 'p95' => 0.77445, 'p99' => 0.800, 'max' => 0.900, 'budget' => 0.200],
            'search_common: corpus-wide term' => ['samples' => 200, 'p50' => 2.100, 'p95' => 2.310, 'p99' => 2.400, 'max' => 2.500, 'budget' => 5.0],
            'manifest' => ['samples' => 200, 'p50' => 0.00005, 'p95' => 0.00006, 'p99' => 0.00008, 'max' => 0.0001, 'budget' => 0.001, 'gated' => 'p99'],
            'permission' => ['samples' => 200, 'p50' => 0.0002, 'p95' => 0.0003, 'p99' => 0.0004, 'max' => 0.0006, 'budget' => 0.005, 'gated' => 'p99'],
            'mcp_token' => ['samples' => 200, 'p50' => 0.0009, 'p95' => 0.0011, 'p99' => 0.0014, 'max' => 0.002, 'budget' => 0.003],
            'mcp_fetch' => ['samples' => 200, 'p50' => 0.020, 'p95' => 0.026, 'p99' => 0.035, 'max' => 0.054, 'budget' => 0.050],
            'mcp_search: rare term' => ['samples' => 100, 'p50' => 0.067, 'p95' => 0.093, 'p99' => 0.101, 'max' => 0.104, 'budget' => 0.500],
            'mcp_search_common: corpus-wide term' => ['samples' => 30, 'p50' => 2.175, 'p95' => 2.511, 'p99' => 2.559, 'max' => 2.559, 'budget' => 5.020],
        ];
    }

    /**
     * @param  array<string, array<string, int|float|string>>  $rows
     * @return array<string, array{samples: int, p50: float, p95: float, p99: float, max: float, budget: float, gated: 'p95'|'p99'}>
     */
    private static function typed(array $rows): array
    {
        return \PerfJudge::parse(self::json($rows));
    }

    /** @param  array<string, mixed>  $rows */
    private static function json(array $rows): string
    {
        return json_encode($rows, JSON_PRETTY_PRINT | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR)."\n";
    }
}
