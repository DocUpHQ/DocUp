<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Unit\Builds;

use App\Builds\BuildEnvironment;
use App\Builds\EnvironmentScope;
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

    /**
     * 🛑 §8.7.10: what enters a container is the installation scope and the
     * component scope, whole, and nothing of the project scope.
     *
     * `ArchitectureTest` asserts the absence of the project names. This holds
     * the rest: both permitted scopes arrive in full, so a container is not
     * quietly handed half of what its build scripts read.
     */
    public function test_a_container_gets_the_installation_and_component_scopes_and_nothing_else(): void
    {
        $environment = $this->environment();
        $scopes = $environment->byScope();

        $this->assertSame(
            [...$scopes[EnvironmentScope::Installation->value], ...$scopes[EnvironmentScope::Component->value]],
            $environment->forContainer(),
        );

        foreach (array_keys($scopes[EnvironmentScope::Project->value]) as $name) {
            $this->assertArrayNotHasKey($name, $environment->forContainer(), "{$name} is project-scoped");
        }
    }

    /**
     * DocUp's own names carry the same values as their Read the Docs twins,
     * so a build script may read either. §8.4.5: `$DOCUP_OUTPUT` and
     * `$READTHEDOCS_OUTPUT` are one directory, not two that are merged
     * afterwards.
     */
    public function test_each_docup_variable_carries_its_read_the_docs_twins_value(): void
    {
        $container = $this->environment()->forContainer();

        $twins = [
            'DOCUP' => 'READTHEDOCS',
            'DOCUP_OUTPUT' => 'READTHEDOCS_OUTPUT',
            'DOCUP_VIRTUALENV_PATH' => 'READTHEDOCS_VIRTUALENV_PATH',
            'DOCUP_REPOSITORY_PATH' => 'READTHEDOCS_REPOSITORY_PATH',
            'DOCUP_PRODUCTION_DOMAIN' => 'READTHEDOCS_PRODUCTION_DOMAIN',
            'DOCUP_GIT_CLONE_URL' => 'READTHEDOCS_GIT_CLONE_URL',
            'DOCUP_GIT_IDENTIFIER' => 'READTHEDOCS_GIT_IDENTIFIER',
            'DOCUP_GIT_COMMIT_HASH' => 'READTHEDOCS_GIT_COMMIT_HASH',
            'DOCUP_VERSION_NAME' => 'READTHEDOCS_VERSION_NAME',
            'DOCUP_VERSION_TYPE' => 'READTHEDOCS_VERSION_TYPE',
        ];

        foreach ($twins as $docup => $readTheDocs) {
            $this->assertArrayHasKey($docup, $container);
            $this->assertSame($container[$readTheDocs], $container[$docup], "{$docup} differs from {$readTheDocs}");
        }

        $this->assertSame('True', $container['DOCUP'], 'the literal Read the Docs sets, which conf.py files compare against');
        $this->assertSame(BuildEnvironment::OUTPUT_PATH, $container['DOCUP_OUTPUT']);
        $this->assertSame('fixture', $container['DOCUP_COMPONENT'], "the component's key, never a project slug");
        $this->assertSame('v2.1', $container['DOCUP_VERSION_NAME'], "the ref's label");
        $this->assertSame('tag', $container['DOCUP_VERSION_TYPE']);
    }

    /**
     * 🛑 §8.7.11's `$DOCUP_BASE_PATH` is the one project-derived value a
     * container may see, and only under `injected`. Under `relative` it is
     * absent, not empty: a template reading `${DOCUP_BASE_PATH:-}` would
     * prepend an empty value as `/`.
     */
    public function test_the_base_path_is_present_when_injected_and_absent_otherwise(): void
    {
        $this->assertArrayNotHasKey('DOCUP_BASE_PATH', $this->environment()->forContainer());

        $injected = $this->environment(basePath: '/handbook/');

        $this->assertSame('/handbook/', $injected->forContainer()['DOCUP_BASE_PATH']);
        $this->assertArrayHasKey('DOCUP_BASE_PATH', $injected->byScope()[EnvironmentScope::Component->value], 'in the scope whose contents are in the content key');
    }

    private function environment(?string $basePath = null): BuildEnvironment
    {
        return new BuildEnvironment(
            productionDomain: 'docs.example.invalid',
            componentKey: 'fixture',
            cloneUrl: 'https://github.com/docup/fixture.git',
            refIdentifier: 'v2.1',
            commitSha: str_repeat('a', 40),
            versionLabel: 'v2.1',
            versionType: 'tag',
            basePath: $basePath,
        );
    }
}
