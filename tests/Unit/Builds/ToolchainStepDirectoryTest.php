<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Unit\Builds;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * 🛑 RM-718 (§8.4.3): no preset step leaves the build in another directory.
 *
 * The htmlzip and PDF steps changed directory with a plain `cd`, which the
 * steps after them inherited, so a `post_build` hook ran in the output or
 * LaTeX directory instead of the source and failed whenever the build also
 * made a PDF or an HTML zip. A `cd` belongs inside a subshell.
 */
final class ToolchainStepDirectoryTest extends TestCase
{
    public function test_every_cd_in_a_preset_is_inside_a_subshell(): void
    {
        $checked = 0;

        foreach (glob(dirname(__DIR__, 3).'/resources/toolchains/*.yaml') ?: [] as $file) {
            $preset = Yaml::parseFile($file);
            $this->assertIsArray($preset);

            foreach (self::steps($preset) as $step) {
                $checked++;
                $this->assertDoesNotMatchRegularExpression(
                    '/(^|&&|;|\|\|)\s*cd\s/',
                    $step,
                    basename($file).': a step changes directory for every step after it: '.$step,
                );
            }
        }

        $this->assertGreaterThan(20, $checked, 'no preset steps were read, so this measured nothing');
    }

    /**
     * 🛑 RM-720 (§8.7.11): each preset finds every configuration file name its
     * generator loads. VitePress's own TypeScript starter (`config.mts`) was
     * refused, and a Docusaurus or Astro site with a `.cjs`, `.mts` or `.cts`
     * file built without the address it is served from.
     */
    public function test_each_preset_names_every_configuration_file_its_generator_loads(): void
    {
        $expected = [
            'vitepress' => ['.vitepress/config.mts', 'docs/.vitepress/config.mts'],
            'docusaurus' => ['docusaurus.config.cjs', 'docusaurus.config.mts', 'docusaurus.config.cts'],
            'starlight' => ['astro.config.cjs', 'astro.config.mts', 'astro.config.cts'],
        ];

        foreach ($expected as $key => $names) {
            $preset = Yaml::parseFile(dirname(__DIR__, 3).'/resources/toolchains/'.$key.'.yaml');
            $this->assertIsArray($preset);

            foreach ($names as $name) {
                $this->assertContains($name, (array) ($preset['detect'] ?? []), $key.' does not detect '.$name);
                $this->assertContains($name, (array) ($preset['configuration']['candidates'] ?? []), $key.' does not read '.$name);
            }
        }
    }

    /**
     * Every shell step in a preset, outside any parentheses.
     *
     * @param  array<array-key, mixed>  $node
     * @return list<string>
     */
    private static function steps(array $node): array
    {
        $steps = [];

        foreach ($node as $value) {
            if (is_array($value)) {
                $steps = [...$steps, ...self::steps($value)];
            } elseif (is_string($value) && str_contains($value, '$DOCUP_')) {
                // What a subshell holds does not leak, so it is taken out before the check.
                $steps[] = (string) preg_replace('/\([^()]*\)/', '', $value);
            }
        }

        return $steps;
    }
}
