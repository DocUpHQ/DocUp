<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Assurance;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * 🛑 The fast tier is the gate's own jobs, and no weaker (RM-374).
 *
 * In Gitflow (SPEC 15.6, as amended) the whole gate runs on the release pull
 * request into `main`, and every other pull request runs checks.yml in about
 * five minutes. That is only safe while checks.yml is a subset of the gate
 * and not a lookalike of it, so this holds:
 *
 * - every job it shares with gate.yml is that job, byte for byte once
 *   parsed, so GateIntegrityTest's rules on the gate hold here too;
 * - the static job is the baseline's steps without the suite, and the suite
 *   job is the baseline's set-up and then the suite in shards, all on the PHP
 *   floor;
 * - the shards together run every test: one shard per matrix value, each
 *   told the same total;
 * - the three checks CLAUDE.md says run however narrow the change are here:
 *   the architecture tests, the SPEC 8.5.12 build-network isolation
 *   self-test and the SPEC 8.12.22 private-asset containment self-test;
 * - it runs on every pull request into `development`, a project branch or a
 *   release branch, with no path filter, and holds read access only.
 *
 * The limit is GateIntegrityTest's: a pull request that weakens this file
 * can edit this test in the same diff. The rulesets requiring these checks by
 * name are the backstop.
 */
final class FastChecksTest extends TestCase
{
    private const string ROOT = __DIR__.'/../../..';

    /** The jobs checks.yml takes from gate.yml unchanged. */
    private const array SHARED = ['thresholds', 'dco', 'data-classification', 'asvs', 'corpus', 'install'];

    /** The baseline steps the static job leaves to the suite job. */
    private const array SUITE_ONLY = ['Tests', 'Keep the test report as ASVS evidence'];

    /** The baseline steps the suite job runs before the suite, in order. */
    private const array SUITE_SETUP = [
        'actions/checkout',
        'Set up PHP',
        'Provide an environment file before anything boots the app',
        'Install dependencies',
        'Set up Node',
        'Build the front end',
        'Prepare the application',
        'Harden the audit log',
    ];

    /** 🛑 Every pull request into a branch work lands on, and read access only. */
    public function test_it_runs_on_every_pull_request_into_a_working_branch(): void
    {
        $workflow = self::workflow('checks');

        $this->assertSame([
            'pull_request' => ['branches' => ['development', 'project/**', 'release/**']],
            'workflow_dispatch' => null,
        ], $workflow['on'] ?? null, 'the fast tier no longer runs on every pull request into development, a project branch or a release branch');

        $this->assertSame(['contents' => 'read'], $workflow['permissions'] ?? null);
        $this->assertSame(self::workflow('gate')['env'] ?? null, $workflow['env'] ?? null);
        $this->assertArrayNotHasKey('defaults', $workflow, 'a default shell can drop `-e` from every step');

        foreach (self::jobs('checks') as $id => $job) {
            $this->assertArrayNotHasKey('permissions', $job, "job `{$id}` widens the fast tier's permissions");
        }
    }

    /** The jobs are the gate's shared ones, the static checks and the suite, and no others. */
    public function test_it_runs_the_static_checks_the_suite_and_the_gates_own_jobs(): void
    {
        $jobs = self::jobs('checks');

        $this->assertSame(['static', 'suite', ...self::SHARED], array_keys($jobs));
        $this->assertSame('static checks', $jobs['static']['name'] ?? null);
        $this->assertSame('tests (${{ matrix.shard }}/4)', $jobs['suite']['name'] ?? null);
    }

    /** 🛑 A job shared with the gate is that job, so the gate's rules hold for it. */
    public function test_every_job_it_shares_with_the_gate_is_that_job(): void
    {
        $gate = self::jobs('gate');
        $checks = self::jobs('checks');

        foreach (self::SHARED as $id) {
            $this->assertArrayHasKey($id, $gate, "gate.yml has no `{$id}` job to share");
            $this->assertSame($gate[$id], $checks[$id], "checks.yml's `{$id}` is no longer gate.yml's: change both, or neither");
        }
    }

    /** 🛑 The static job is the baseline without the suite, on the PHP floor. */
    public function test_the_static_job_is_the_baseline_without_the_suite(): void
    {
        $baseline = self::jobs('gate')['baseline'];
        $static = self::jobs('checks')['static'];

        $expected = array_values(array_filter(
            self::onTheFloor(self::stepsOf($baseline)),
            static fn (array $step): bool => ! in_array($step['name'] ?? null, self::SUITE_ONLY, true),
        ));

        $this->assertSame($expected, self::stepsOf($static), 'the static job is no longer the baseline\'s steps without the suite');
        $this->assertSame($baseline['services'] ?? null, $static['services'] ?? null);
        self::assertUnconditional('static', $static);
    }

