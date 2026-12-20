<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Assurance;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * RM-378: coverage is reported to Codecov, and never delays a feature merge.
 *
 * The workflow first ran on every pull request into `development`, and a
 * merge waited for its slower PHP shards after the fast tier had passed.
 * The maintainer ruled that out (2026-12-20). These hold where it runs, and
 * that what it reports cannot become a gate by the back door.
 */
final class CoverageWorkflowTest extends TestCase
{
    private const string ROOT = __DIR__.'/../../..';

    /**
     * 🛑 After a merge to `development` and on the release pull request into
     * `main`, never on a pull request into `development`, a `project/*` or a
     * `release/*` branch, where it would hold a merge up.
     */
    public function test_it_never_runs_on_a_feature_pull_request(): void
    {
        /** @var array<string, mixed> $on */
        $on = self::workflow()['on'];

        $this->assertSame(['development'], $on['push']['branches'] ?? null, 'the figure on `development` is measured after each merge');
        $this->assertSame(['main'], $on['pull_request']['branches'] ?? null, 'a pull request is measured only on its way into `main`');
        $this->assertArrayNotHasKey('pull_request_target', $on);
    }

    /**
     * 🛑 Codecov's statuses report and never fail. A minimum would be a gate,
     * and a gate's threshold belongs in SPEC 9.4, not in a dashboard file.
     */
    public function test_codecov_reports_and_never_blocks(): void
    {
        /** @var array<string, mixed> $config */
        $config = Yaml::parseFile(self::ROOT.'/codecov.yml');

        foreach (['project', 'patch'] as $status) {
            $this->assertTrue(
                $config['coverage']['status'][$status]['default']['informational'] ?? false,
                "Codecov's {$status} status can fail",
            );
        }

        $this->assertSame('development', $config['codecov']['branch'] ?? null);
    }

    /**
     * 🛑 Every test that asserts on wall-clock time is in the `timing` group,
     * the coverage run leaves that group out, and the runs that judge the
     * suite do not. Under a coverage driver a stopwatch measures the driver:
     * the 10 ms redirect test failed the first run after the merge (RM-378).
     *
     * It reads stopwatches written in the test method itself. One kept in a
     * shared helper (ConfigContractTest's one-second refusal check) is not
     * seen; those limits are generous and passed under the driver.
     */
    public function test_stopwatch_tests_run_everywhere_but_under_the_coverage_driver(): void
    {
        $tagged = 0;

        foreach (self::featureSources() as $path => $source) {
            // Each test method, from its attributes to the next method.
            preg_match_all('/((?:^    #\[[^\n]*\]\n)*)^    public function (test_\w+)\(.*?(?=^    (?:#\[|\/\*\*|public|private|protected)|\z)/ms', $source, $methods, PREG_SET_ORDER);

            foreach ($methods as [$body, $attributes, $name]) {
                $timed = preg_match('/\b(?:hrtime|microtime)\s*\(\s*true\s*\)/', $body) === 1
                    && preg_match('/assertLessThan(?:OrEqual)?\s*\(/', $body) === 1;

                if ($timed) {
                    $tagged++;
                    $this->assertStringContainsString(
                        "#[Group('timing')]",
                        $attributes,
                        "{$path}::{$name} asserts on wall-clock time and is not in the `timing` group, so a coverage run will fail it",
                    );
                }
            }
        }

        // Eleven today. A walk that found none read nothing.
        $this->assertGreaterThanOrEqual(8, $tagged, 'the walk found almost no stopwatch tests, so it is reading the wrong files');

        $this->assertStringContainsString('--exclude-group=timing', (string) file_get_contents(self::ROOT.'/.github/workflows/coverage.yml'));

        foreach (['checks.yml', 'gate.yml'] as $judge) {
            $this->assertStringNotContainsString(
                'exclude-group',
                (string) file_get_contents(self::ROOT.'/.github/workflows/'.$judge),
                "{$judge} judges the suite and must run every group",
            );
        }
    }

    /** @return array<string, string> */
    private static function featureSources(): array
    {
        $files = [];
        $walk = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::ROOT.'/tests/Feature', \FilesystemIterator::SKIP_DOTS));

        foreach ($walk as $file) {
            if ($file instanceof \SplFileInfo && str_ends_with($file->getFilename(), 'Test.php')) {
                $files[$file->getPathname()] = str_replace("\r\n", "\n", (string) file_get_contents($file->getPathname()));
            }
        }

        return $files;
    }

    /** @return array<string, mixed> */
    private static function workflow(): array
    {
        /** @var array<string, mixed> $workflow */
        $workflow = Yaml::parseFile(self::ROOT.'/.github/workflows/coverage.yml');

        return $workflow;
    }
}
