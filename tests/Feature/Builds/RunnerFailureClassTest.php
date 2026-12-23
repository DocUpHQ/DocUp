<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Builds;

use App\Builds\Runner\CgroupSample;
use App\Builds\Runner\DockerRunnerDriver;
use App\Builds\RunSpecification;
use App\Builds\Sandbox\EgressMode;
use App\Builds\Stage;
use Tests\TestCase;

/**
 * 🛑 RM-569 (§8.5.15): a container's failing exit is classed by the stage
 * that ran. Every one was the author's build command, so a clone cut off by
 * a network fault counted towards disabling their webhooks (§8.5.17), and a
 * failed install read as the generator failing.
 */
final class RunnerFailureClassTest extends TestCase
{
    public function test_a_failing_exit_is_classed_by_its_stage(): void
    {
        $this->assertSame(['source', 'clone_failed'], $this->classify(Stage::Fetch));
        $this->assertSame(['user', 'dependency_install_failed'], $this->classify(Stage::Environment));
        $this->assertSame(['user', 'build_command_failed'], $this->classify(Stage::Build));
    }

    /** @return array{0: ?string, 1: ?string} */
    private function classify(Stage $stage): array
    {
        $spec = new RunSpecification(
            buildId: str_repeat('a', 32),
            stage: $stage,
            imageKey: 'mkdocs',
            command: ['true'],
            environment: [],
            volume: 'docup-ws-test',
            workdir: '/workspace/source',
            timeoutSeconds: 60,
            egress: EgressMode::None,
        );

        $classify = new \ReflectionMethod(DockerRunnerDriver::class, 'classify');

        /** @var array{0: ?string, 1: ?string} */
        return $classify->invoke(new DockerRunnerDriver, 1, new CgroupSample(sampled: true), false, false, false, false, null, 0, false, $spec);
    }
}
