<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Unit\Builds;

use App\Builds\Toolchain\ToolchainPlan;
use App\Config\ConfigParser;
use App\Config\ConfigRefused;
use App\Config\ConfigRejection;
use App\Config\DocupConfig;
use App\Config\HtmlContext;
use PHPUnit\Framework\TestCase;

/**
 * What {@see ToolchainPlan} decides from a repository's configuration before
 * any container starts: which generator, which formats, and the commands it
 * writes into the build's scripts.
 *
 * 🛑 Every value a repository supplies reaches the shell single-quoted. The
 * schema lets a path hold a quote, a space or `$(...)`, so the quoting is the
 * only thing that keeps one of them a single argument.
 */
final class ToolchainPlanTest extends TestCase
{
    /**
     * 🛑 Each `python.install` entry becomes one command, with every value
     * the repository chose quoted: a requirements file, a package path and
     * its extras, by pip, uv or setuptools.
     */
    public function test_each_python_install_entry_becomes_one_quoted_command(): void
    {
        $script = (string) $this->plan(<<<'YAML'
            version: 2
            toolchain: mkdocs
            python:
              install:
                - requirements: "docs/it's $(touch pwned).txt"
                - path: .
                  extra_requirements: [docs, "a b"]
                - path: packages/core
                  method: uv
                - path: tools/
                  method: setuptools
                - path: plain
                  method: pip
            YAML, ['mkdocs.yml'])->environmentScript();

        foreach ([
            "python -m pip install --no-input -r 'docs/it'\\''s \$(touch pwned).txt'",
            "python -m pip install --no-input '.[docs,a b]'",
            // RM-791 (B14-15): neither uv nor setuptools is in the images, so pip installs both.
            "python -m pip install --no-input './packages/core'",
            "python -m pip install --no-input './tools/'",
            // 🛑 RM-577: a bare directory name is a path, never a PyPI package of that name.
            "python -m pip install --no-input './plain'",
        ] as $command) {
            $this->assertStringContainsString($command, $script);
        }

        $this->assertStringNotContainsString("'./plain[]'", $script, 'a path with no extras takes no brackets');
        $this->assertStringNotContainsString("install --no-input 'plain'", $script, '🛑 a bare name went to PyPI');
    }

    /**
     * 🛑 What the install stage installs, the build stage can import (RM-389).
     *
     * They are two containers that share the workspace and nothing else, so
     * both have to use an environment that is in it. That the packages are
     * there afterwards is shown in the sandbox, by the Sphinx starter site in
     * `GeneratorConformanceTest`.
     */
    public function test_python_packages_go_where_the_build_stage_finds_them(): void
    {
        $create = 'python -m venv --system-site-packages "$DOCUP_VIRTUALENV_PATH"';
        $use = 'export VIRTUAL_ENV="$DOCUP_VIRTUALENV_PATH" PATH="$DOCUP_VIRTUALENV_PATH/bin:$PATH"';

        $plan = $this->plan("version: 2\ntoolchain: sphinx\npython:\n  install:\n    - requirements: r.txt\n", ['conf.py']);
        $script = (string) $plan->environmentScript();

        $this->assertMatchesRegularExpression(
            '/'.preg_quote($create, '/').'.*'.preg_quote($use, '/').'.*pip install --no-input -r/s',
            $script,
            'made, then used, then installed into',
        );
        $this->assertMatchesRegularExpression('/'.preg_quote($use, '/').'.*sphinx-build/s', $plan->buildScript());

        // Nothing to install is still no container at all.
        $this->assertNull($this->plan("version: 2\ntoolchain: sphinx\n", ['conf.py'])->environmentScript());

        // An author who makes the environment replaces DocUp's, and it is still used.
        $own = (string) $this->plan(<<<'YAML'
            version: 2
            toolchain: sphinx
            build:
              jobs:
                create_environment:
                  - uv venv "$READTHEDOCS_VIRTUALENV_PATH"
                install:
                  - uv pip install -r r.txt
            YAML, ['conf.py'])->environmentScript();
        $this->assertStringNotContainsString($create, $own);
        $this->assertStringContainsString($use, $own);

        // A generator that is not a Python package has no use for one.
        $node = $this->plan("version: 2\ntoolchain: vitepress\n", ['.vitepress/config.mjs']);
        $this->assertStringNotContainsString('DOCUP_VIRTUALENV_PATH', $node->environmentScript().$node->buildScript());
    }

