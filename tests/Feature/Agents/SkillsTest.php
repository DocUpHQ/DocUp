<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Agents;

use App\Builds\Toolchain\ToolchainPresets;
use App\Config\ConfigParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Yaml\Yaml;
use Tests\Feature\Builds\GeneratorConformanceTest;
use Tests\TestCase;

/**
 * The skills DocUp publishes for writing documentation are well formed, and
 * cover every toolchain DocUp ships (§8.25).
 *
 * A skill that breaks its format is not refused: the agent leaves it out and
 * says nothing. So the format's own rules (agentskills.io/specification) are
 * checked here. The scripts the skills carry are tested in
 * `tests/Skills/test_scripts.py`, which runs beside this suite because the
 * application images hold no Python, and the starter sites are built for real
 * in {@see GeneratorConformanceTest}.
 */
final class SkillsTest extends TestCase
{
    #[Test]
    #[DataProvider('skills')]
    public function a_skill_follows_the_format(string $skill): void
    {
        [$front, $body] = $this->read($skill);

        $this->assertSame($skill, $front['name'] ?? null, 'a skill is named after its directory');
        $this->assertMatchesRegularExpression('/^[a-z0-9]+(-[a-z0-9]+)*$/', $skill);
        $this->assertLessThanOrEqual(64, strlen($skill));

        $description = $front['description'] ?? null;
        $this->assertIsString($description);
        $this->assertLessThanOrEqual(1024, mb_strlen($description));
        // The description is all an agent sees when it decides whether to read the skill.
        $this->assertStringContainsString('Use it when', $description);

        $this->assertSame('Apache-2.0', $front['license'] ?? null);
        $this->assertIsString($front['compatibility'] ?? null);
        $this->assertLessThanOrEqual(500, mb_strlen($front['compatibility']));
        $this->assertSame([], array_diff(array_keys($front), ['name', 'description', 'license', 'compatibility', 'metadata', 'allowed-tools']));

        foreach ((array) ($front['metadata'] ?? []) as $value) {
            $this->assertIsString($value, 'metadata maps strings to strings');
        }

        // "Keep your main SKILL.md under 500 lines", and under about 5,000 tokens.
        $this->assertLessThan(500, substr_count($body, "\n"));
        $this->assertLessThan(20_000, strlen($body));
    }

    #[Test]
    #[DataProvider('skills')]
    public function everything_a_skill_points_at_is_there(string $skill): void
    {
        $directory = base_path("skills/{$skill}");

        foreach ($this->markdown($directory) as $page) {
            $prose = $this->prose((string) file_get_contents($page));

            preg_match_all('/\]\(([^)\s]+)\)/', $prose, $links);

            foreach ($links[1] as $link) {
                if ($link === '…' || str_starts_with($link, 'https://')) {
                    continue;
                }

                $this->assertFileExists(dirname($page).'/'.explode('#', $link)[0], "{$page} links to {$link}");
            }

            // A file a skill names is in that skill, or in the one it is used with.
            preg_match_all('#(?<![\w/.])((?:assets|scripts|references)/[\w./-]*\w)#', $prose, $files);

            foreach (array_unique($files[1]) as $file) {
                $this->assertTrue(
                    file_exists("{$directory}/{$file}") || file_exists(base_path("skills/writing-docs/{$file}")),
                    "{$page} names {$file}, which no skill has",
                );
            }
        }
    }

    /** A toolchain DocUp builds and no skill teaches would be the one somebody asks for. */
    #[Test]
    public function every_toolchain_has_a_skill_with_a_starter_site(): void
    {
        $taught = array_map(static fn (string $key): string => $key.'-docs', array_keys(ToolchainPresets::all()));
        $this->assertSame([], array_diff($taught, self::names()));

        foreach (ToolchainPresets::all() as $key => $preset) {
            [, $body] = $this->read($key.'-docs');
            $starters = glob(base_path("skills/{$key}-docs/assets/starter*")) ?: [];
            $this->assertNotSame([], $starters, "{$key}-docs has no starter site");

            foreach ($starters as $starter) {
                $yaml = (string) file_get_contents("{$starter}/.docup.yaml");
                $this->assertSame($key, ConfigParser::parse($yaml, '.docup.yaml')->declaredToolchain());
                $this->assertStringContainsString(
                    "```yaml\n".trim($yaml)."\n```",
                    $body,
                    "{$key}-docs shows another .docup.yaml than its starter's",
                );

                $found = array_filter($preset->detect, static fn (string $file): bool => is_file("{$starter}/{$file}"));
                $this->assertNotSame([], $found, "DocUp would not recognise {$starter}");
            }
        }
    }

