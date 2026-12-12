<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Unit\Builds;

use App\Audit\CanonicalJson;
use App\Builds\BuildPlan;
use App\Builds\Fragments\FragmentDigest;
use App\Builds\Toolchain\ToolchainPlan;
use App\Builds\Toolchain\ToolchainPresets;
use App\Composition\SinglePass\AntoraPlaybook;
use App\Config\ConfigParser;
use App\Config\HtmlContext;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;
use Tests\Support\GeneratorFixtures;
use Tests\Support\SinglePassFixture;
use Tests\Unit\Composition\SlotFactory;

/**
 * 🛑 §8.5.2 and §8.5.19: what DocUp writes into a build is pinned to the two
 * version numbers that invalidate old builds.
 *
 * The plan digest and the fragment digest describe a build's inputs: the
 * commits, the configuration file and the image. Neither covers what DocUp
 * itself writes into the container: the preset scripts, the variables
 * (edit links among them) and the single-pass playbook. A change there
 * reaches no version whose sources are unchanged. The short-circuit
 * refuses the rebuild, §8.7.9's reuse finds the old component build, and
 * the fragment cache serves the old output. The only levers are
 * `BuildPlan::PIPELINE_VERSION`, which the plan digest and §8.7.9's
 * content key carry, and `FragmentDigest::FRAGMENT_VERSION`.
 *
 * So this file renders all of it, for every preset, and compares its
 * digest with the one recorded beside the two versions. A change to what is
 * rendered fails here until both versions move and the record is updated,
 * in the same change.
 */
final class OutputContractTest extends TestCase
{
    private const RECORD = __DIR__.'/output-contract.json';

    /** A fixed context, so the edit-link variables are part of what is pinned. */
    private const CLONE_URL = 'https://github.com/docup/fixture.git';

    public function test_what_a_build_is_given_is_what_these_versions_were_recorded_for(): void
    {
        $record = $this->record();

        $this->assertSame(
            ['pipeline' => $record['pipeline_version'], 'fragment' => $record['fragment_version']],
            ['pipeline' => BuildPlan::PIPELINE_VERSION, 'fragment' => FragmentDigest::FRAGMENT_VERSION],
            'a version moved: record it, and the digest it moved for, in tests/Unit/Builds/output-contract.json',
        );

        $this->assertSame(
            $record['digest'],
            $this->digest(),
            '🛑 what DocUp writes into a build changed, so a version whose sources are unchanged would keep '
                .'its old build (§8.5.2, §8.5.19). Bump BuildPlan::PIPELINE_VERSION and '
                .'FragmentDigest::FRAGMENT_VERSION, then record both and this digest in '
                .'tests/Unit/Builds/output-contract.json.',
        );
    }

    /**
     * The guard is only as wide as what it renders.
     *
     * Every preset is in it, and so are the edit links, which reach a build
     * through variables and the playbook and through no digest input.
     * Rendered twice, because a digest that varied between runs would fail
     * at random rather than when something changed.
     */
    public function test_the_rendering_covers_every_preset_and_the_edit_links(): void
    {
        $rendered = $this->rendered();
        $presets = array_keys($rendered['presets']);
        $names = ToolchainPresets::names();
        sort($presets);
        sort($names);

        $this->assertSame($names, $presets, 'every preset is rendered');

        $this->assertSame(
            'https://github.com/docup/fixture/edit/main/{path}',
            $rendered['presets']['mkdocs']['environment']['DOCUP_EDIT_URL_TEMPLATE'] ?? null,
        );
        /** @var array{content: array{sources: list<array<string, string>>}} $playbook */
        $playbook = Yaml::parse($rendered['single_pass']['playbook']);

        $this->assertSame(
            'https://github.com/docup/handbook/edit/main/{path}',
            $playbook['content']['sources'][0]['edit_url'] ?? null,
        );

        $this->assertSame($this->digest(), $this->digest(), 'the rendering is deterministic');
    }

    private function digest(): string
    {
        return hash('sha256', CanonicalJson::encode($this->rendered()));
    }

    /**
     * Everything DocUp writes into a build that no digest input covers.
     *
     * @return array{
     *     presets: array<string, array{environment: array<string, string>, environment_script: string|null, build_script: string}>,
     *     single_pass: array{playbook: string, prepare: list<string>, environment: array<string, string>, environment_script: string|null, build_script: string},
     * }
     */
    private function rendered(): array
    {
        $context = HtmlContext::fromCloneUrl(self::CLONE_URL, 'main');
        $presets = [];

        foreach (GeneratorFixtures::all() as $toolchain => $files) {
            $plan = ToolchainPlan::resolve(
                config: ConfigParser::parse($files['.docup.yaml'], '.docup.yaml'),
                sourcePath: '',
                presentFiles: array_keys($files),
                htmlContext: $context,
            );

            $presets[$toolchain] = [
                'environment' => $plan->environment(),
                'environment_script' => $plan->environmentScript(),
                'build_script' => $plan->buildScript(),
            ];
        }

        $handbook = SlotFactory::make('handbook', 'docs', true);
        $glossary = SlotFactory::make('glossary', 'docs', false);
        $config = ConfigParser::parse(SinglePassFixture::config(), '.docup.yaml');

        $composition = (new AntoraPlaybook)->generate(
            [$handbook, $glossary],
            $config,
            'https://example.invalid/ui.zip',
            [bin2hex($handbook->source->id) => 'main', bin2hex($glossary->source->id) => 'main'],
        );

        $composed = ToolchainPlan::resolve(
            config: $config,
            sourcePath: '',
            presentFiles: ['antora-playbook.yml'],
            htmlContext: $context,
        )->composedWith($composition);

        return [
            'presets' => $presets,
            'single_pass' => [
                'playbook' => $composition->contents,
                'prepare' => $composition->prepare,
                'environment' => $composed->environment(),
                'environment_script' => $composed->environmentScript(),
                'build_script' => $composed->buildScript(),
            ],
        ];
    }

    /** @return array{pipeline_version: int, fragment_version: int, digest: string} */
    private function record(): array
    {
        /** @var array{pipeline_version: int, fragment_version: int, digest: string} $record */
        $record = json_decode((string) file_get_contents(self::RECORD), true, 4, JSON_THROW_ON_ERROR);

        return $record;
    }
}