    /**
     * An install entry naming neither a requirements file nor a path becomes
     * no command, and the entries after it still install. The schema refuses
     * such an entry before a plan exists; the plan does not depend on that,
     * as {@see DocupConfig::pythonInstall()} does not.
     */
    public function test_an_install_entry_naming_nothing_is_skipped_and_the_rest_still_install(): void
    {
        $config = new DocupConfig('.docup.yaml', [
            'version' => 2,
            'toolchain' => 'mkdocs',
            'python' => ['install' => [['method' => 'pip'], ['requirements' => 'requirements.txt']]],
        ], hash('sha256', 'fixture'));

        $script = (string) ToolchainPlan::resolve(
            config: $config,
            sourcePath: '',
            presentFiles: ['mkdocs.yml'],
            htmlContext: HtmlContext::fromCloneUrl('https://github.com/docup/fixture.git', 'main'),
        )->environmentScript();

        $this->assertStringContainsString("python -m pip install --no-input -r 'requirements.txt'", $script);
        $this->assertStringNotContainsString("install --no-input ''", $script);
    }

    /**
     * A toolchain is inferred only from exactly one match. None is refused,
     * and so are two, by name: guessing between generators would build
     * something the author did not write.
     */
    public function test_a_toolchain_is_inferred_only_from_one_unambiguous_match(): void
    {
        $this->assertRefused(
            ConfigRejection::NoToolchain,
            'no generator could be inferred from the checkout',
            static fn (): ToolchainPlan => self::resolve("version: 2\n", ['README.md']),
        );
        $this->assertRefused(
            ConfigRejection::NoToolchain,
            'the checkout matches several generators: mkdocs, sphinx',
            static fn (): ToolchainPlan => self::resolve("version: 2\n", ['mkdocs.yml', 'conf.py']),
        );

        $this->assertStringContainsString('mkdocs', $this->plan("version: 2\n", ['mkdocs.yml'])->buildScript());
    }

    /** A generator that needs its configuration file is refused without one, naming where it looked. */
    public function test_a_generator_that_needs_a_configuration_file_is_refused_without_one(): void
    {
        $this->assertRefused(
            ConfigRejection::MissingGeneratorConfiguration,
            'Sphinx needs one of: conf.py, docs/conf.py, source/conf.py',
            static fn (): ToolchainPlan => self::resolve("version: 2\ntoolchain: sphinx\n", ['index.rst']),
        );
    }

    /** The repository's own build commands replace the generator's, and need no configuration file. */
    public function test_build_commands_replace_the_generators_own(): void
    {
        $script = $this->plan("version: 2\ntoolchain: sphinx\nbuild:\n  commands:\n    - make html\n", ['Makefile'])->buildScript();

        $this->assertStringContainsString('make html', $script);
        $this->assertStringNotContainsString('sphinx-build', $script);
    }

    /**
     * HTML is always built, and first. Another format is built only when
     * asked for, in the order asked, and only when the generator can build
     * it: MkDocs has no PDF or EPUB, so `all` gives it HTML and a zip.
     */
    public function test_only_formats_the_generator_builds_are_built_and_html_first(): void
    {
        $this->assertSame(
            ['html', 'epub', 'pdf'],
            $this->plan("version: 2\ntoolchain: sphinx\nformats: [epub, pdf]\n", ['conf.py'])->formats(),
        );
        $this->assertSame(
            ['html', 'htmlzip'],
            $this->plan("version: 2\ntoolchain: mkdocs\nformats: all\n", ['mkdocs.yml'])->formats(),
        );
        $this->assertSame(['html'], $this->plan("version: 2\ntoolchain: mkdocs\n", ['mkdocs.yml'])->formats());
    }

    /**
     * The generator inferred is the one the checkout matched. Sphinx, not
     * the MkDocs an undeclared toolchain would otherwise fall back to, so
     * the test cannot pass by coinciding with the default.
     */
    public function test_the_inferred_generator_is_the_one_that_matched(): void
    {
        $environment = $this->plan("version: 2\n", ['conf.py'])->environment();

        $this->assertSame('sphinx', $environment['DOCUP_TOOLCHAIN']);
        $this->assertSame('/workspace/source/conf.py', $environment['DOCUP_CONFIGURATION']);
    }

