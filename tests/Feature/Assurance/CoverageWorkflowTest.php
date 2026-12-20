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

    /** @return array<string, mixed> */
    private static function workflow(): array
    {
        /** @var array<string, mixed> $workflow */
        $workflow = Yaml::parseFile(self::ROOT.'/.github/workflows/coverage.yml');

        return $workflow;
    }
}
