<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Assurance;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * 🛑 §9.3.6 (CI-06): a published advisory against what DocUp
 * locks reaches a person without anyone looking for it.
 *
 * Until CI-06 nothing watched on a schedule. On 2026-12-11, `composer
 * audit` found the lock file shipping seven advisories published the day
 * before (#207). The gate's own audit runs only when something is pushed, and
 * audits nothing on the npm side, where L-06's `ws` advisory was. These
 * assertions keep the two halves of the fix from being weakened one quiet edit
 * at a time: Dependabot proposing updates in every ecosystem, and a daily audit
 * that fails and opens an issue.
 */
final class DependencyWatchTest extends TestCase
{
    private const string DEPENDABOT = __DIR__.'/../../../.github/dependabot.yml';

    private const string AUDIT = __DIR__.'/../../../.github/workflows/audit.yml';

    /** Every ecosystem the phase names, each on a schedule. */
    public function test_dependabot_watches_every_ecosystem(): void
    {
        /** @var array{version: int, updates: list<array{package-ecosystem: string, directory: string, schedule: array{interval: string}}>} $config */
        $config = Yaml::parseFile(self::DEPENDABOT);

        $this->assertSame(2, $config['version']);

        $ecosystems = array_column($config['updates'], 'package-ecosystem');

        foreach (['composer', 'npm', 'docker', 'github-actions'] as $required) {
            $this->assertContains($required, $ecosystems, "Dependabot does not watch {$required}");
        }

        foreach ($config['updates'] as $update) {
            $this->assertNotSame('', $update['schedule']['interval'], $update['package-ecosystem'].' has no schedule');
        }
    }

    /**
     * 🛑 The audit runs on a schedule, because an advisory is published against
     * code that has not changed, and a per-change check cannot see that.
     */
    public function test_the_audit_runs_daily_and_on_lock_file_changes(): void
    {
        $workflow = self::audit();

        /** @var array{schedule: list<array{cron: string}>, pull_request: array{paths: list<string>}} $on */
        $on = $workflow['on'];

        $this->assertNotEmpty($on['schedule'], 'the audit has no schedule');
        $this->assertMatchesRegularExpression('/^\d+ \d+ \* \* \*$/', $on['schedule'][0]['cron'], 'the audit is not daily');
        // Every committed lock, the build image's included (RM-776, B45-3).
        foreach (['composer.lock', 'package-lock.json', 'deploy/node/package-lock.json'] as $lock) {
            $this->assertContains($lock, $on['pull_request']['paths']);
        }

        $steps = implode("\n", array_map(
            static fn (mixed $step): string => is_array($step) && is_string($step['run'] ?? null) ? $step['run'] : '',
            (array) ($workflow['jobs']['npm']['steps'] ?? []),
        ));
        $this->assertStringContainsString('npm audit --audit-level=high --prefix deploy/node', $steps);
    }

    /**
     * 🛑 Both audits fail the run. An audit that reports and exits zero is the
     * advisory scanner the review found: present, and alerting nobody.
     */
    public function test_both_audits_fail_the_run(): void
    {
        $steps = $this->runSteps();

        $this->assertStringContainsString('composer audit --locked --abandoned=fail', $steps['composer']);
        $this->assertStringContainsString('npm audit --audit-level=high', $steps['npm']);

        foreach ($steps as $job => $script) {
            $this->assertStringNotContainsString('|| true', $script, "the {$job} audit cannot fail");
            $this->assertStringNotContainsString('set +e', $script, "the {$job} audit cannot fail");
            $this->assertStringNotContainsString('--omit=dev', $script, "the {$job} audit skips the tree L-06's advisory was in");
        }

        /*
         * Nor may the job or a step be told to carry on, or be skipped by a
         * condition: either leaves the run green while the audit never fails
         * (RM-761, B51-6).
         */
        $workflow = self::audit();

        foreach (['composer', 'npm'] as $job) {
            /** @var array<string, mixed> $definition */
            $definition = $workflow['jobs'][$job];

            $this->assertArrayNotHasKey('continue-on-error', $definition, "the {$job} audit job carries on after a failure");
            $this->assertArrayNotHasKey('if', $definition, "the {$job} audit job can be skipped");

            /** @var list<array<string, mixed>> $jobSteps */
            $jobSteps = $definition['steps'];

            foreach ($jobSteps as $index => $step) {
                $this->assertArrayNotHasKey('continue-on-error', $step, "step {$index} of the {$job} audit carries on after a failure");
                $this->assertArrayNotHasKey('if', $step, "step {$index} of the {$job} audit can be skipped");
            }
        }
    }

    /** 🛑 A failing scheduled run opens or updates an issue, so a person hears of it. */
    public function test_a_failure_opens_or_updates_an_issue(): void
    {
        $workflow = self::audit();

        /** @var array{needs: list<string>, if: string, permissions: array<string, string>, steps: list<array{run?: string}>} $notify */
        $notify = $workflow['jobs']['notify'];

        $this->assertSame(['composer', 'npm'], $notify['needs']);
        // Failed or cancelled: a job that ran out of time is cancelled (RM-777, B46-4).
        $this->assertStringContainsString('!cancelled()', $notify['if']);
        $this->assertStringContainsString("contains(needs.*.result, 'failure')", $notify['if']);
        $this->assertStringContainsString("contains(needs.*.result, 'cancelled')", $notify['if']);
        $this->assertSame(['issues' => 'write'], $notify['permissions']);

        $script = implode("\n", array_map(static fn (array $step): string => $step['run'] ?? '', $notify['steps']));

        $this->assertStringContainsString('gh issue create', $script);
        $this->assertStringContainsString('gh issue comment', $script);
    }

    /** @return array<string, mixed> */
    private static function audit(): array
    {
        /** @var array<string, mixed> $workflow */
        $workflow = Yaml::parseFile(self::AUDIT);

        return $workflow;
    }

    /** @return array<string, string> the `run:` scripts of each audit job, joined */
    private function runSteps(): array
    {
        /** @var array{jobs: array<string, array{steps: list<array{run?: string}>}>} $workflow */
        $workflow = Yaml::parseFile(self::AUDIT);

        $scripts = [];

        foreach (['composer', 'npm'] as $job) {
            $scripts[$job] = implode("\n", array_map(
                static fn (array $step): string => $step['run'] ?? '',
                $workflow['jobs'][$job]['steps'],
            ));
        }

        return $scripts;
    }
}
