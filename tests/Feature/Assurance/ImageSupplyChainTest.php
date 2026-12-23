<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Assurance;

use App\Builds\Runner\ArgvTemplate;
use Illuminate\Process\Factory;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * 🛑 Every image DocUp builds on or runs is the image that was reviewed, and
 * every image an installation runs is scanned (§9.3.6, §8.5.14;
 * CI-10).
 *
 * Until CI-10 every base image was a tag, so the bytes behind it changed
 * whenever its publisher pushed. A security release could arrive unseen, and
 * so could anything else pushed under that tag. Composer was copied from an
 * image no `FROM` line named, so Dependabot could not see it. The runner
 * trusted whatever signing key download.docker.com served. Two images of the
 * ten an installation runs were scanned. The build images, which execute a
 * project's own build, and the fetcher, which holds a clone credential, were
 * not.
 *
 * Where it can, this runs the files' own shell against stand-ins for `gpg` and
 * `docker`, so the assertions are about what a build would do.
 */
final class ImageSupplyChainTest extends TestCase
{
    private const string ROOT = __DIR__.'/../../..';

    /** Dockerfiles that build a test fixture, which no installation runs. */
    private const array FIXTURES = ['deploy/Dockerfile.openldap'];

    /**
     * The one compose image with no tag beside its digest: Pebble publishes
     * only `latest`, and `latest` has moved on from it. compose.tls.yaml says
     * so at the line.
     */
    private const array DIGEST_ONLY = ['ghcr.io/letsencrypt/pebble'];

    /** The fingerprint Docker published for its Debian repository's key. */
    private const string DOCKER_APT_KEY = '9DC858229FC7DD38854AE2D88D81803C0EBFCD88';

    /** A name, a tag and a digest: the tag for the reader, the digest for the bytes. */
    private const string PINNED = '#^[a-z0-9][a-z0-9._/-]*:[A-Za-z0-9_][A-Za-z0-9_.-]{0,127}@sha256:[0-9a-f]{64}$#';

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dir = sys_get_temp_dir().'/docup-image-supply-'.bin2hex(random_bytes(6));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        // Recursively: a key check that fails early leaves its GNUPGHOME behind.
        (new Factory)->run(['rm', '-rf', $this->dir]);

