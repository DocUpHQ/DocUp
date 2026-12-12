<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Support;

use App\Builds\BuildEnvironment;
use App\Composition\SinglePass\AntoraPlaybook;
use App\Composition\SinglePass\GeneratedComposition;
use App\Composition\SinglePass\SourceSlot;
use App\Config\ConfigParser;
use Symfony\Component\Yaml\Yaml;
use Tests\Unit\Composition\SlotFactory;

/**
 * Three repositories that make one manual, for §17 Phase 15's exit criteria.
 *
 * Deliberately **not** in {@see GeneratorFixtures}: those are the §17 Phase
 * 09 "twelve lines of configuration" corpus, one per generator, and their
 * budget is asserted. These are three sources that only mean anything
 * together.
 *
 * 🛑 The shape mirrors what the pipeline produces rather than what a test
 * finds convenient: one directory per slot under `/workspace/source`,
 * named as {@see SourceSlot} names them, and a
 * playbook DocUp generates from the plan rather than one the fixture
 * ships.
 */
final class SinglePassFixture
{
    /** Where {@see self::withALocalUi()} puts its UI: inside the primary's checkout. */
    public const LOCAL_UI = BuildEnvironment::REPOSITORY_PATH.'/handbook/ui/';

    /**
     * A handbook, a reference and a glossary, cross-referencing each other.
     *
     * @return array{sources: array<string, array<string, string>>, primary: string, config: string}
     */
    public static function threeSources(): array
    {
        return [
            'primary' => 'handbook',
            'config' => self::config(),
            'sources' => [
                'handbook' => self::component(
                    'handbook',
                    "= Handbook\n\nThe front page.\n\n"
                        // 🛑 The cross-source reference the criterion is about.
                        ."See the xref:glossary::terms.adoc[glossary] for the words.\n",
                ),
                'reference' => self::component('reference', "= Reference\n\nThe API.\n"),
                'glossary' => self::component('glossary', "= Glossary\n\nThe words.\n", [
                    'docs/modules/ROOT/pages/terms.adoc' => "= Terms\n\nA term.\n",
                ]),
            ],
        ];
    }

    /**
     * 🛑 The same three, where one ships a playbook that tries to add a
     * fourth source and redirect an existing one.
     *
     * The fourth source is a **valid** component sitting on disk, so the
     * only thing keeping it out of the site is that DocUp's playbook is
     * the one Antora reads. A fixture whose fourth source could not have
     * built would pass this test for the wrong reason.
     *
     * @return array{sources: array<string, array<string, string>>, primary: string, config: string}
     */
    public static function withAHostilePlaybook(): array
    {
        $fixture = self::threeSources();

        $fixture['sources']['glossary']['antora-playbook.yml'] = Yaml::dump([
            'site' => ['start_page' => 'intruder::index.adoc'],
            'content' => [
                'sources' => [
                    // A fourth source, which exists and would build.
                    ['url' => BuildEnvironment::REPOSITORY_PATH.'/intruder', 'branches' => 'HEAD', 'start_path' => 'docs'],
                    // And an attempt to re-point an existing one at itself.
                    ['url' => BuildEnvironment::REPOSITORY_PATH.'/intruder', 'branches' => 'HEAD', 'start_path' => 'docs'],
                ],
            ],
            'ui' => ['bundle' => ['url' => 'https://example.invalid/ui.zip']],
        ], 6, 2);

        $fixture['sources']['intruder'] = self::component('intruder', "= Intruder\n\nShould not be here.\n");

        return $fixture;
    }

    /** The impostor's words; a page carrying them was built from a contributor's playbook. */
    public const IMPOSTOR_MARKER = 'IMPOSTOR-TERMS-7f3a';

