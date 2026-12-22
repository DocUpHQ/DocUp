<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Docs;

use App\Docs\DogfoodPlan;
use App\Docs\GeneratedBlocks;
use Illuminate\Support\Facades\Artisan;
use Symfony\Component\Yaml\Yaml;
use Tests\Feature\Builds\PlainManualBuildTest;
use Tests\TestCase;

/**
 * 🛑 Phase 17's second exit criterion, in the half that needs no container.
 *
 * > "The same content builds with plain `mkdocs build`."
 *
 * {@see PlainManualBuildTest} runs the build. What is
 * here is the half a passing build does not prove: that the plain build and
 * the composed one cover the **same pages**. A fallback manual missing a
 * guide still builds, and the day anybody needs it is the day DocUp is
 * broken and nobody is checking.
 */
final class DogfoodManualTest extends TestCase
{
    /**
     * 🛑 The fallback's navigation names every page the composition serves.
     *
     * Both directions. A page in `docs/` and not in the root `mkdocs.yml` is
     * unreachable in the fallback; a page in the nav and not on disk fails
     * `mkdocs build --strict`, which is a worse way to find out.
     */
    public function test_the_plain_build_covers_every_page_the_composition_serves(): void
    {
        $composed = DogfoodPlan::sourcePages();
        $fallback = $this->navPagesOfTheRootConfig();

        /*
         * RM-315: the one page the fallback has and the composition does not,
         * its home page. A plain build is published as one upload, and an
         * upload needs `html/index.html`; the composition mounts three guides
         * that each have their own.
         */
        $this->assertContains('docs/index.md', $fallback, 'the plain build lost its home page, so DocUp would refuse to publish it');
        $fallback = array_values(array_diff($fallback, ['docs/index.md']));

        sort($composed);
        sort($fallback);

        $this->assertSame(
            $composed,
            $fallback,
            'mkdocs.yml and DogfoodPlan disagree about which pages the manual has',
        );
    }

    /**
     * 🛑 Code inside a numbered step renders as code, in every build.
     *
     * `mkdocs build --strict` passes without this extension: the block comes
     * out as a line of running text beginning with the word `bash`, and the
     * steps after it start again at 1. The upgrade guide was published so.
     */
    public function test_every_build_renders_code_inside_a_step(): void
    {
        $directories = ['.', ...array_column(DogfoodPlan::guides(), 'directory')];

        foreach ($directories as $directory) {
            /** @var array{markdown_extensions?: list<string|array<string, mixed>>} $config */
            $config = Yaml::parseFile(base_path($directory.'/mkdocs.yml'));

            $this->assertContains('pymdownx.superfences', $config['markdown_extensions'] ?? [], $directory);
        }
    }

    /**
     * 🛑 What continues a step after a blank line is indented by four spaces.
     *
     * CommonMark takes the width of the marker, so three look right on GitHub.
     * Python-Markdown takes four, and ends the list at anything less.
     */
    public function test_what_continues_a_step_is_indented_by_four_spaces(): void
    {
        $offenders = [];

        foreach ([...DogfoodPlan::sourcePages(), 'docs/index.md'] as $page) {
            $fence = null;
            $blank = true;

            foreach (explode("\n", (string) file_get_contents(base_path($page))) as $number => $line) {
                if ($fence !== null) {
                    $fence = trim($line) === $fence ? null : $fence;
                    $blank = false;

                    continue;
                }

                if ($blank && preg_match('/^ {1,3}\S/', $line) === 1) {
                    $offenders[] = $page.':'.($number + 1);
                }

                if (preg_match('/^ *(`{3,}|~{3,})/', $line, $opening) === 1) {
                    $fence = $opening[1];
                }

                $blank = trim($line) === '';
            }
        }

        $this->assertSame([], $offenders, 'these lines end the list they are meant to continue');
    }

    /** And every page named actually exists. */
    public function test_every_page_in_the_plan_exists(): void
    {
        foreach (DogfoodPlan::sourcePages() as $page) {
            $this->assertFileExists(base_path($page));
        }
    }

