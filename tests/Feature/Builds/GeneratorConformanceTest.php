<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Builds;

use App\Builds\BuildEnvironment;
use App\Builds\Runner\DockerRunnerDriver;
use App\Builds\Runner\Spool;
use App\Builds\Runner\Workspace;
use App\Builds\RunSpecification;
use App\Builds\Sandbox\SandboxPolicy;
use App\Builds\Stage;
use App\Builds\Toolchain\ToolchainPlan;
use App\Builds\Toolchain\ToolchainPresets;
use App\Composition\Navigation\NavFragment;
use App\Config\ConfigParser;
use App\Config\HtmlContext;
use App\Config\ShellSemantics;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Serving\DownloadServingTest;
use Tests\Support\GeneratorFixtures;
use Tests\Support\RequiresBuildImages;
use Tests\TestCase;

/**
 * 🛑 Phase 09's first exit criterion: "**Each of six generators builds from
 * ≤12 lines of configuration.**"
 *
 * Everything below the configuration file is real: the shipped preset, the
 * shipped image, the §8.4.10 script the runner writes into the workspace,
 * the §8.5.8 hardening, and the tar the §8.19.6 publish path would ingest.
 *
 * 🛑 **The clone is the one thing left out, and deliberately.** The fetcher
 * refuses `file://`, `http://` and `git://` (§8.3.4), which is correct and
 * means there is no way to serve six fixture repositories to it without a
 * certificate authority the fetch image trusts. Cloning is separately proven
 * against five real providers in ADR 0010 and ADR 0011, and
 * {@see EndToEndBuildTest} runs the whole pipeline against a real public
 * repository. What is under test here is the half those do not cover: that a
 * preset plus twelve lines of YAML produces a site.
 *
 * 🛑 **Runs in the `runner` container**, which is the only process §8.5.13
 * lets hold the runtime socket.
 */
final class GeneratorConformanceTest extends TestCase
{
    use RequiresBuildImages;

    /**
     * Where the generators that write their address are told they are served
     * (§8.7.11): a project mounted at a prefix, which no configuration in these
     * fixtures or starters could have worked out for itself.
     */
    private const string SERVED_FROM = '/handbook/en/main/';

    /**
     * 🛑 The budget, counted rather than claimed.
     *
     * This one needs no Docker, so it runs everywhere — which matters,
     * because it is the half of the criterion that a passing build does not
     * prove. A fixture whose configuration grew to forty lines would still
     * build.
     */
    public function test_every_fixture_is_within_the_configuration_budget(): void
    {
        foreach (GeneratorFixtures::all() as $toolchain => $files) {
            $lines = substr_count(rtrim($files['.docup.yaml'], "\n")."\n", "\n");

            $this->assertLessThanOrEqual(
                GeneratorFixtures::CONFIGURATION_BUDGET,
                $lines,
                $toolchain.' needs '.$lines.' lines of configuration; §17 budgets '
                    .GeneratorFixtures::CONFIGURATION_BUDGET,
            );

            // And it must be a configuration this installation accepts.
            $config = ConfigParser::parse($files['.docup.yaml'], '.docup.yaml');

            $this->assertSame($toolchain, $config->declaredToolchain());
        }
    }

    /**
     * The three that need no package manager: seconds, not minutes.
     *
     * @param  string  $toolchain  the preset under test
     */
    #[DataProvider('offlineGenerators')]
    public function test_an_offline_generator_builds_from_twelve_lines(string $toolchain): void
    {
        $this->assertGeneratorBuilds($toolchain);
    }

    /**
     * 🛑 §8.7.6's nav fragment, lifted from "the generator's own
     * output", in the real sandbox.
     *
     * > "Each build emits a normalised **nav fragment** with hrefs relative
     * > to the component root, lifted from `.docup.yaml` `nav:` or the
     * > generator's own output (MkDocs `nav`, Sphinx `-b json` toctree,
     * > `SUMMARY.md`, `sidebars.js`)."
     *
     * Run here rather than as a unit test because the lifting happens
     * **inside the build container**, in the preset's own step, against
     * the generator's own configuration — so a unit test would be
     * asserting a copy of the script rather than the script. The
     * assertions are on the hrefs, not merely on the file's presence: an
     * href that does not match what the generator actually wrote is a
     * navigation tree in which every link 404s, which is worse than no
     * fragment at all.
     *
     * @param  array<string, string>  $files  the fixture to build
     * @param  list<string>  $expectedHrefs  every href the fragment must carry, sorted
     */
    #[DataProvider('navigationFixtures')]
    public function test_a_generator_emits_a_nav_fragment_whose_hrefs_exist(
        string $toolchain,
        array $files,
        array $expectedHrefs,
    ): void {
        $archive = $this->buildAndExport($toolchain, $files);

        $bytes = $this->fileFromArchive($archive, 'nav/nav.json');

        $this->assertIsString($bytes, $toolchain.' emitted no nav/nav.json');

        $fragment = NavFragment::decode($bytes);

        $this->assertFalse($fragment->isEmpty(), $toolchain.' emitted an empty fragment');

        $hrefs = [];

        foreach ($fragment->nodes as $node) {
            // A section node carries a label and no href — MkDocs's
            // `Guide:` with children, Sphinx's `:caption:`. Collecting its
            // null as '' would make the two generators' fixtures differ by
            // a value that is not an href.
            if ($node->href !== null) {
                $hrefs[] = $node->href;
            }

            foreach ($node->children as $child) {
                if ($child->href !== null) {
                    $hrefs[] = $child->href;
                }
            }
        }

        sort($hrefs, SORT_STRING);

        $this->assertSame($expectedHrefs, $hrefs, $toolchain.' lifted the wrong hrefs');

        /*
         * 🛑 And every one of them is a page this build actually
         * produced. A fragment is only useful if its links resolve, and
         * the two generators spell their URLs differently — MkDocs under
         * `use_directory_urls`, Sphinx under `dirhtml` — which is exactly
         * where a lifted nav goes wrong.
         */
        foreach ($hrefs as $href) {
            $this->assertTrue(
                $this->archiveContains($archive, 'html/'.rtrim($href, '/').'/index.html')
                    || $this->archiveContains($archive, 'html/'.$href),
                $toolchain.' lifted an href the build did not produce: "'.$href.'"',
            );
        }
    }