    /**
     * 🛑 The suite job is the baseline's set-up and then every test, in
     * shards that together run each test once. Pest deals the test classes
     * out in turn, so shard n of t runs every t-th class from the n-th: one
     * shard per matrix value, each told the same total, covers the suite.
     */
    public function test_the_shards_together_run_every_test_once(): void
    {
        $baseline = self::jobs('gate')['baseline'];
        $suite = self::jobs('checks')['suite'];
        self::assertUnconditional('suite', $suite);

        /** @var array{fail-fast?: bool, matrix?: array{shard?: list<int>}} $strategy */
        $strategy = $suite['strategy'] ?? [];
        $shards = $strategy['matrix']['shard'] ?? [];

        $this->assertFalse($strategy['fail-fast'] ?? true, 'one failing shard would cancel the others, and hide what they found');
        $this->assertSame(range(1, count($shards)), $shards, 'the shards are not 1 to n, so some tests run in none of them');
        $this->assertSame('tests (${{ matrix.shard }}/'.count($shards).')', $suite['name'] ?? null);

        $byName = [];

        foreach (self::onTheFloor(self::stepsOf($baseline)) as $step) {
            $byName[self::label($step)] = $step;
        }

        $steps = self::stepsOf($suite);
        $setup = array_slice($steps, 0, count(self::SUITE_SETUP));

        $this->assertSame(
            array_map(static fn (string $name): array => $byName[$name], self::SUITE_SETUP),
            $setup,
            'the suite no longer sets up as the baseline does',
        );

        $this->assertCount(count(self::SUITE_SETUP) + 1, $steps, 'the suite job runs something besides the set-up and the suite');

        $tests = $steps[count(self::SUITE_SETUP)];
        $this->assertSame('Tests', $tests['name'] ?? null);
        $this->assertArrayNotHasKey('if', $tests);
        $this->assertSame($byName['Tests']['env'] ?? null, $tests['env'] ?? null, 'the suite runs in another environment than the baseline\'s');

        $lines = array_values(array_filter(
            array_map('trim', explode("\n", (string) ($tests['run'] ?? ''))),
            static fn (string $line): bool => $line !== '',
        ));

        $this->assertSame('set -o pipefail', $lines[0] ?? null);
        $this->assertSame(
            'if ./vendor/bin/pest --colors=never --shard=${{ matrix.shard }}/'.count($shards).' 2>&1 | tee /tmp/tests.log; then',
            $lines[1] ?? null,
            'the suite no longer runs its shard of every test',
        );
        $this->assertSame(['exit 0', 'fi'], array_slice($lines, 2, 2));
        $this->assertSame('exit 1', $lines[count($lines) - 1] ?? null, 'a failing shard no longer fails');

        foreach ($lines as $line) {
            $this->assertDoesNotMatchRegularExpression('/\|\|\s*(?:true|:|exit\s+0)\b|\bset\s+\+/', $line, 'the suite masks a failure: '.$line);
        }
    }

    /**
     * 🛑 CLAUDE.md's three checks that run however narrow the change, on
     * every pull request: the architecture tests in the static job, and both
     * self-tests in the install job, whose runner reports healthy only once
     * the SPEC 8.5.12 isolation self-test has passed and whose containment
     * service fetches a private asset through the real edge (SPEC 8.12.22).
     */
    public function test_the_architecture_tests_and_both_self_tests_run_on_every_pull_request(): void
    {
        $jobs = self::jobs('checks');

        $architecture = self::stepNamed($jobs['static'], 'Architecture invariants');
        $this->assertSame('./vendor/bin/pest --testsuite=Arch', trim((string) ($architecture['run'] ?? '')));

        $healthy = (string) (self::stepNamed($jobs['install'], 'Every service is healthy, and nothing private is served')['run'] ?? '');
        $this->assertStringContainsString("docker compose logs runner | grep -q 'sandbox isolation self-test passed'", $healthy);
        $this->assertStringContainsString('docker compose run --rm --no-deps containment', $healthy);
    }

    /**
     * Steps with the PHP set to the floor, as the fast tier sets it: the
     * floor from composer.json's `php` constraint (ADR 0007).
     *
     * @param  list<array<string, mixed>>  $steps
     * @return list<array<string, mixed>>
     */
    private static function onTheFloor(array $steps): array
    {
        /** @var array{require: array{php: string}} $composer */
        $composer = json_decode((string) file_get_contents(self::ROOT.'/composer.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(1, preg_match('/^\^(\d+\.\d+)\.\d+$/', $composer['require']['php'], $constraint));
        $floor = $constraint[1] ?? '';

        return array_map(static function (array $step) use ($floor): array {
            if (str_starts_with((string) ($step['uses'] ?? ''), 'shivammathur/setup-php@')) {
                /** @var array<string, mixed> $with */
                $with = $step['with'] ?? [];
                $with['php-version'] = $floor;
                $step['with'] = $with;
            }

            return $step;
        }, $steps);
    }

    /** @param  array<string, mixed>  $job */
    private static function assertUnconditional(string $id, array $job): void
    {
        foreach (['if', 'needs', 'continue-on-error', 'defaults'] as $key) {
            self::assertArrayNotHasKey($key, $job, "job `{$id}` sets `{$key}`, and a skipped required check reads as a pass");
        }

        self::assertSame('ubuntu-latest', $job['runs-on'] ?? null);
    }

    /** @param  array<string, mixed>  $step */
    private static function label(array $step): string
    {
        $uses = (string) ($step['uses'] ?? '');

        return (string) ($step['name'] ?? (str_starts_with($uses, 'actions/checkout@') ? 'actions/checkout' : $uses));
    }

    /**
     * @param  array<string, mixed>  $job
     * @return array<string, mixed>
     */
    private static function stepNamed(array $job, string $name): array
    {
        foreach (self::stepsOf($job) as $step) {
            if (($step['name'] ?? null) === $name) {
                return $step;
            }
        }

        self::fail("no step named `{$name}`");
    }

    /**
     * @param  array<string, mixed>  $job
     * @return list<array<string, mixed>>
     */
    private static function stepsOf(array $job): array
    {
        /** @var list<array<string, mixed>> $steps */
        $steps = $job['steps'] ?? [];

        return $steps;
    }

    /** @return array<string, array<string, mixed>> */
    private static function jobs(string $workflow): array
    {
        /** @var array<string, array<string, mixed>> $jobs */
        $jobs = self::workflow($workflow)['jobs'] ?? [];

        return $jobs;
    }

    /** @return array<string, mixed> */
    private static function workflow(string $name): array
    {
        /** @var array<string, mixed> $workflow */
        $workflow = Yaml::parseFile(self::ROOT.'/.github/workflows/'.$name.'.yml');

        return $workflow;
    }
}