    /**
     * 🛑 The plan's page list is read from the guide, not kept beside it.
     *
     * Two operator pages were once added to all three navigation files and
     * missed from this list. The only thing that noticed was the
     * fallback comparison above, and it noticed by failing a day later --
     * a page could go missing from the plain build the same way and be
     * reported as a build that works.
     *
     * §8.7.6 makes each guide's own `.docup.yaml` nav the declaration, so this
     * asserts the plan agrees with that rather than asserting two
     * hand-written lists agree with each other. In order, because the nav is
     * presentation order and a silent reordering is a navigation change.
     */
    public function test_the_plan_agrees_with_every_guides_own_declared_nav(): void
    {
        foreach (DogfoodPlan::guides() as $guide) {
            /** @var array{nav?: list<array<string, string>>} $parsed */
            $parsed = Yaml::parseFile(base_path($guide['directory'].'/.docup.yaml'));

            $declared = [];

            foreach ($parsed['nav'] ?? [] as $entry) {
                foreach ($entry as $href) {
                    $declared[] = pathinfo((string) $href, PATHINFO_FILENAME);
                }
            }

            $this->assertSame(
                $guide['pages'],
                $declared,
                $guide['key'].': DogfoodPlan and .docup.yaml disagree about which pages '
                    .'this guide has, and §8.7.6 makes .docup.yaml the declaration',
            );
        }
    }

    /**
     * 🛑 A guide's `mkdocs.yml` names the same pages as its `.docup.yaml`.
     *
     * Two navs, two readers. `.docup.yaml` is what DocUp builds from (§8.7.6)
     * and `mkdocs.yml` is what a contributor running `mkdocs serve` locally
     * sees - so a page in one and not the other is a page that either the
     * product cannot serve or a contributor cannot reach, and nobody notices
     * until somebody goes looking for it.
     *
     * Three pages were once in exactly that state: `saml.md`,
     * `directories.md` and `assurance.md` were declared in `.docup.yaml` and
     * absent from `mkdocs.yml`, recorded as owed in a comment and still owed
     * long after. A comment is not a tripwire. This is.
     */
    public function test_each_guides_two_navs_name_the_same_pages(): void
    {
        foreach (DogfoodPlan::guides() as $guide) {
            $mkdocs = base_path($guide['directory'].'/mkdocs.yml');

            if (! file_exists($mkdocs)) {
                continue;
            }

            /** @var array{nav?: list<mixed>} $parsed */
            $parsed = Yaml::parseFile($mkdocs);

            $declared = [];

            foreach ($this->flatten($parsed['nav'] ?? []) as $href) {
                $declared[] = pathinfo($href, PATHINFO_FILENAME);
            }

            sort($declared);
            $expected = $guide['pages'];
            sort($expected);

            $this->assertSame(
                $expected,
                $declared,
                $guide['key'].': mkdocs.yml and DogfoodPlan disagree about which pages this '
                    .'guide has. A page missing from mkdocs.yml is unreachable to a '
                    .'contributor running mkdocs serve; one missing from the plan is '
                    .'unreachable to a reader of the built site.',
            );
        }
    }

    /**
     * 🛑 Each guide is independently buildable, which is what makes it a
     * repository rather than a directory.
     *
     * The composed site builds each guide on its own, in its own sandbox,
     * from its own `.docup.yaml` — so a guide whose configuration only works
     * when the others are present is not a component at all.
     */
    public function test_each_guide_is_a_self_contained_docset(): void
    {
        foreach (DogfoodPlan::guides() as $guide) {
            $config = base_path($guide['directory'].'/.docup.yaml');
            $mkdocs = base_path($guide['directory'].'/mkdocs.yml');

            $this->assertFileExists($config, $guide['key'].' has no .docup.yaml');
            $this->assertFileExists($mkdocs, $guide['key'].' has no mkdocs.yml');

            /** @var array{toolchain?: string, nav?: list<array<string, string>>} $parsed */
            $parsed = Yaml::parseFile($config);

            $this->assertSame('mkdocs', $parsed['toolchain'] ?? null);

            /*
             * 🛑 Every href in the declared nav is component-relative.
             * §8.7.6 drops an absolute or root-relative href during
             * normalisation rather than prefixing it into nonsense, so one
             * written here would vanish from the composed navigation with no
             * error anywhere.
             */
            foreach ($parsed['nav'] ?? [] as $entry) {
                foreach ($entry as $label => $href) {
                    $this->assertStringStartsNotWith('/', (string) $href, $guide['key'].': '.$label);
                    $this->assertStringStartsNotWith('http', (string) $href, $guide['key'].': '.$label);
                }
            }
        }
    }