        parent::tearDown();
    }

    /**
     * 🛑 Every `FROM` names an earlier stage, or a tag and a digest.
     *
     * The digest is what the build gets. The tag is how a reader, and
     * Dependabot, know which line it came from, so a moved tag arrives as a
     * pull request with a new digest rather than as a silent change in the
     * next build. Each digest is the multi-platform index its tag resolved to
     * on 2026-12-10, so pinning changed no build.
     */
    public function test_every_base_image_is_pinned_to_a_tag_and_a_digest(): void
    {
        $unpinned = [];

        foreach (self::dockerfiles() as $dockerfile) {
            $stages = [];

            foreach (self::fromLines($dockerfile) as [$image, $stage]) {
                if (! in_array($image, $stages, true) && preg_match(self::PINNED, $image) !== 1) {
                    $unpinned[$dockerfile] = $image;
                }

                if ($stage !== null) {
                    $stages[] = $stage;
                }
            }
        }

        $this->assertSame([], $unpinned, 'a base image is a tag alone, so its bytes change whenever its publisher pushes');
    }

    /**
     * 🛑 Every `COPY --from` names a stage of the same file, never an image.
     *
     * Dependabot reads `FROM` lines and nothing else, so an image named only
     * by `COPY --from=composer:2` was pinned by nobody and updated by nobody.
     */
    public function test_every_copy_from_names_a_stage_of_the_same_file(): void
    {
        foreach (self::dockerfiles() as $dockerfile) {
            $stages = array_values(array_filter(array_column(self::fromLines($dockerfile), 1)));

            preg_match_all('/^COPY\s+(?:--\S+\s+)*?--from=(\S+)/mi', self::read($dockerfile), $copies);

            foreach ($copies[1] as $source) {
                $this->assertContains($source, $stages, "{$dockerfile} copies from {$source}, which no FROM line names, so nothing pins or updates it");
            }
        }

        $this->assertStringContainsString(' AS composer', self::read('deploy/Dockerfile'));
        $this->assertStringContainsString(' AS composer', self::read('deploy/Dockerfile.fpm'));
    }

    /**
     * 🛑 The two extensions PHP does not carry are built from their own
     * repositories, at one commit each, and the same one in both images
     * (RM-306).
     *
     * By name they came from pecl.php.net. On 2026-12-17 it answered some
     * downloads with HTTP 500 and no image could be built, and the main image
     * took whatever version it called current.
     */
    public function test_the_added_extensions_are_built_from_one_commit_each(): void
    {
        $sources = [];

        foreach (['deploy/Dockerfile', 'deploy/Dockerfile.fpm'] as $dockerfile) {
            // The comments say where they used to come from.
            $code = (string) preg_replace('/^\s*#.*$/m', '', self::read($dockerfile));

            $this->assertDoesNotMatchRegularExpression('/\bpecl\b/i', $code, "{$dockerfile} takes an extension from PECL");

            preg_match('/install-php-extensions((?:\s*\\\\\n\s*[a-z_]+)+)/', $code, $byName);
            $this->assertDoesNotMatchRegularExpression('/\b(?:redis|pcov)\b/', $byName[1] ?? '', "{$dockerfile} names an extension install-php-extensions takes from PECL");

            preg_match_all('#^\s+(\w+)=([\w-]+/[\w-]+)/tar\.gz/([0-9a-f]{40}) \\\\$#m', $code, $named, PREG_SET_ORDER);
            $sources[$dockerfile] = array_map(static fn (array $source): array => array_slice($source, 1), $named);
        }

        $this->assertSame(
            [['redis', 'phpredis/phpredis'], ['pcov', 'krakjoe/pcov']],
            array_map(static fn (array $source): array => array_slice($source, 0, 2), $sources['deploy/Dockerfile']),
        );
        $this->assertSame($sources['deploy/Dockerfile'], $sources['deploy/Dockerfile.fpm'], 'the two images build different sources');
    }

    /**
     * 🛑 Every compose image is pinned to a tag and a digest, or is built here.
     *
     * The one image with a digest and no tag is the exception compose.tls.yaml
     * explains, and an image compose builds needs no pin, because its pins are
     * in the Dockerfile it is built from.
     */
    public function test_every_compose_image_is_pinned_to_a_tag_and_a_digest(): void
    {
        $unpinned = [];

        foreach (self::composeImages() as $where => [$image, $built]) {
            if ($built || preg_match(self::PINNED, $image) === 1) {
                continue;
            }

            $unpinned[] = $where.': '.$image;
        }

        $this->assertSame(
            ['compose.tls.yaml pebble: ghcr.io/letsencrypt/pebble@sha256:ddf230642b1a584f519f32e347de1b05a6e4c1f6c35c1863b33effeab5f78199'],
            $unpinned,
            'a compose image is a tag alone, so its bytes change whenever its publisher pushes',
        );
    }

    /**
     * 🛑 Dependabot reads every Dockerfile and every compose file, and is
     * kept from proposing an image nobody should pull.
     *
     * A Dockerfile is found by name, in the directories listed, and a compose
     * file by a pattern, at the root (dependabot-core's file fetchers, read
     * 2026-12-10). An image compose builds is on no registry, so a proposal
     * for its name could only be for a stranger's image. An ignore naming an
     * image no compose file uses any more is stale, so it fails here too.
     */
    public function test_dependabot_reads_every_image_and_proposes_no_local_one(): void
    {
        /** @var array{updates: list<array{package-ecosystem: string, directory: string, ignore?: list<array{dependency-name: string}>}>} $config */
        $config = Yaml::parseFile(self::ROOT.'/.github/dependabot.yml');

        $watched = [];
        $ignored = [];

        foreach ($config['updates'] as $update) {
            $watched[$update['package-ecosystem']][] = $update['directory'];
            $ignored[$update['package-ecosystem']] = array_column($update['ignore'] ?? [], 'dependency-name');
        }

        foreach (self::dockerfiles() as $dockerfile) {
            $this->assertStringContainsStringIgnoringCase('dockerfile', basename($dockerfile), "Dependabot finds a Dockerfile by name, and would not find {$dockerfile}");
            $this->assertContains('/'.dirname($dockerfile), $watched['docker'] ?? [], "Dependabot does not read {$dockerfile}");
        }

        foreach (self::composeFiles() as $compose) {
            $this->assertMatchesRegularExpression('/(docker-)?compose(-[\w]+)?(?>\.[\w-]+)?\.ya?ml/i', $compose);
        }

        $this->assertContains('/', $watched['docker-compose'] ?? [], 'Dependabot does not read the compose files');

        $used = [];

        foreach (self::composeImages() as [$image, $built]) {
            $name = self::dependencyName($image);
            $used[] = $name;

            if ($built || in_array(preg_replace('/@.*$/', '', $image), self::DIGEST_ONLY, true)) {
                $this->assertContains($name, $ignored['docker-compose'] ?? [], "Dependabot would propose {$name}, which nobody should pull or refresh from `latest`");
            }
        }

        foreach ($ignored['docker-compose'] ?? [] as $name) {
            $this->assertContains($name, $used, "Dependabot ignores {$name}, which no compose file uses");
        }
    }

    /**
     * 🛑 Every image an installation runs is scanned, every week and before
     * every release, and the two lists are the same list.
     */
    public function test_every_shipped_image_is_scanned_weekly_and_at_release(): void
    {
        // An image is a Dockerfile and a stage. deploy/Dockerfile makes two;
        // every other one makes its last stage, with no `target`.
        $shipped = ['deploy/Dockerfile app', 'deploy/Dockerfile runner'];

        foreach (array_diff(self::dockerfiles(), self::FIXTURES, ['deploy/Dockerfile']) as $dockerfile) {
            $shipped[] = $dockerfile.' ';
        }

        $this->assertContains('deploy/Dockerfile.proxy ', $shipped, 'the list of Dockerfiles is being read from the wrong place');
        $stages = array_column(self::fromLines('deploy/Dockerfile'), 1);

        foreach ([['.github/workflows/scanners.yml', 'trivy-images'], ['.github/workflows/release.yml', 'images']] as [$workflow, $job]) {
            $matrix = self::matrix($workflow, $job);

            $scanned = array_map(static fn (array $entry): string => $entry['dockerfile'].' '.($entry['target'] ?? ''), $matrix);

            $this->assertEqualsCanonicalizing($shipped, $scanned, "{$workflow} `{$job}` does not scan every image an installation runs");

            foreach (array_filter(array_column($matrix, 'target')) as $target) {
                $this->assertContains($target, $stages, "{$workflow} builds a stage deploy/Dockerfile does not have");
            }
        }
    }

    /**
     * 🛑 RM-106 (S2-12; CI-10): the image the runner starts itself is pinned
     * by digest, and no code names it any other way.
     */
    public function test_the_runner_utility_image_is_pinned_by_digest(): void
    {
        $this->assertMatchesRegularExpression(
            '/^busybox:[a-z0-9.-]+@sha256:[0-9a-f]{64}$/',
            ArgvTemplate::UTILITY_IMAGE,
        );

        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::ROOT.'/app'));
        $found = [];

        foreach ($iterator as $file) {
            if ($file instanceof \SplFileInfo && $file->getExtension() === 'php'
                && preg_match("/'busybox:[^'@]*'/", (string) file_get_contents($file->getPathname())) === 1) {
                $found[] = $file->getFilename();
            }
        }

        $this->assertSame([], $found, 'an unpinned busybox reference in app/');
    }

    /**
     * 🛑 RM-210 (CI-10; §9.3.6): every Alpine base is a line Alpine still
     * supports.
     *
     * Four images sat on 3.21 after it left support on 2026-11-01. Their scan
     * stayed green because the scanner reads the line's own security database,
     * and an unsupported line's stops receiving fixes. A green scan of a dead
     * line is not evidence, so the date is checked here instead.
     *
     * The end-of-support dates are Alpine's published ones
     * (alpinelinux.org/releases: each line gets two years). A line that is not
     * in the table fails, so a bump has to add its date. On the day a pinned
     * line expires, this test fails on purpose: that is the reminder.
     */
    public function test_every_alpine_base_is_a_supported_line(): void
    {
        $endOfSupport = [
            '3.22' => '2027-05-01',
            '3.23' => '2027-11-01',
            '3.24' => '2028-05-01',
            '3.25' => '2028-11-01',
        ];

        $found = 0;

        foreach (glob(self::ROOT.'/deploy/Dockerfile*') ?: [] as $path) {
            $dockerfile = (string) file_get_contents($path);

            /*
             * `alpine:3.25` and the language images built on it, which name
             * the line as `-alpine3.25` (RM-761, B52-7). A bare `-alpine@`
             * says nothing about which line is underneath, so it fails.
             */
            $this->assertDoesNotMatchRegularExpression('/^FROM \S+-alpine@/m', $dockerfile, basename($path).' names an Alpine image without its line');

            preg_match_all('/^FROM (?:alpine:|\S+-alpine)(\d+\.\d+)@sha256:[0-9a-f]{64}\b/m', $dockerfile, $lines);

            foreach ($lines[1] as $line) {
                $found++;
                $name = basename($path);

                $this->assertArrayHasKey($line, $endOfSupport, "{$name} is on Alpine {$line}, which is past support or not in this table");
                $this->assertLessThan($endOfSupport[$line], date('Y-m-d'), "{$name}: Alpine {$line} left support on {$endOfSupport[$line]}");
            }
        }

        // The control: the four images RM-210 moved, with mdbook's two stages, and the four language images.
        $this->assertGreaterThanOrEqual(9, $found, 'the Alpine FROM lines were not found');
    }

    /**
     * 🛑 Every Alpine image DocUp ships takes the fixes its base has not got yet
     * (RM-299).
     *
     * A base is pinned to a digest, so a fix Alpine publishes after it reaches an
     * image only through `apk upgrade`. The MkDocs and Sphinx images left it out,
     * and a fixed SQLite advisory stopped every pull request. The last stage is
     * the one read, because it is the image that ships.
     */
    public function test_every_shipped_alpine_image_takes_the_fixes_published_since_its_base(): void
    {
        $read = [];

        foreach (self::dockerfiles() as $dockerfile) {
            $text = (string) file_get_contents(self::ROOT.'/'.$dockerfile);
            $stages = preg_split('/^(?=FROM )/m', $text);
            $this->assertIsArray($stages);
            $last = (string) end($stages);

            if (preg_match('/^FROM \S*alpine/', $last) !== 1) {
                continue;
            }

            $commands = (string) preg_replace('/^\s*#.*$/m', '', $last);

            $this->assertStringContainsString('apk upgrade --no-cache', $commands, $dockerfile.' never takes a published fix');

            $read[] = $dockerfile;
        }

        $this->assertContains('deploy/Dockerfile.mkdocs', $read);
        $this->assertContains('deploy/Dockerfile.sphinx', $read);
        $this->assertGreaterThanOrEqual(7, count($read), 'an Alpine image was not recognised as one');
    }

    /**
     * 🛑 RM-179 (A-18): the Node toolchain image is on the line §11.1 names,
     * which is also the one `package.json` requires. The image said 22 while
     * the README and `engines` said 24, and nothing compared them.
     */
    public function test_the_node_image_runs_the_node_line_package_json_requires(): void
    {
        $dockerfile = (string) file_get_contents(self::ROOT.'/deploy/Dockerfile.node');
        /** @var array{engines?: array{node?: string}} $package */
        $package = json_decode((string) file_get_contents(self::ROOT.'/package.json'), true, 512, JSON_THROW_ON_ERROR);

        if (preg_match('/^FROM node:(\d+)-alpine\d+\.\d+@sha256:[0-9a-f]{64}$/m', $dockerfile, $from) !== 1) {
            $this->fail('deploy/Dockerfile.node is not FROM a digest-pinned node:<major>-alpine<line>');
        }

        if (preg_match('/^>=(\d+)$/', $package['engines']['node'] ?? '', $engines) !== 1) {
            $this->fail('package.json does not state engines.node as >=<major>');
        }

        $this->assertSame('24', $from[1], '§11.1: Node 24 LTS');
        $this->assertSame($engines[1], $from[1], 'the image and package.json disagree about the Node line');
    }

    /**
     * 🛑 The node image installs Antora from a lock the repository commits,
     * as written, and replaces the npm its Node bundles with an exact release.
     *
     * `npm install -g` pinned Antora's two packages and resolved everything
     * beneath them inside Antora 3.1's ranges, so the first image scan found
     * HIGH advisories in packages nothing in the repository named, and the
     * npm that shipped with the base image carried a CRITICAL. `npm ci`
     * installs the lock, and refuses one that disagrees with the manifest's
     * dependencies or its overrides. `--ignore-scripts` keeps an install
     * script from running as root in the image build, and costs nothing while
     * no locked package has one. When one does, this fails, so whether it may
     * run is decided in that pull request rather than skipped unseen.
     */
    public function test_the_node_image_installs_antora_from_its_lock(): void
    {
        $dockerfile = str_replace("\\\n", '', self::read('deploy/Dockerfile.node'));

        // RM-309: npm comes from its release file, checked by SHA-512 before
        // it is unpacked. A global install fetches by name and checks nothing.
        $this->assertMatchesRegularExpression('#^ARG\s+NPM_SHA512=[0-9a-f]{128}\s*$#m', $dockerfile, "the node image records no SHA-512 for npm's release file");
        $this->assertMatchesRegularExpression('#^RUN\s+wget\s[^\n]*https://registry\.npmjs\.org/npm/-/npm-\$\{NPM_VERSION\}\.tgz[^\n]*&&\s*echo\s+"\$\{NPM_SHA512\}\s+/tmp/npm\.tgz"\s*>\s*/tmp/npm\.tgz\.sha512\s*&&\s*sha512sum\s+-c\s+/tmp/npm\.tgz\.sha512\s*&&[^\n]*\btar\s+-xzf\s+/tmp/npm\.tgz\b[^\n]*\[\s+"\$\(npm --version\)"\s+=\s+"\$\{NPM_VERSION\}"\s+\]#m', $dockerfile, "the node image does not check npm's release file before unpacking it, or does not check the version it ends with");
        $this->assertDoesNotMatchRegularExpression('#^RUN\b[^\n]*\bnpm\s+(?:install|i|add)\s(?:(?!&&)[^\n])*?(?<=\s)(?:-g|--global)\b#m', $dockerfile, 'the node image installs a package globally, by name rather than from a lock');
        $this->assertMatchesRegularExpression('#^COPY\s+deploy/node/package\.json\s+deploy/node/package-lock\.json\s+\S+/\s*$#m', $dockerfile, "the node image does not take Antora's manifest and lock");
        $this->assertMatchesRegularExpression('#^RUN\s+npm\s+ci\s(?:(?!&&)[^\n])*--ignore-scripts\b#m', $dockerfile, 'the node image does not install the lock as written, or runs install scripts as root');
        $this->assertDoesNotMatchRegularExpression('#\bnpm\s+(?:install|i|add)\b[^\n]*@antora/#', $dockerfile, 'Antora is installed from outside its lock');

        $this->assertLockedExactly('deploy/node');
    }

    /**
     * A manifest of exact versions, and a lock written from it in which every
     * package comes from the npm registry with an integrity hash and no
     * install script.
     */
    private function assertLockedExactly(string $directory): void
    {
        /** @var array{dependencies: array<string, string>} $manifest */
        $manifest = self::json($directory.'/package.json');

        /** @var array{packages: array<string, array{resolved?: string, integrity?: string, hasInstallScript?: bool, inBundle?: bool, dependencies?: array<string, string>}>} $lock */
        $lock = self::json($directory.'/package-lock.json');

        $this->assertNotEmpty($manifest['dependencies'], "{$directory}'s manifest names nothing");

        foreach ($manifest['dependencies'] as $name => $version) {
            $this->assertMatchesRegularExpression('/^\d+\.\d+\.\d+$/', $version, "{$name} is a range, so env_digest (§8.5.2) would not name what built the output");
        }

        $wanted = $manifest['dependencies'];
        $locked = $lock['packages']['']['dependencies'] ?? [];
        ksort($wanted);
        ksort($locked);

        $this->assertSame($wanted, $locked, "the lock was not written from this manifest; run `npm install --package-lock-only` in {$directory}");

        foreach ($lock['packages'] as $path => $package) {
            // A bundled package arrives inside its parent's tarball, which the
            // parent's integrity already covers: npm's own dependencies.
            if ($path === '' || ($package['inBundle'] ?? false)) {
                continue;
            }

            $this->assertStringStartsWith('https://registry.npmjs.org/', $package['resolved'] ?? '', "{$path} comes from somewhere other than the npm registry");
            $this->assertStringStartsWith('sha512-', $package['integrity'] ?? '', "{$path} has no integrity for npm to check");
            $this->assertFalse($package['hasInstallScript'] ?? false, "{$path} has an install script, which --ignore-scripts skips: decide whether it may run as root in the image build");
        }
    }

    /**
     * 🛑 Dependabot reads the node image's lock, a week behind like every
     * other ecosystem, so an Antora release or a fix beneath it arrives as a
     * pull request.
     */
    public function test_dependabot_reads_the_node_images_lock(): void
    {
        /** @var array{updates: list<array{package-ecosystem: string, directory: string, cooldown?: array{default-days?: int}}>} $config */
        $config = Yaml::parseFile(self::ROOT.'/.github/dependabot.yml');

        $watching = array_values(array_filter(
            $config['updates'],
            static fn (array $update): bool => $update['package-ecosystem'] === 'npm' && $update['directory'] === '/deploy/node',
        ));

        $this->assertCount(1, $watching, "Dependabot does not read the node image's lock");
        foreach ($watching as $update) {
            $this->assertGreaterThanOrEqual(7, $update['cooldown']['default-days'] ?? 0, "Dependabot proposes a release younger than a week for {$update['directory']}");
        }
    }

    /**
     * 🛑 RM-309, §8.5.2: a Python package reaches a builder image only from a
     * requirements file that pins it, and everything it depends on, by hash.
     *
     * Before, the four or three packages a Dockerfile named were pinned and
     * the rest floated within their ranges, so one Dockerfile could install
     * different code from one build to the next under one `env_digest`.
     */
    public function test_a_builder_image_installs_python_packages_only_by_hash(): void
    {
        $installs = 0;

        foreach (self::dockerfiles() as $path) {
            $dockerfile = str_replace("\\\n", '', self::read($path));
            $copied = [];

            foreach (preg_split('/\n/', $dockerfile) ?: [] as $line) {
                if (preg_match('#^COPY\s+(.+)\s+/tmp/requirements/\s*$#', $line, $copy) === 1) {
                    foreach (preg_split('/\s+/', trim($copy[1])) ?: [] as $source) {
                        $copied[basename($source)] = $source;
                    }
                }

                if (! str_starts_with($line, 'RUN ')) {
                    continue;
                }

                foreach (explode('&&', $line) as $command) {
                    if (preg_match('#\bpip3?\s+install\b#', $command) !== 1) {
                        continue;
                    }

                    $installs++;

                    $this->assertMatchesRegularExpression('#\s--require-hashes\b#', $command, "{$path}: `pip install` without --require-hashes: ".trim($command));
                    $this->assertMatchesRegularExpression('#\s-r\s+/tmp/requirements/[a-z]+\.txt\s*$#', $command, "{$path}: `pip install` names a package rather than a requirements file: ".trim($command));

                    if (preg_match('#/tmp/requirements/([a-z]+\.txt)#', $command, $file) !== 1) {
                        $this->fail("{$path}: no requirements file in: ".trim($command));
                    }

                    $this->assertArrayHasKey($file[1], $copied, "{$path}: installs {$file[1]} without copying it in");
                    $this->assertFileExists(self::ROOT.'/'.$copied[$file[1]]);
                }
            }
        }

        $this->assertSame(4, $installs, 'the MkDocs and Sphinx images each run pip twice: pip itself, then the toolchain');

        foreach (glob(self::ROOT.'/deploy/python/requirements/*.txt') ?: [] as $file) {
            $name = basename($file);
            $requirement = null;
            $hashes = [];

            foreach (preg_split('/\n/', (string) file_get_contents($file)) ?: [] as $line) {
                $line = trim(preg_replace('/\s+#.*$/', '', $line) ?? '');

                if ($line === '' || str_starts_with($line, '#')) {
                    continue;
                }

                if (preg_match('#^--hash=sha256:[0-9a-f]{64}( \\\\)?$#', $line) === 1) {
                    $this->assertNotNull($requirement, "{$name}: a hash belongs to no package");
                    $hashes[(string) $requirement] = ($hashes[(string) $requirement] ?? 0) + 1;

                    continue;
                }

                $this->assertMatchesRegularExpression('#^[a-z0-9-]+==[0-9][A-Za-z0-9.]*( \\\\)?$#', $line, "{$name}: not one package at one exact version: {$line}");
                $requirement = $line;
                $hashes[$line] = 0;
            }

            $this->assertNotEmpty($hashes, "{$name} pins nothing");

            foreach ($hashes as $line => $count) {
                $this->assertGreaterThan(0, $count, "{$name}: {$line} has no hash");
            }
        }
    }

    /** RM-309: Dependabot reads the Python requirements, a week behind. */
    public function test_dependabot_reads_the_python_requirements(): void
    {
        /** @var array{updates: list<array{package-ecosystem: string, directory: string, cooldown?: array{default-days?: int}}>} $config */
        $config = Yaml::parseFile(self::ROOT.'/.github/dependabot.yml');

        $watching = array_values(array_filter(
            $config['updates'],
            static fn (array $update): bool => $update['package-ecosystem'] === 'pip' && $update['directory'] === '/deploy/python',
        ));

        $this->assertCount(1, $watching, "Dependabot does not read the builder images' Python requirements");
        $this->assertGreaterThanOrEqual(7, $watching[0]['cooldown']['default-days'] ?? 0, 'Dependabot proposes a Python release younger than a week');
    }

    /**
     * The stage named is the stage built, and a Dockerfile with no stage to
     * name is built to its end. Run against a stand-in `docker`.
     */
    public function test_the_stage_that_is_named_is_the_one_built(): void
    {
        foreach (['.github/workflows/scanners.yml' => 'trivy-images', '.github/workflows/release.yml' => 'images'] as $workflow => $job) {
            $script = self::buildScript($workflow, $job);

            $this->assertSame(
                "build -f deploy/Dockerfile --target runner -t docup:runner .\n",
                $this->runBuild($script, 'deploy/Dockerfile', 'docup:runner', 'runner'),
                "{$workflow} does not build the stage it names",
            );

            $this->assertSame(
                "build -f deploy/Dockerfile.proxy -t docup:proxy .\n",
                $this->runBuild($script, 'deploy/Dockerfile.proxy', 'docup:proxy', ''),
                "{$workflow} builds something besides the image it scans",
            );
        }
    }

    /**
     * 🛑 The runner checks Docker's signing key before apt is told to trust
     * it, and refuses any key file but one holding that key alone.
     *
     * apt trusts every key in a `signed-by` file. The check is run here as
     * the image build runs it, by `sh`, against a stand-in `gpg` that prints
     * what each key file would list.
     */
    public function test_the_runner_trusts_only_dockers_signing_key(): void
    {
        $run = self::runnerKeyInstruction();

        // In the check itself, never a build argument, which `--build-arg`
        // overrides: the key apt trusts must not be one flag away.
        $this->assertDoesNotMatchRegularExpression('/^\s*(ARG|ENV)\s[^\n]*'.self::DOCKER_APT_KEY.'/mi', self::read('deploy/Dockerfile'), 'the fingerprint apt trusts can be overridden at build time');

        [$check, $checked] = $this->keyCheck($run);
        $this->assertStringContainsString('fingerprint='.self::DOCKER_APT_KEY.' ', $check, "the check does not compare against Docker's fingerprint");

        foreach (['chmod a+r /etc/apt/keyrings/docker.asc', 'signed-by=/etc/apt/keyrings/docker.asc', 'docker-ce-cli'] as $trust) {
            $this->assertGreaterThan($checked, (int) strpos($run, $trust), "the runner reaches `{$trust}` before checking the key");
        }

        $docker = $this->key(self::DOCKER_APT_KEY, 'Docker Release (CE deb) <docker@docker.com>', 'D3306A018370199E527AE7317EA0A9C3F273FCD8');
        // The stranger's fingerprints are plainly made up. Not a credential, but a
        // random-looking hex run beside the word "key" is what gitleaks'
        // generic rule reports, and a value nobody could mistake for a real
        // fingerprint is the better test datum anyway.
        $stranger = $this->key(str_repeat('1', 40), 'Somebody Else <someone@example.com>', str_repeat('2', 40));

        [$exit, $output] = $this->runKeyCheck($check, $docker);
        $this->assertSame(0, $exit, "Docker's own key was refused: ".$output);

        [$exit, $output] = $this->runKeyCheck($check, $stranger);
        $this->assertSame(1, $exit, "a key that is not Docker's was trusted");
        $this->assertStringContainsString('served a key other than '.self::DOCKER_APT_KEY.': '.str_repeat('1', 40), $output);

        [$exit] = $this->runKeyCheck($check, $docker.$stranger);
        $this->assertSame(1, $exit, "a second key was trusted beside Docker's");

        [$exit, $output] = $this->runKeyCheck($check, '');
        $this->assertSame(1, $exit, 'an empty key file was trusted');
        $this->assertStringContainsString('no key at all', $output);

        [$exit] = $this->runKeyCheck($check, $docker, gpgFails: true);
        $this->assertNotSame(0, $exit, 'a key file gpg could not read was trusted');
    }

    /**
     * The key check inside the runner's RUN instruction, and where it ends.
     *
     * @return array{0: string, 1: int}
     */
    private function keyCheck(string $run): array
    {
        if (preg_match('/GNUPGHOME="\$\(mktemp -d\)".*?\bfi\b/', $run, $match, PREG_OFFSET_CAPTURE) !== 1) {
            $this->fail("the runner trusts download.docker.com's key without checking it");
        }

        return [$match[0][0], $match[0][1] + strlen($match[0][0])];
    }

    /**
     * 🛑 Under `pipefail`, no pipe ends in a reader that stops early.
     *
     * `grep -q` exits at its first match, and the command on the left of the
     * pipe can then be killed by SIGPIPE while it writes the rest. Under
     * `pipefail` that fails the step. A build would then fail at random on a
     * check that had passed, which is what Dockerfile.fpm's extension check
     * would have done once it gained `pipefail` (CI-12).
     */
    public function test_no_pipe_under_pipefail_ends_in_a_reader_that_stops_early(): void
    {
        $guarded = 0;

        foreach (self::dockerfiles() as $dockerfile) {
            $pipefail = false;

            foreach (explode("\n", str_replace("\\\n", '', self::read($dockerfile))) as $line) {
                if (preg_match('/^FROM\s/i', $line) === 1) {
                    $pipefail = false;
                } elseif (preg_match('/^SHELL\s/i', $line) === 1) {
                    $pipefail = str_contains($line, 'pipefail');
                } elseif ($pipefail && preg_match('/^RUN\s.*\|[^|]/i', $line) === 1) {
                    $guarded++;

                    $this->assertDoesNotMatchRegularExpression(
                        '/[^|]\|\s*(grep\s+(-\w*q|--quiet|--silent)|head\b)/',
                        $line,
                        "{$dockerfile} pipes into a reader that stops early, under pipefail",
                    );
                }
            }
        }

        $this->assertGreaterThan(0, $guarded, 'no RUN pipes anything under pipefail, so this checked nothing');
    }

    /**
     * Every Dockerfile in `deploy/`, as a path from the repository root.
     *
     * @return list<string>
     */
    private static function dockerfiles(): array
    {
        $files = array_map(
            static fn (string $path): string => 'deploy/'.basename($path),
            glob(self::ROOT.'/deploy/Dockerfile*') ?: [],
        );

        sort($files);

        return $files;
    }

    /**
     * Every compose file at the root.
     *
     * @return list<string>
     */
    private static function composeFiles(): array
    {
        return array_map('basename', glob(self::ROOT.'/compose*.yaml') ?: []);
    }

    /**
     * Each `FROM` in a Dockerfile: the image it names, and the stage it starts.
     *
     * @return list<array{0: string, 1: ?string}>
     */
    private static function fromLines(string $dockerfile): array
    {
        preg_match_all('/^FROM\s+(?:--platform=\S+\s+)?(\S+)(?:\s+AS\s+(\S+))?\s*$/mi', self::read($dockerfile), $lines, PREG_SET_ORDER);

        return array_map(
            static fn (array $line): array => [$line[1], ($line[2] ?? '') === '' ? null : $line[2]],
            $lines,
        );
    }

    /**
     * Every image a compose file names, and whether compose builds it.
     *
     * @return array<string, array{0: string, 1: bool}> keyed by "file service"
     */
    private static function composeImages(): array
    {
        $images = [];

        foreach (self::composeFiles() as $compose) {
            /** @var array{services?: array<string, array<string, mixed>|null>} $parsed */
            $parsed = Yaml::parseFile(self::ROOT.'/'.$compose, Yaml::PARSE_CUSTOM_TAGS);

            foreach ($parsed['services'] ?? [] as $service => $definition) {
                if (is_string($definition['image'] ?? null)) {
                    $images["{$compose} {$service}"] = [$definition['image'], isset($definition['build'])];
                }
            }
        }

        return $images;
    }

    /** The name Dependabot gives an image: no registry, no tag, no digest. */
    private static function dependencyName(string $image): string
    {
        $name = (string) preg_replace('/:[^\/]*$/', '', (string) preg_replace('/@.*$/', '', $image));
        $first = explode('/', $name, 2);

        return count($first) === 2 && str_contains($first[0], '.') ? $first[1] : $name;
    }

    /**
     * The include list of a workflow job's matrix.
     *
     * @return list<array<string, string>>
     */
    private static function matrix(string $workflow, string $job): array
    {
        /** @var array{jobs: array<string, array{strategy: array{matrix: array{include: list<array<string, string>>}}}>} $parsed */
        $parsed = Yaml::parseFile(self::ROOT.'/'.$workflow);

        return $parsed['jobs'][$job]['strategy']['matrix']['include'];
    }

    /** The script of a job's Build step. */
    private static function buildScript(string $workflow, string $job): string
    {
        /** @var array{jobs: array<string, array{steps: list<array<string, mixed>>}>} $parsed */
        $parsed = Yaml::parseFile(self::ROOT.'/'.$workflow);

        foreach ($parsed['jobs'][$job]['steps'] as $step) {
            if (($step['name'] ?? null) === 'Build') {
                return (string) ($step['run'] ?? '');
            }
        }

        return '';
    }

    /** The RUN instruction in deploy/Dockerfile that installs Docker's key, as one line. */
    private static function runnerKeyInstruction(): string
    {
        $joined = str_replace("\\\n", '', self::read('deploy/Dockerfile'));

        foreach (explode("\n", $joined) as $line) {
            if (str_starts_with($line, 'RUN ') && str_contains($line, 'download.docker.com/linux/debian/gpg')) {
                return $line;
            }
        }

        return '';
    }

    private static function read(string $path): string
    {
        return (string) file_get_contents(self::ROOT.'/'.$path);
    }

    private static function json(string $path): mixed
    {
        return json_decode(self::read($path), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * A public key as `gpg --with-colons --show-keys` lists it: a primary key,
     * its user, and one subkey, each key followed by its fingerprint.
     */
    private function key(string $primary, string $user, string $subkey): string
    {
        return 'pub:-:4096:1:'.substr($primary, -16).":1487788586:::-:::scESC::::::23::0:\n"
            ."fpr:::::::::{$primary}:\n"
            ."uid:-::::1487792064::B5A08F01796E7F521861B449372D1FF271F2DD50::{$user}::::::::::0:\n"
            .'sub:-:4096:1:'.substr($subkey, -16).":1487788586::::::s::::::23:\n"
            ."fpr:::::::::{$subkey}:\n";
    }

    /**
     * Runs the runner's key check, as the image build would, against a
     * stand-in `gpg` that lists `$listing`.
     *
     * @return array{0: int, 1: string}
     */
    private function runKeyCheck(string $check, string $listing, bool $gpgFails = false): array
    {
        file_put_contents($this->dir.'/listing', $listing);

        $gpg = $gpgFails
            ? "#!/bin/sh\necho 'gpg: no valid OpenPGP data found.' >&2\nexit 2\n"
            : "#!/bin/sh\ncat '{$this->dir}/listing'\n";

        file_put_contents($this->dir.'/gpg', $gpg);
        chmod($this->dir.'/gpg', 0o755);

        $result = (new Factory)
            ->path($this->dir)
            ->env([
                'PATH' => $this->dir.':'.(string) getenv('PATH'),
                'TMPDIR' => $this->dir,
            ])
            ->run(['sh', '-c', $check]);

        return [(int) $result->exitCode(), $result->output().$result->errorOutput()];
    }

    /** Runs a Build step against a stand-in `docker`, and returns each call. */
    private function runBuild(string $script, string $dockerfile, string $image, string $target): string
    {
        file_put_contents($this->dir.'/calls', '');
        file_put_contents($this->dir.'/docker', "#!/bin/sh\nprintf '%s\\n' \"\$*\" >> '{$this->dir}/calls'\n");
        chmod($this->dir.'/docker', 0o755);

        $result = (new Factory)
            ->path($this->dir)
            ->env([
                'DOCKERFILE' => $dockerfile,
                'IMAGE' => $image,
                'TARGET' => $target,
                'PATH' => $this->dir.':'.(string) getenv('PATH'),
            ])
            ->run(['bash', '--noprofile', '--norc', '-e', '-c', $script]);

        $this->assertSame(0, $result->exitCode(), $result->output().$result->errorOutput());

        return (string) file_get_contents($this->dir.'/calls');
    }
}