    /**
     * The source path is a directory inside the checkout, whatever slashes
     * it was written with, and the configuration is found inside it. The
     * root is the checkout itself, with no trailing slash.
     */
    public function test_the_source_directory_is_the_source_path_inside_the_checkout(): void
    {
        $nested = self::resolveAt('/docs/api/', "version: 2\ntoolchain: sphinx\n", ['conf.py'])->environment();

        $this->assertSame('/workspace/source/docs/api', $nested['DOCUP_SOURCE_DIR']);
        $this->assertSame('/workspace/source/docs/api/conf.py', $nested['DOCUP_CONFIGURATION']);
        $this->assertSame('/workspace/source/docs/api', $nested['DOCUP_CONFIGURATION_DIR']);

        foreach (['', '/'] as $root) {
            $this->assertSame(
                '/workspace/source',
                self::resolveAt($root, "version: 2\ntoolchain: sphinx\n", ['conf.py'])->environment()['DOCUP_SOURCE_DIR'],
            );
        }
    }

    /**
     * With the repository's own build commands there is no generator
     * configuration: the variable is empty rather than a guess, and its
     * directory is the source directory, not `dirname('')`'s `.`.
     */
    public function test_build_commands_leave_no_configuration_and_its_directory_the_source(): void
    {
        $environment = self::resolveAt(
            'docs',
            "version: 2\ntoolchain: sphinx\nbuild:\n  commands:\n    - make html\n",
            ['Makefile'],
        )->environment();

        $this->assertSame('', $environment['DOCUP_CONFIGURATION']);
        $this->assertSame('/workspace/source/docs', $environment['DOCUP_CONFIGURATION_DIR']);
    }

    /**
     * 🛑 Every hook runs in the sandbox's own stages (§8.5.7), each in its
     * place: `post_checkout` before the system dependencies in the
     * environment script, and `pre_build` before the formats and
     * `post_build` after them in the build script.
     */
    public function test_each_hook_runs_in_its_own_stage_and_in_order(): void
    {
        $plan = $this->plan(
            "version: 2\ntoolchain: mkdocs\nbuild:\n  jobs:\n"
            ."    post_checkout: ['echo checked-out']\n"
            ."    pre_system_dependencies: ['echo dependencies']\n"
            ."    pre_build: ['echo before']\n"
            ."    post_build: ['echo after']\n",
            ['mkdocs.yml'],
        );

        $setup = self::sections((string) $plan->environmentScript());
        $this->assertSame(['post_checkout', 'system_dependencies'], array_slice($setup, 0, 2));

        $build = self::sections($plan->buildScript());
        $this->assertSame('pre_build', $build[0]);
        $this->assertSame('build:html', $build[1]);
        $this->assertSame('post_build', $build[array_key_last($build)]);

        $this->assertStringContainsString('echo checked-out', (string) $plan->environmentScript());
        $this->assertStringContainsString('echo after', $plan->buildScript());
    }

    /**
     * @param  callable(): ToolchainPlan  $resolve
     */
    private function assertRefused(ConfigRejection $rejection, string $detail, callable $resolve): void
    {
        try {
            $resolve();
            $this->fail("not refused: expected {$rejection->identifier()}");
        } catch (ConfigRefused $refused) {
            $this->assertSame($rejection, $refused->rejection);
            $this->assertSame($detail, $refused->detail);
        }
    }

    /** @param  list<string>  $presentFiles */
    private function plan(string $yaml, array $presentFiles): ToolchainPlan
    {
        return self::resolve($yaml, $presentFiles);
    }

    /** @param  list<string>  $presentFiles */
    private static function resolve(string $yaml, array $presentFiles): ToolchainPlan
    {
        return self::resolveAt('', $yaml, $presentFiles);
    }

    /** @param  list<string>  $presentFiles */
    private static function resolveAt(string $sourcePath, string $yaml, array $presentFiles): ToolchainPlan
    {
        return ToolchainPlan::resolve(
            config: ConfigParser::parse($yaml, '.docup.yaml'),
            sourcePath: $sourcePath,
            presentFiles: $presentFiles,
            htmlContext: HtmlContext::fromCloneUrl('https://github.com/docup/fixture.git', 'main'),
        );
    }

    /**
     * The names of a script's sections, in order.
     *
     * @return list<string>
     */
    private static function sections(string $script): array
    {
        preg_match_all('/--- (\\S+) ---/', $script, $matches);

        return $matches[1];
    }
}