    /**
     * 🛑 No page links across guides with a relative path.
     *
     * A cross-repository relative link has no spelling that is correct in
     * both places — it is wrong the moment a component is mounted somewhere
     * else, and `/_/x/<component>/` is dead in the plain build. This was the
     * manual's first real finding, and this assertion keeps it fixed.
     */
    public function test_no_guide_links_into_another_guide_with_a_relative_path(): void
    {
        $offenders = [];

        foreach (DogfoodPlan::sourcePages() as $page) {
            $body = (string) file_get_contents(base_path($page));

            if (preg_match_all('#\]\((\.\./[^)]*)\)#', $body, $matches) > 0) {
                foreach ($matches[1] as $link) {
                    $offenders[] = $page.' → '.$link;
                }
            }
        }

        $this->assertSame(
            [],
            $offenders,
            'a relative link out of a component cannot be correct in both the composed site and the fallback: '
                .implode(', ', $offenders),
        );
    }

    /**
     * 🛑 No page links to a sibling by the extension it is served under.
     *
     * MkDocs rewrites a `.md` link to wherever that page ends up and leaves a
     * `.html` one alone. So `webhooks.html` resolves in the composed site --
     * where §8.7.6's nav hrefs really are `.html`, which is what makes the
     * mistake feel right -- and 404s in the plain fallback. Two were once
     * written, in `cli.md` and `notifications.md`.
     *
     * `mkdocs build --strict` does catch it, and that is the problem: it
     * catches it six minutes into a job that cannot run outside CI, because
     * §8.5.13 gives only the `runner` container the runtime socket. This is
     * the same assertion in a test that runs anywhere, for the cost of a
     * regex.
     *
     * Root-relative links are left alone deliberately: `/_/x/<component>/...`
     * is the one spelling that is correct in both builds, which is why it is
     * the documented way to cross a component boundary.
     */
    public function test_no_page_links_to_a_sibling_by_its_served_extension(): void
    {
        $offenders = [];

        foreach (DogfoodPlan::sourcePages() as $page) {
            $body = (string) file_get_contents(base_path($page));

            $found = preg_match_all(
                '#\]\((?![/\#]|[a-z][a-z0-9+.-]*:)([^)]*\.html(?:\#[^)]*)?)\)#',
                $body,
                $matches,
            );

            if ($found > 0) {
                foreach ($matches[1] as $link) {
                    $offenders[] = $page.' -> '.$link;
                }
            }
        }

        $this->assertSame(
            [],
            $offenders,
            'a relative `.html` link resolves in the composed site and 404s in the plain '
                .'build; write the `.md` source path and let MkDocs rewrite it: '
                .implode(', ', $offenders),
        );
    }

    /**
     * 🛑 The generated blocks are current.
     *
     * §8.7.13's matrix is the one that matters: an operator switches
     * composition modes on it, and a stale copy of a contract is worse than
     * an absent one.
     */
    public function test_every_generated_block_is_up_to_date(): void
    {
        $this->assertSame(
            0,
            Artisan::call('docup:docs:render', ['--check' => true]),
            'run `php artisan docup:docs:render` and commit: '.Artisan::output(),
        );
    }

    /** And every block the register names has its markers in place. */
    public function test_every_generated_block_has_its_markers(): void
    {
        foreach (GeneratedBlocks::all() as $page => $blocks) {
            $contents = (string) file_get_contents(base_path($page));

            foreach (array_keys($blocks) as $block) {
                $this->assertStringContainsString('<!-- BEGIN GENERATED: '.$block.' -->', $contents);
                $this->assertStringContainsString('<!-- END GENERATED: '.$block.' -->', $contents);
            }
        }
    }

    /**
     * The nav of the root `mkdocs.yml`, flattened to page paths relative to
     * the repository root.
     *
     * @return list<string>
     */
    private function navPagesOfTheRootConfig(): array
    {
        /** @var array{docs_dir?: string, nav?: list<mixed>} $config */
        $config = Yaml::parseFile(base_path('mkdocs.yml'));

        $root = ($config['docs_dir'] ?? 'docs').'/';

        return array_map(
            static fn (string $page): string => $root.$page,
            $this->flatten($config['nav'] ?? []),
        );
    }

    /**
     * @param  array<array-key, mixed>  $nav
     * @return list<string>
     */
    private function flatten(array $nav): array
    {
        $pages = [];

        foreach ($nav as $entry) {
            if (is_string($entry)) {
                $pages[] = $entry;

                continue;
            }

            if (! is_array($entry)) {
                continue;
            }

            foreach ($entry as $value) {
                if (is_string($value)) {
                    $pages[] = $value;
                } elseif (is_array($value)) {
                    $pages = array_merge($pages, $this->flatten($value));
                }
            }
        }

        return $pages;
    }
}