    /** @return iterable<string, array{string, array<string, string>, list<string>}> */
    public static function navigationFixtures(): iterable
    {
        yield 'mkdocs' => [
            'mkdocs',
            [
                '.docup.yaml' => "version: 2\ntoolchain: mkdocs\nmkdocs:\n  configuration: mkdocs.yml\n",
                'mkdocs.yml' => "site_name: Fixture\nnav:\n  - Home: index.md\n  - Guide:\n"
                    ."    - Intro: guide/intro.md\n",
                'docs/index.md' => "# Fixture\n\nBuilt by DocUp.\n",
                'docs/guide/intro.md' => "# Intro\n\nA page.\n",
            ],
            // `index.md` is the component root under MkDocs's default
            // `use_directory_urls`; `guide/intro.md` is `guide/intro/`.
            ['', 'guide/intro/'],
        ];

        yield 'sphinx' => [
            'sphinx',
            [
                '.docup.yaml' => "version: 2\ntoolchain: sphinx\nsphinx:\n"
                    ."  builder: dirhtml\n  configuration: docs/conf.py\n",
                'docs/conf.py' => "project = 'Fixture'\nextensions = []\nexclude_patterns = ['_build']\n",
                'docs/index.rst' => "Fixture\n=======\n\n.. toctree::\n   :caption: Guide\n\n"
                    ."   intro\n   Named <reference>\n",
                'docs/intro.rst' => "Intro\n=====\n\nA page.\n",
                'docs/reference.rst' => "Reference\n=========\n\nAnother page.\n",
            ],
            ['intro/', 'reference/'],
        ];

        // RM-719: `self`, a section's `index`, a source suffix and `:glob:`, each as Sphinx writes it.
        yield 'sphinx html, every toctree form' => [
            'sphinx',
            [
                '.docup.yaml' => "version: 2\ntoolchain: sphinx\nsphinx:\n"
                    ."  builder: html\n  configuration: docs/conf.py\n",
                'docs/conf.py' => "project = 'Fixture'\nextensions = []\nexclude_patterns = ['_build']\n",
                'docs/index.rst' => "Fixture\n=======\n\n.. toctree::\n   :glob:\n\n"
                    ."   self\n   guide/index\n   install.rst\n   api/*\n",
                'docs/guide/index.rst' => "Guide\n=====\n\nA section.\n",
                'docs/install.rst' => "Install\n=======\n\nA page.\n",
                'docs/api/alpha.rst' => "Alpha\n=====\n\nA page.\n",
                'docs/api/beta.rst' => "Beta\n====\n\nA page.\n",
            ],
            ['api/alpha.html', 'api/beta.html', 'guide/index.html', 'index.html', 'install.html'],
        ];
    }

    /**
     * The four that install from the §8.5.9 allowlist.
     *
     * 🛑 These are the first builds in DocUp's history to install
     * dependencies while running repository code, which is the combination
     * §8.5.9's CONNECT proxy and the nftables backstop exist to contain. A
     * failure here is as likely to be the egress policy as the generator,
     * which is why the failure message carries the log.
     *
     * @param  string  $toolchain  the preset under test
     */
    #[DataProvider('networkGenerators')]
    public function test_a_network_generator_builds_from_twelve_lines(string $toolchain): void
    {
        $this->assertGeneratorBuilds($toolchain);
    }

