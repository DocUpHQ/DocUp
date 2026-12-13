<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Unit\Builds;

use App\Builds\BuildEnvironment;
use PHPUnit\Framework\TestCase;

/**
 * The build environment's two promises that no container is needed to check.
 *
 * §8.4.12's `project_bound` opt-in is not implemented (RM-109). The default
 * `agnostic` mode withholds the project scope, and that is what keeps a build
 * reusable by every project that mounts its component (§8.7.9). A caller asking
 * for the opt-in must be refused loudly, not handed the default mode as though
 * it had been granted.
 *
 * §8.4.13 owes the migration guide "the full 14-variable table", and the
 * names are derived from what is injected rather than restated.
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

    /**
     * §8.4.13: the fourteen `READTHEDOCS_*` names are Read the Docs' own
     * predefined variables, and the list is read from the injection. So a
     * variable dropped from it, or one added under the prefix, changes this
     * list before it reaches the migration guide.
     */
    public function test_the_read_the_docs_aliases_are_its_fourteen_predefined_names(): void
    {
        $this->assertSame(
            [
                'READTHEDOCS',
                'READTHEDOCS_CANONICAL_URL',
                'READTHEDOCS_GIT_CLONE_URL',
                'READTHEDOCS_GIT_COMMIT_HASH',
                'READTHEDOCS_GIT_IDENTIFIER',
                'READTHEDOCS_LANGUAGE',
                'READTHEDOCS_OUTPUT',
                'READTHEDOCS_PRODUCTION_DOMAIN',
                'READTHEDOCS_PROJECT',
                'READTHEDOCS_REPOSITORY_PATH',
                'READTHEDOCS_VERSION',
                'READTHEDOCS_VERSION_NAME',
                'READTHEDOCS_VERSION_TYPE',
                'READTHEDOCS_VIRTUALENV_PATH',
            ],
            BuildEnvironment::readTheDocsAliases(),
        );
    }
}