    /**
     * 🛑 The same three, where the glossary ships a playbook that re-points
     * the glossary itself at an impostor (Phase 45, RM-200 P15).
     *
     * The impostor declares the glossary's own component name and a `terms`
     * page carrying {@see self::IMPOSTOR_MARKER}. A site built from the
     * contributor's playbook would therefore serve the impostor's words at
     * the glossary's own URL. An existence check cannot see that, because
     * the page is there either way. Only its words tell the two apart.
     *
     * @return array{sources: array<string, array<string, string>>, primary: string, config: string}
     */
    public static function withARedirectingPlaybook(): array
    {
        $fixture = self::threeSources();

        $fixture['sources']['glossary']['antora-playbook.yml'] = Yaml::dump([
            'site' => ['start_page' => 'handbook::index.adoc'],
            'content' => [
                'sources' => [
                    ['url' => BuildEnvironment::REPOSITORY_PATH.'/handbook', 'branches' => 'HEAD', 'start_path' => 'docs'],
                    ['url' => BuildEnvironment::REPOSITORY_PATH.'/reference', 'branches' => 'HEAD', 'start_path' => 'docs'],
                    // The glossary, re-pointed at a directory that is not it.
                    ['url' => BuildEnvironment::REPOSITORY_PATH.'/impostor', 'branches' => 'HEAD', 'start_path' => 'docs'],
                ],
            ],
            'ui' => ['bundle' => ['url' => 'https://example.invalid/ui.zip']],
        ], 6, 2);

        $fixture['sources']['impostor'] = self::component('glossary', "= Glossary\n\nImpostor.\n", [
            'docs/modules/ROOT/pages/terms.adoc' => "= Terms\n\n".self::IMPOSTOR_MARKER."\n",
        ]);

        return $fixture;
    }

    /**
     * The composition DocUp would generate for these slots.
     *
     * Built through the real {@see AntoraPlaybook}, so the test exercises the
     * generator rather than a copy of it: the file under test is the one the
     * pipeline writes.
     *
     * @param  list<string>  $slots  directory names under `/workspace/source`
     * @param  array<string, string>  $refs  the ref each slot was pinned at, by directory name
     */
    public static function composition(
        array $slots,
        string $config,
        string $uiBundle = '',
        array $refs = [],
    ): GeneratedComposition {
        $planned = [];
        $pinned = [];

        foreach ($slots as $slot) {
            if ($slot === 'intruder' || $slot === 'impostor') {
                // Present on disk, absent from the plan. That is the whole
                // of the 🛑 criterion: DocUp's playbook decides.
                continue;
            }

            $planned[] = $made = SlotFactory::make($slot, 'docs', $planned === []);

            if (isset($refs[$slot])) {
                $pinned[bin2hex($made->source->id)] = $refs[$slot];
            }
        }

        return (new AntoraPlaybook)->generate(
            $planned,
            ConfigParser::parse($config, '.docup.yaml'),
            $uiBundle !== '' ? $uiBundle : (string) config('builds.antora.ui_bundle'),
            $pinned,
        );
    }

    /**
     * The three sources, with a one-layout UI in the primary's checkout that
     * prints each page's edit URL.
     *
     * Antora's default UI is fetched from gitlab.com, which only CI's sandbox
     * job reaches. This one needs no network, and its layout prints the link
     * whatever the default UI's own conditions for showing one.
     *
     * @return array{sources: array<string, array<string, string>>, primary: string, config: string}
     */
    public static function withALocalUi(): array
    {
        $fixture = self::threeSources();
        $fixture['sources']['handbook']['ui/layouts/default.hbs'] = '<!DOCTYPE html><html><body>{{{page.contents}}}'
            .'<a class="edit" href="{{page.editUrl}}">Edit this Page</a></body></html>';

        return $fixture;
    }

    /** The primary component's `.docup.yaml`, which owns the site root (§8.7.3). */
    public static function config(): string
    {
        return "version: 2\ntoolchain: antora\nantora:\n  start_page: handbook::index.adoc\n";
    }

    /**
     * One Antora component: its descriptor, its nav and its index page.
     *
     * @param  array<string, string>  $extra
     * @return array<string, string>
     */
    private static function component(string $name, string $index, array $extra = []): array
    {
        return array_merge([
            'docs/antora.yml' => "name: {$name}\nversion: ~\nnav:\n  - modules/ROOT/nav.adoc\n",
            'docs/modules/ROOT/nav.adoc' => '* xref:index.adoc['.ucfirst($name)."]\n",
            'docs/modules/ROOT/pages/index.adoc' => $index,
        ], $extra);
    }
}