    /**
     * §8.25.6: the starter site in each documentation skill builds in the real
     * sandbox with warnings as errors, and works at the address DocUp serves
     * it from.
     *
     * An agent copies a starter and builds on it, so a starter that has gone
     * stale teaches the same fault to every site made from it.
     *
     * 🛑 The second half is RM-388. Docusaurus, VitePress and Astro write
     * their address into every page, and a site built for `/` is served with
     * no styles, which `html/index.html` being there does not show.
     */
    #[DataProvider('skillStarters')]
    public function test_a_skills_starter_site_builds_and_works_where_it_is_served(string $toolchain, string $directory): void
    {
        $files = [];
        $entries = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS));

        foreach ($entries as $entry) {
            $this->assertInstanceOf(\SplFileInfo::class, $entry);
            $files[str_replace('\\', '/', substr($entry->getPathname(), strlen($directory) + 1))] = (string) file_get_contents($entry->getPathname());
        }

        if (isset($files['package.json'])) {
            // As `GeneratorFixtures::NPMRC` does, with a date later than what the starters pin.
            $files['.npmrc'] = "before=2026-12-14T00:00:00.000Z\n";
        }

        $archive = $this->buildAndExport($toolchain, $files);

        try {
            $this->assertWorksWhereItIsServed($toolchain, $archive);
        } finally {
            @unlink($archive);
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function skillStarters(): iterable
    {
        foreach (glob(dirname(__DIR__, 3).'/skills/*-docs/assets/starter*', GLOB_ONLYDIR) ?: [] as $directory) {
            $toolchain = substr(basename(dirname($directory, 2)), 0, -strlen('-docs'));

            if ($toolchain !== 'openapi') {
                yield $toolchain.' '.basename($directory) => [$toolchain, $directory];
            }
        }
    }

    /**
     * 🛑 Phase 12's first exit criterion: "A Sphinx project yields PDF, ePub
     * and zipped HTML at documented URLs".
     *
     * This is the *produces them* half. The *serves them* half is
     * {@see DownloadServingTest}, which publishes the
     * three files directly — the two halves are separated so a LaTeX
     * failure and a header failure are different test names.
     *
     * 🛑 It runs the real toolchain in the real sandbox image, so it is a
     * demonstration rather than a claim: `sphinx-build -b latex`, `latexmk`
     * and `zip` all actually execute, and the assertion is on the bytes in
     * the exported archive.
     */
    public function test_a_sphinx_project_yields_pdf_epub_and_zipped_html(): void
    {
        $this->assertGeneratorBuilds(
            'sphinx',
            GeneratorFixtures::sphinxWithOfflineFormats(),
            [
                // 🛑 The canonical leaves of §8.4.5 and §10.3. The preset
                // writes these names itself, so the build log shows the
                // contract; `ArtifactIngestor` enforces them regardless, for
                // the builds that use `build.commands` and never run a
                // preset at all.
                'pdf/document.pdf',
                'epub/document.epub',
                'htmlzip/document.zip',
            ],
        );
    }

    /** @return iterable<string, array{string}> */
    public static function offlineGenerators(): iterable
    {
        foreach (GeneratorFixtures::offline() as $toolchain) {
            yield $toolchain => [$toolchain];
        }
    }

    /** @return iterable<string, array{string}> */
    public static function networkGenerators(): iterable
    {
        foreach (array_keys(GeneratorFixtures::all()) as $toolchain) {
            if (! in_array($toolchain, GeneratorFixtures::offline(), true)) {
                yield $toolchain => [$toolchain];
            }
        }
    }

    /**
     * 🛑 Phase 13's exit criterion: "Sparse and blobless checkout is
     * verified by **working-tree file count** and fails loudly rather than
     * degrading to a full clone."
     *
     * The failing half is the test below; this is the succeeding half, and
     * the criterion names how to measure it. A sparse checkout that
     * silently did nothing produces a working tree that builds perfectly
     * and contains the whole repository — identical to a correct one from
     * every angle except the file count, which is precisely why the
     * criterion asks for that number.
     *
     * Measured against the SAME commit fetched twice: once narrowed to one
     * directory, once in full. Comparing to a constant would make the test
     * depend on somebody else's repository not growing.
     */
    public function test_a_sparse_checkout_narrows_the_working_tree(): void
    {
        $this->requireBuildImages(['docup/fetch:1']);

        $driver = new DockerRunnerDriver;

        $full = $this->fileCountAfterFetch($driver, sparse: []);
        $narrowed = $this->fileCountAfterFetch($driver, sparse: ['docs']);

        $this->assertGreaterThan(0, $narrowed, 'the narrowed checkout materialised nothing at all');

        $this->assertLessThan(
            $full,
            $narrowed,
            '🛑 §8.4.11: a sparse checkout that did not narrow is a silent fall back to a full clone '
                ."(full: {$full} files, sparse: {$narrowed})",
        );
    }

    /**
     * Fetch once and count the files in the working tree.
     *
     * 🛑 Counted by **exporting the tree**, not by running `find` in the
     * fetch image. The fetch image has an `ENTRYPOINT` and its arguments
     * are a clone URL and a ref, so a `['/bin/sh', '-c', …]` command is
     * read as a repository to clone — which is what it did, and is a
     * useful reminder that `RunSpecification::$command` means something
     * different per image.
     *
     * `exportDirectory()` is the seam the runner already uses after a
     * build stage: a throwaway `busybox` with no network and no
     * capabilities, running `tar` rather than a shell. Counting its
     * entries measures the same thing with nothing new trusted.
     *
     * `.git` is excluded: §8.5.7 removes it before the build sees the
     * tree, and its object count is what `--filter=blob:none` changes, so
     * counting it would measure the blobless half while claiming to
     * measure the sparse one.
     *
     * @param  list<string>  $sparse
     */
    private function fileCountAfterFetch(DockerRunnerDriver $driver, array $sparse): int
    {
        $buildId = bin2hex(random_bytes(16));
        $volume = $driver->createWorkspace($buildId);
        $archive = Spool::fromConfig()->output($buildId.'-tree');

        try {
            $probe = $driver->run($this->fetchSpec($buildId, $volume, 'probe', []), credential: '');

            $this->assertTrue($probe->succeeded(), 'the probe pass failed: '.$this->tail($probe->log));

            $checkout = $driver->run($this->fetchSpec($buildId, $volume, 'checkout', $sparse), credential: '');

            $this->assertTrue(
                $checkout->succeeded(),
                'the checkout pass failed: '.$this->tail($checkout->log),
            );

            $this->assertTrue(
                $driver->exportDirectory($volume, '/workspace/source', $archive),
                'the working tree could not be exported',
            );

            return $this->countFilesInArchive($archive);
        } finally {
            $driver->destroyWorkspace($volume);
            @unlink($archive);
        }
    }

    /**
     * Regular files in a tar, excluding `.git`.
     *
     * Walks the headers the way {@see archiveContains()} does rather than
     * shelling out, so the count does not depend on a `tar` binary being
     * present wherever the suite runs.
     */
    private function countFilesInArchive(string $archive): int
    {
        $handle = fopen($archive, 'rb');

        if ($handle === false) {
            return 0;
        }

        $count = 0;

        try {
            while (($header = fread($handle, 512)) !== false && strlen($header) === 512) {
                $name = rtrim(substr($header, 0, 100), "\0");

                if ($name === '') {
                    break;
                }

                $size = (int) octdec(trim(substr($header, 124, 12)) ?: '0');
                $type = substr($header, 156, 1);

                // '0' and "\0" are both "regular file" in ustar; everything
                // else is a directory, a link or an extended header.
                if (($type === '0' || $type === "\0") && ! str_contains($name, '.git/')) {
                    $count++;
                }

                fseek($handle, (int) (ceil($size / 512) * 512), SEEK_CUR);
            }
        } finally {
            fclose($handle);
        }

        return $count;
    }

    /**
     * 🛑 §8.4.11: "MUST fail loudly rather than silently falling back to a
     * full clone."
     *
     * The failing half, which is the half that matters: a sparse checkout
     * that quietly did not apply is a build reading files it was told to
     * exclude, and it looks identical to one that worked. So the fetcher is
     * asked to narrow to a directory that does not exist at this commit, and
     * must exit 64 rather than hand back a full worktree.
     *
     * The *succeeding* half is measured across all five providers by
     * `deploy/verify-sparse.sh` and recorded in ADR 0012; it is not in the
     * suite because five clones of real repositories is a two-minute
     * verification rather than a test.
     */
    public function test_a_sparse_checkout_that_narrows_nothing_is_refused(): void
    {
        $this->requireBuildImages(['docup/fetch:1']);

        $driver = new DockerRunnerDriver;
        $buildId = bin2hex(random_bytes(16));
        $volume = $driver->createWorkspace($buildId);

        try {
            $probe = $driver->run($this->fetchSpec($buildId, $volume, 'probe', []), credential: '');

            $this->assertTrue($probe->succeeded(), 'the probe pass failed: '.$this->tail($probe->log));

            $refused = $driver->run(
                $this->fetchSpec($buildId, $volume, 'checkout', ['no-such-directory-in-this-repository']),
                credential: '',
            );

            $this->assertFalse($refused->succeeded(), '🛑 §8.4.11: a sparse checkout that narrowed nothing must fail: '.$this->tail($refused->log));
            $this->assertSame(64, $refused->exitCode, 'the fetcher must say WHY, with its own exit code');
        } finally {
            $driver->destroyWorkspace($volume);
        }
    }

    /**
     * One pass of the fetcher, built the way the pipeline builds it.
     *
     * A method rather than the closure this was: `[...$sparse]` inside an
     * array literal is a `non-empty-array` to PHPStan and
     * `RunSpecification` takes a `list<string>`, and a closure parameter
     * cannot carry the `@param` that would say so. The pipeline's own call
     * site spreads and passes for exactly that reason.
     *
     * @param  list<string>  $sparse
     */
    private function fetchSpec(string $buildId, string $volume, string $mode, array $sparse): RunSpecification
    {
        return new RunSpecification(
            buildId: $buildId,
            stage: Stage::Fetch,
            imageKey: 'fetch',
            command: [
                'https://github.com/mkdocs/mkdocs',
                'master',
                '/workspace/source',
                '.',
                $mode,
                ...$sparse,
            ],
            environment: [],
            volume: $volume,
            workdir: '/workspace',
            timeoutSeconds: Stage::Fetch->timeoutSeconds(),
            egress: SandboxPolicy::fromConfig()->egressFor(Stage::Fetch),
            acceptsStdin: true,
            pass: $mode,
        );
    }

    /**
     * 🛑 §8.4.7: "The system MUST inject `html_context` equivalents so 'Edit
     * this page' links work, **per component mount**" (RM-244).
     *
     * The assertion is on the rendered page: the link must name the page's
     * real file in the repository, from a component two directories down,
     * whose configuration the preset found rather than was told. Before
     * RM-244 no preset read the context at all, and the path it carried
     * ignored both of those.
     *
     * 🛑 The ref is hostile on purpose. `$HOME` survives as four literal
     * characters only if every preset passes the context as quoted values
     * and nothing re-reads it as shell. A preset that interpolated it into
     * a command line would link to the build user's home directory.
     *
     * @param  string  $toolchain  the preset under test
     * @param  array<string, string>  $files  the component, relative to `docs-site/`
     * @param  string  $page  the rendered page, under `html/`
     * @param  string  $link  the edit link that page must carry
     */
    #[DataProvider('editLinkFixtures')]
    public function test_a_generator_links_each_page_to_its_source(
        string $toolchain,
        array $files,
        string $page,
        string $link,
    ): void {
        $archive = $this->buildAndExport(
            $toolchain,
            $files,
            'docs-site',
            HtmlContext::fromCloneUrl('https://github.com/docup/fixture.git', 'release/$HOME'),
        );

        try {
            $html = $this->fileFromArchive($archive, 'html/'.$page);

            $this->assertNotNull($html, $toolchain.' rendered no html/'.$page);
            $this->assertStringContainsString(
                'href="'.$link.'"',
                $html,
                $toolchain.' did not link html/'.$page.' to its source (§8.4.7)',
            );
        } finally {
            @unlink($archive);
        }
    }

    /**
     * Each generator's configuration below the component's root, where the
     * old path was wrong, and a docs directory the author named.
     *
     * @return iterable<string, array{string, array<string, string>, string, string}>
     */
    public static function editLinkFixtures(): iterable
    {
        // sphinx-rtd-theme, because it is the theme that renders Read the
        // Docs' `html_context`; the image ships it (deploy/Dockerfile.sphinx).
        // `-A` links to the theme's `blob` view, its default.
        yield 'sphinx' => [
            'sphinx',
            [
                '.docup.yaml' => "version: 2\ntoolchain: sphinx\n",
                'docs/conf.py' => "project = 'Fixture'\nhtml_theme = 'sphinx_rtd_theme'\n",
                'docs/index.rst' => "Fixture\n=======\n\nBuilt by DocUp.\n",
            ],
            'index.html',
            'https://github.com/docup/fixture/blob/release/$HOME/docs-site/docs/index.rst',
        ];

        // The default theme, which always shows the link. `docs_dir` is
        // inherited from a second file, as Material sites often split it.
        yield 'mkdocs' => [
            'mkdocs',
            [
                '.docup.yaml' => "version: 2\ntoolchain: mkdocs\nmkdocs:\n  fail_on_warning: true\n",
                'base.yml' => "docs_dir: pages\n",
                'mkdocs.yml' => "INHERIT: base.yml\nsite_name: Fixture\nedit_uri: edit/master/docs/\n",
                'pages/index.md' => "# Fixture\n\nBuilt by DocUp.\n",
            ],
            'index.html',
            'https://github.com/docup/fixture/edit/release/$HOME/docs-site/pages/index.md',
        ];

        yield 'mdbook' => [
            'mdbook',
            [
                '.docup.yaml' => "version: 2\ntoolchain: mdbook\n",
                'book.toml' => "[book]\ntitle = \"Fixture\"\nsrc = \"src\"\n",
                'src/SUMMARY.md' => "# Summary\n\n- [Home](./index.md)\n",
                'src/index.md' => "# Fixture\n\nBuilt by DocUp.\n",
            ],
            'index.html',
            'https://github.com/docup/fixture/edit/release/$HOME/docs-site/src/index.md',
        ];

        // A UI of one layout, from a local directory, so that this case needs
        // no network: the fixture above fetches Antora's default UI from
        // gitlab.com. The layout prints `page.editUrl`, which is what the
        // default UI links to when `CI` is set, as the preset sets it.
        yield 'antora' => [
            'antora',
            [
                '.docup.yaml' => "version: 2\ntoolchain: antora\n",
                'antora-playbook.yml' => "site:\n  title: Fixture\n  start_page: fixture::index.adoc\n"
                    ."content:\n  sources:\n    - url: .\n      start_path: docs\n"
                    ."ui:\n  bundle:\n    url: ./ui/\n",
                'ui/layouts/default.hbs' => '<!DOCTYPE html><html><body>{{{page.contents}}}'
                    .'<a href="{{page.editUrl}}">Edit this Page</a></body></html>'."\n",
                'docs/antora.yml' => "name: fixture\nversion: ~\n",
                'docs/modules/ROOT/pages/index.adoc' => "= Fixture\n\nBuilt by DocUp.\n",
            ],
            'fixture/index.html',
            'https://github.com/docup/fixture/edit/release/$HOME/docs-site/docs/modules/ROOT/pages/index.adoc',
        ];

        // The twelve-line fixture, which installs Docusaurus from npm, so
        // only CI's sandbox job runs this case. The wrapper's handling of
        // other shapes of configuration is checked offline, below.
        yield 'docusaurus' => [
            'docusaurus',
            GeneratorFixtures::all()['docusaurus'],
            'index.html',
            'https://github.com/docup/fixture/edit/release/$HOME/docs-site/docs/intro.md',
        ];
    }

    /**
     * 🛑 §8.4.7 (RM-245): the configuration the Docusaurus preset writes,
     * run offline against the shapes of configuration Docusaurus accepts.
     *
     * The Docusaurus case above installs from npm and shows one shape
     * working end to end. This runs the preset's own wrapper in the node
     * image with no network, against sites the harness builds: an object,
     * a function and an async function, a transpiled default export, an ES
     * module, a repository's own `editUrl`, Bitbucket's template, a page path
     * holding `$&`, Docusaurus's own loader, and a configuration that
     * throws while being rewritten.
     */
    public function test_the_docusaurus_wrapper_handles_each_shape_of_configuration(): void
    {
        $preset = ToolchainPresets::get('docusaurus');
        $this->requireBuildImages([$this->imageReferenceFor($preset->image)]);

        // The step that writes the wrapper, exactly as the preset has it.
        $writes = $preset->formats['html'][0] ?? '';

        $this->assertStringContainsString('docup-docusaurus.cjs', $writes);

        $driver = new DockerRunnerDriver;
        $buildId = bin2hex(random_bytes(16));
        $volume = $driver->createWorkspace($buildId);

        try {
            $this->seedWorkspace(Workspace::pathFor($volume).'/source', [
                'harness.js' => (string) file_get_contents(base_path('tests/Fixtures/docusaurus/edit-link-harness.js')),
            ]);

            $run = $driver->run(new RunSpecification(
                buildId: $buildId,
                stage: Stage::Build,
                imageKey: $preset->image,
                command: [],
                environment: ['DOCUP_WORK_DIR' => ToolchainPlan::WORK_PATH],
                volume: $volume,
                workdir: BuildEnvironment::REPOSITORY_PATH,
                timeoutSeconds: 120,
                egress: SandboxPolicy::fromConfig()->egressFor(Stage::Build),
                script: implode("\n", [
                    '#!'.ShellSemantics::Strict->shell(),
                    ShellSemantics::Strict->prologue(),
                    'mkdir -p "$DOCUP_WORK_DIR"',
                    rtrim($writes),
                    'node '.BuildEnvironment::REPOSITORY_PATH.'/harness.js "$DOCUP_WORK_DIR/docup-docusaurus.cjs"',
                ])."\n",
                shell: ShellSemantics::Strict->shell(),
            ));

            $this->assertTrue($run->succeeded(), 'the wrapper harness failed: '.$this->tail($run->log));
            $this->assertStringContainsString('all passed', $this->tail($run->log));
        } finally {
            $driver->destroyWorkspace($volume);
        }
    }

    /**
     * @param  array<string, string>|null  $files  a fixture other than the toolchain's own
     * @param  list<string>  $alsoExpect  further paths the output archive must carry
     */
    private function assertGeneratorBuilds(string $toolchain, ?array $files = null, array $alsoExpect = []): void
    {
        $archive = $this->buildAndExport($toolchain, $files);

        try {
            /*
             * \u{1F6D1} §8.4.5's whole contract in one assertion:
             * "anything written to `$DOCUP_OUTPUT/{html,pdf,epub,htmlzip}/`
             * is published; `html/index.html` is mandatory". Seven
             * generators, one directory, one mandatory file — "This one
             * contract is why ten unrelated generators work from twelve
             * lines of YAML."
             */
            $this->assertTrue(
                $this->archiveContains($archive, 'html/index.html'),
                $toolchain.' produced no html/index.html in $DOCUP_OUTPUT (§8.4.5)',
            );

            $this->assertWorksWhereItIsServed($toolchain, $archive);

            // §8.4.5's offline formats, where the caller asked for them.
            foreach ($alsoExpect as $path) {
                $this->assertTrue(
                    $this->archiveContains($archive, $path),
                    $toolchain.' produced no '.$path.' in $DOCUP_OUTPUT (§8.4.5)',
                );
            }
        } finally {
            @unlink($archive);
        }
    }

    /**
     * 🛑 RM-388: every style sheet, script and page the first page names from
     * the root of the host is under the address the site is served from, and is
     * a file this build produced.
     *
     * Both halves, because either alone passes for a site with no styles: the
     * right prefix on a file that is not there, or the right file named at `/`.
     */
    private function assertWorksWhereItIsServed(string $toolchain, string $archive): void
    {
        $page = $this->fileFromArchive($archive, 'html/index.html');
        $this->assertIsString($page, $toolchain.' produced no html/index.html in $DOCUP_OUTPUT (§8.4.5)');

        preg_match_all('#\s(?:href|src)="?(/[^/"\s>][^"\s>]*)#', $page, $fromRoot);

        if (ToolchainPresets::get($toolchain)->writesItsAddress) {
            // Or the loop below would pass for a page that names nothing.
            $this->assertNotSame([], $fromRoot[1], $toolchain.' names nothing from the root, so it does not write its address');
        }

        foreach ($fromRoot[1] as $address) {
            $this->assertStringStartsWith(self::SERVED_FROM, $address, $toolchain.' was not built for the address DocUp serves it from');

            $file = 'html/'.preg_replace('/[?#].*$/', '', substr($address, strlen(self::SERVED_FROM)));

            $this->assertTrue(
                $this->archiveContains($archive, str_ends_with($file, '/') ? $file.'index.html' : $file)
                    || $this->archiveContains($archive, $file.'.html')
                    || $this->archiveContains($archive, $file.'/index.html'),
                $toolchain.' names '.$address.' on its first page, and built no such file',
            );
        }
    }

    /**
     * Build one fixture in the real sandbox and export its output tree.
     *
     * Split out of {@see self::assertGeneratorBuilds()} so a caller can
     * assert on the archive's **contents** rather than only on which paths
     * it carries. The workspace is destroyed here; the archive lives in
     * the spool and is the caller's to delete.
     *
     * @param  array<string, string>|null  $files  a fixture other than the toolchain's own
     * @param  string  $sourcePath  the component's directory in the repository; `$files` are relative to it
     * @param  HtmlContext|null  $htmlContext  §8.4.7's context, at the repository root
     * @return string the exported archive's path
     */
    private function buildAndExport(
        string $toolchain,
        ?array $files = null,
        string $sourcePath = '',
        ?HtmlContext $htmlContext = null,
    ): string {
        $preset = ToolchainPresets::get($toolchain);
        $image = $this->imageReferenceFor($preset->image);

        $this->requireBuildImages([$image]);

        $files ??= GeneratorFixtures::all()[$toolchain];
        $driver = new DockerRunnerDriver;
        $buildId = bin2hex(random_bytes(16));
        $volume = $driver->createWorkspace($buildId);

        try {
            // Seeded from the checkout's root, so that every directory down
            // to the component is handed to the build's user.
            $seeded = [];

            foreach ($files as $path => $contents) {
                $seeded[ltrim($sourcePath.'/'.$path, '/')] = $contents;
            }

            $this->seedWorkspace(Workspace::pathFor($volume).'/source', $seeded);

            $plan = ToolchainPlan::resolve(
                config: ConfigParser::parse($files['.docup.yaml'], '.docup.yaml'),
                sourcePath: $sourcePath,
                presentFiles: array_keys($files),
                htmlContext: $htmlContext ?? HtmlContext::fromCloneUrl('https://github.com/docup/fixture.git', 'main'),
            );

            $this->assertSame($toolchain, $plan->preset->key);

            $environment = array_merge(
                (new BuildEnvironment('docs.example.invalid', 'fixture', 'https://github.com/docup/fixture.git', 'main', str_repeat('0', 40), 'main'))
                    // As the pipeline does once the generator is known (§8.7.11).
                    ->servedFrom($preset->writesItsAddress ? self::SERVED_FROM : null)
                    ->forContainer(),
                $plan->environment(),
            );

            $script = $plan->environmentScript();

            if ($script !== null) {
                $install = $driver->run(new RunSpecification(
                    buildId: $buildId,
                    stage: Stage::Environment,
                    imageKey: $preset->image,
                    command: [],
                    environment: $environment,
                    volume: $volume,
                    workdir: $plan->sourceDir,
                    timeoutSeconds: Stage::Environment->timeoutSeconds(),
                    egress: SandboxPolicy::fromConfig()->egressFor(Stage::Environment),
                    script: $script,
                    shell: $plan->semantics->shell(),
                ));

                $this->assertTrue(
                    $install->succeeded(),
                    $toolchain.' could not install its dependencies: '.$this->tail($install->log),
                );
            }

            $build = $driver->run(new RunSpecification(
                buildId: $buildId,
                stage: Stage::Build,
                imageKey: $preset->image,
                command: [],
                environment: $environment,
                volume: $volume,
                workdir: $plan->sourceDir,
                timeoutSeconds: Stage::Build->timeoutSeconds(),
                egress: SandboxPolicy::fromConfig()->egressFor(Stage::Build),
                exportPath: BuildEnvironment::OUTPUT_PATH,
                script: $plan->buildScript(),
                shell: $plan->semantics->shell(),
            ));

            $this->assertTrue(
                $build->succeeded(),
                $toolchain.' did not build: '.$this->tail($build->log),
            );

            /*
             * The §8.19.6 hand-off, which `RunnerCommand` does after a
             * successful stage with an `exportPath`. Done here rather than
             * inside `run()` because the driver's job ends at the container:
             * what it exports and where is the runner loop's decision, and
             * keeping it there is what lets a different `RunnerDriver`
             * (§11.4 names `gvisor`, `kubernetes` and `external`) answer it
             * differently.
             */
            $archive = Spool::fromConfig()->output($buildId.'-build');

            $this->assertTrue(
                $driver->exportDirectory($volume, BuildEnvironment::OUTPUT_PATH, $archive),
                $toolchain.' produced no exportable output directory',
            );

            return $archive;
        } finally {
            $driver->destroyWorkspace($volume);
        }
    }

    /** @param  array<string, string>  $files */
    private function seedWorkspace(string $root, array $files): void
    {
        foreach ($files as $path => $contents) {
            $target = $root.'/'.$path;
            $directory = dirname($target);

            if (! is_dir($directory)) {
                mkdir($directory, 0o750, true);
            }

            file_put_contents($target, $contents);
        }

        /*
         * 🛑 Owned by the container's user. Every build container runs as
         * uid 10001 with every capability dropped (§8.5.8), so it does not
         * have `CAP_DAC_OVERRIDE` and root-owned files are simply
         * unreadable.
         */
        $this->chownTree($root);
    }

    private function chownTree(string $path): void
    {
        @chown($path, 10001);
        @chgrp($path, 10001);

        foreach ((array) scandir($path) as $entry) {
            if (! is_string($entry) || $entry === '.' || $entry === '..') {
                continue;
            }

            $child = $path.'/'.$entry;

            if (is_dir($child)) {
                $this->chownTree($child);

                continue;
            }

            @chown($child, 10001);
            @chgrp($child, 10001);
        }
    }

    /** Is this path in the exported ustar archive? */
    private function archiveContains(string $archive, string $path): bool
    {
        if (! is_file($archive)) {
            return false;
        }

        $handle = fopen($archive, 'rb');

        if ($handle === false) {
            return false;
        }

        try {
            while (($header = fread($handle, 512)) !== false && strlen($header) === 512) {
                $name = rtrim(substr($header, 0, 100), "\0");

                if ($name === '') {
                    break;
                }

                $prefix = rtrim(substr($header, 345, 155), "\0");
                $full = ltrim(($prefix === '' ? '' : $prefix.'/').$name, './');

                if ($full === $path || str_ends_with($full, '/'.$path)) {
                    return true;
                }

                $size = (int) octdec(trim(substr($header, 124, 12)) ?: '0');
                fseek($handle, (int) (ceil($size / 512) * 512), SEEK_CUR);
            }
        } finally {
            fclose($handle);
        }

        return false;
    }

    /**
     * One file's bytes out of an exported archive, or null.
     *
     * The companion to {@see self::archiveContains()}: the nav fragment's
     * presence proves nothing on its own, because a preset that wrote an
     * empty object would satisfy it.
     */
    private function fileFromArchive(string $archive, string $path): ?string
    {
        if (! is_file($archive)) {
            return null;
        }

        $handle = fopen($archive, 'rb');

        if ($handle === false) {
            return null;
        }

        try {
            while (($header = fread($handle, 512)) !== false && strlen($header) === 512) {
                $name = rtrim(substr($header, 0, 100), "\0");

                if ($name === '') {
                    break;
                }

                $prefix = rtrim(substr($header, 345, 155), "\0");
                $full = ltrim(($prefix === '' ? '' : $prefix.'/').$name, './');
                $size = (int) octdec(trim(substr($header, 124, 12)) ?: '0');

                if ($full === $path || str_ends_with($full, '/'.$path)) {
                    // A header whose size field is absent or negative is a
                    // malformed archive, not an empty file; both read as ''
                    // here and the caller's `isEmpty()` check catches it.
                    return $size > 0 ? (string) fread($handle, $size) : '';
                }

                fseek($handle, (int) (ceil($size / 512) * 512), SEEK_CUR);
            }
        } finally {
            fclose($handle);
        }

        return null;
    }

    private function imageReferenceFor(string $key): string
    {
        $images = (array) config('builds.images');
        $entry = $images[$key] ?? [];

        return is_array($entry) && is_string($entry['reference'] ?? null) ? $entry['reference'] : $key;
    }

    /**
     * The last lines of a stage's log, for a failure message.
     *
     * `RunOutcome::$log` is a list of records when the runner streamed them
     * and a list of plain strings when it refused before any container
     * started — which is how a `docker run` failure reaches here, and
     * exactly the case worth printing.
     *
     * @param  list<array<string, mixed>|string>  $log
     */
    private function tail(array $log, int $lines = 120): string
    {
        $text = [];

        foreach (array_slice($log, -$lines) as $record) {
            if (is_string($record)) {
                $text[] = $record;

                continue;
            }

            $text[] = is_string($record['text'] ?? null) ? $record['text'] : (string) json_encode($record);
        }

        return "\n".implode("\n", $text);
    }
}