    /** What the starters install is exact, so that a site built today builds the same next year. */
    #[Test]
    public function the_starter_sites_pin_what_they_install(): void
    {
        foreach (glob(base_path('skills/*/assets/starter*/package.json')) ?: [] as $file) {
            $package = json_decode((string) file_get_contents($file), true, 16, JSON_THROW_ON_ERROR);
            $this->assertIsArray($package);

            foreach ([...($package['dependencies'] ?? []), ...($package['devDependencies'] ?? [])] as $name => $version) {
                $this->assertMatchesRegularExpression('/^\d+\.\d+\.\d+$/', $version, "{$file} does not pin {$name}");
            }
        }

        foreach ([...(glob(base_path('skills/*/assets/starter*/requirements.txt')) ?: []), ...(glob(base_path('skills/*/assets/starter*/docs/requirements.txt')) ?: [])] as $file) {
            foreach (array_filter(explode("\n", (string) file_get_contents($file))) as $line) {
                $this->assertMatchesRegularExpression('/^[\w.-]+==[\d.]+$/', $line, "{$file} does not pin {$line}");
            }
        }
    }

    /**
     * The three generators that write their address into every page can be
     * given another host's. DocUp gives its own (RM-388), so a starter that
     * worked DocUp's out would be teaching a rule that is not needed.
     */
    #[Test]
    public function the_starters_that_need_an_address_can_be_given_one(): void
    {
        foreach (['docusaurus-docs/assets/starter/docusaurus.config.js', 'vitepress-docs/assets/starter/docs/.vitepress/config.mjs', 'starlight-docs/assets/starter/astro.config.mjs'] as $file) {
            $configuration = (string) file_get_contents(base_path("skills/{$file}"));

            $this->assertStringContainsString("const base = process.env.DOCS_BASE_URL ?? '/';", $configuration);
            $this->assertStringNotContainsString('DOCUP_VERSION_NAME', $configuration);
        }
    }

    #[Test]
    public function the_marketplace_and_the_readme_list_every_skill(): void
    {
        $marketplace = json_decode((string) file_get_contents(base_path('.claude-plugin/marketplace.json')), true, 16, JSON_THROW_ON_ERROR);
        $this->assertIsArray($marketplace);

        $plugin = $marketplace['plugins'][0];
        // The plugin is this directory and nothing else of DocUp's, so that nobody installs the application.
        $this->assertSame('./skills', $plugin['source']);
        $listed = array_map(static fn (string $path): string => substr($path, 2), $plugin['skills']);
        sort($listed);
        $this->assertSame(self::names(), $listed);

        $readme = (string) file_get_contents(base_path('skills/README.md'));
        $this->assertStringContainsString("/plugin install {$plugin['name']}@{$marketplace['name']}", $readme);

        foreach (self::names() as $skill) {
            $this->assertStringContainsString("| `{$skill}` |", $readme);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function skills(): iterable
    {
        foreach (self::names() as $skill) {
            yield $skill => [$skill];
        }
    }

    /** @return list<string> */
    private static function names(): array
    {
        $names = array_map(basename(...), glob(dirname(__DIR__, 3).'/skills/*', GLOB_ONLYDIR) ?: []);
        sort($names);

        return $names;
    }

    /** @return array{array<string, mixed>, string} the front matter, and what follows it */
    private function read(string $skill): array
    {
        $parts = explode("\n---\n", (string) file_get_contents(base_path("skills/{$skill}/SKILL.md")), 2);
        $this->assertCount(2, $parts, "{$skill} has no front matter");
        $this->assertStringStartsWith("---\n", $parts[0]);
        $front = Yaml::parse(substr($parts[0], 4));
        $this->assertIsArray($front);

        return [$front, $parts[1]];
    }

    /** @return list<string> a skill's own pages, without its starter sites' */
    private function markdown(string $directory): array
    {
        return [...(glob("{$directory}/*.md") ?: []), ...(glob("{$directory}/references/*.md") ?: [])];
    }

    /** A page without its examples, whose links and files belong to somebody's site. */
    private function prose(string $markdown): string
    {
        return (string) preg_replace('/^(\s*)(`{3,})[^\n]*\n.*?^\1\2\s*$/ms', '', $markdown);
    }
}
