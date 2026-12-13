<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Unit\Builds;

use App\Builds\BuildEnvironment;
use PHPUnit\Framework\TestCase;

/**
 * §8.4.12's `project_bound` opt-in, which is not implemented (RM-109).
 *
 * The default `agnostic` mode withholds the project scope, and that is what
 * keeps a build reusable by every project that mounts its component (§8.7.9).
 * A caller asking for the opt-in must be refused loudly, not handed the default
 * mode as though it had been granted.
 */
final class BuildEnvironmentTest extends TestCase
{
    public function test_the_project_bound_mode_is_refused(): void
    {
        $environment = new BuildEnvironment('docs.example.invalid', 'fixture', 'https://github.com/docup/fixture.git', 'main', str_repeat('0', 40), 'main');

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('build_context_mode: project_bound is not implemented (§8.4.12)');

        $environment->forContainer(true);
    }
}
