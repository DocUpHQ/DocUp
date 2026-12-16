<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Unit\Builds;

use App\Builds\BuildFailure;
use App\Builds\FailureClass;
use App\Builds\RunSpecification;
use App\Builds\Stage;
use Tests\TestCase;

/**
 * §8.5.6: "Stages MUST be: `admit`, `plan`, `fetch`, `validate_config`,
 * `environment`, `build`, `collect`, `compose`, `store`, `publish`, `index`,
 * `finalise`, each with its own timeout, retry policy and failure class."
 * (RM-196.)
 *
 * The review found the twelve rows asserted only in the runner-gated
 * end-to-end test, and each stage's timeout and retry policy asserted
 * nowhere. Pinned here, so a change to any of them is a decision a diff
 * shows rather than a drift nobody sees.
 *
 * The failure class is decided per failure, not per stage: each
 * {@see BuildFailure} carries one of §8.5.15's classes, and
 * {@see FailureClass::isRetryable()} decides §8.5.16's retry. There is no
 * per-stage constant to pin, so the third test pins the rule joining the
 * two: only the stages that may retry do, and only infrastructure failures.
 */
final class StageTest extends TestCase
{
    /** In the specification's order, which is the order a build runs them. */
    public function test_the_twelve_stages_run_in_the_order_the_specification_lists(): void
    {
        $this->assertSame(
            ['admit', 'plan', 'fetch', 'validate_config', 'environment', 'build', 'collect', 'compose', 'store', 'publish', 'index', 'finalise'],
            array_map(static fn (Stage $stage): string => $stage->value, Stage::pipeline()),
        );
        $this->assertSame(range(1, 12), array_map(static fn (Stage $stage): int => $stage->sequence(), Stage::pipeline()));
        $this->assertCount(12, Stage::cases(), 'a thirteenth stage is an amendment to §8.5.6, not a new case');
    }

    public function test_each_stage_has_its_own_timeout(): void
    {
        $this->assertSame(
            [
                'admit' => 30,
                'plan' => 60,
                'fetch' => 600,
                'validate_config' => 30,
                'environment' => 900,
                'build' => 1800, // §8.5.18's default wall clock
                'collect' => 300,
                'compose' => 300,
                'store' => 600,
                'publish' => 60,
                'index' => 600,
                'finalise' => 60,
            ],
            array_combine(
                array_map(static fn (Stage $stage): string => $stage->value, Stage::pipeline()),
                array_map(static fn (Stage $stage): int => $stage->timeoutSeconds(), Stage::pipeline()),
            ),
        );
    }

    /**
     * §8.5.18 makes the build's limit the operator's. A run specification
     * refuses more than two hours, so a larger figure is held there rather
     * than failing every build.
     */
    public function test_the_build_stage_takes_the_configured_wall_clock(): void
    {
        config(['builds.limits.wall_clock_seconds' => 3600]);
        $this->assertSame(3600, Stage::Build->timeoutSeconds());

        config(['builds.limits.wall_clock_seconds' => 90_000]);
        $this->assertSame(RunSpecification::MAX_TIMEOUT_SECONDS, Stage::Build->timeoutSeconds());
        $this->assertSame(7200, RunSpecification::MAX_TIMEOUT_SECONDS);

        $this->assertSame(900, Stage::Environment->timeoutSeconds(), 'the setting is the build stage\'s');
    }

    /** The sum the queue's clocks rest on: limits, attempts and the runner's grace. */
    public function test_the_longest_build_counts_every_attempt_and_the_runners_grace(): void
    {
        config(['builds.limits.wall_clock_seconds' => 1800]);

        // Once: 30 + 60 + 30 + 900 + 1800 + 300 + 300 + 60 + 60; three times: 3 x 600.
        $this->assertSame(3540 + 9 * 120 + 3 * 3 * (600 + 120), Stage::longestBuildSeconds());
    }

    /**
     * 🛑 §8.5.16 retries only infrastructure failures, so only the stages
     * whose failure can be infrastructural may retry: three attempts there,
     * one everywhere else. Retrying `build` would run repository code a
     * second time for an answer it already gave.
     */
    public function test_only_fetch_store_and_index_retry_and_only_infrastructure_failures_do(): void
    {
        foreach (Stage::pipeline() as $stage) {
            $retries = in_array($stage, [Stage::Fetch, Stage::Store, Stage::Index], true);

            $this->assertSame($retries, $stage->mayRetry(), $stage->value);
            $this->assertSame($retries ? 3 : 1, $stage->maxAttempts(), $stage->value);
        }

        $this->assertSame(
            [FailureClass::Infra],
            array_values(array_filter(FailureClass::cases(), static fn (FailureClass $class): bool => $class->isRetryable())),
        );
    }

    /**
     * 🛑 Repository code runs in two stages and credentials reach one, and
     * never the same one (§8.5.7, §8.7.10): a credential in a stage that runs
     * the repository's code is a credential the repository can read.
     */
    public function test_repository_code_runs_in_two_stages_and_credentials_reach_one_other(): void
    {
        $this->assertSame(
            [Stage::Environment, Stage::Build],
            array_values(array_filter(Stage::pipeline(), static fn (Stage $stage): bool => $stage->executesRepositoryCode())),
        );
        $this->assertSame(
            [Stage::Fetch],
            array_values(array_filter(Stage::pipeline(), static fn (Stage $stage): bool => $stage->receivesCredentials())),
        );
    }
}
