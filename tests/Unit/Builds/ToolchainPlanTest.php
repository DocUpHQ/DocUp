<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Unit\Builds;

use App\Builds\Toolchain\ToolchainPlan;
use App\Config\ConfigParser;
use App\Config\ConfigRefused;
use App\Config\ConfigRejection;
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
            "uv pip install --no-input 'packages/core'",
            "python 'tools/setup.py' install",
            "python -m pip install --no-input 'plain'",
        ] as $command) {
            $this->assertStringContainsString($command, $script);
        }

        $this->assertStringNotContainsString("'plain[]'", $script, 'a path with no extras takes no brackets');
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
        return ToolchainPlan::resolve(
            config: ConfigParser::parse($yaml, '.docup.yaml'),
            sourcePath: '',
            presentFiles: $presentFiles,
            htmlContext: HtmlContext::fromCloneUrl('https://github.com/docup/fixture.git', 'main'),
        );
    }
}
