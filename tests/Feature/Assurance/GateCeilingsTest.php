<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Assurance;

use PHPUnit\Framework\TestCase;

/**
 * 🛑 §9.4's thresholds cannot be lowered by a route the numbers do not see
 * (CI-14).
 *
 * The `thresholds` job compared four numbers: two PHPStan levels, the
 * mutation score and the corpus floor. A level of 8 means less with errors
 * ignored under it, Psalm's taint run less with findings suppressed, and a
 * green suite less with tests that skip. So those are counted too, against
 * ceilings committed in `config/docup.php` beside the floors:
 *
 * - `phpstan_ignores`: `ignoreErrors` entries in either PHPStan
 *   configuration, and each inline ignore tag in a comment in the paths
 *   PHPStan analyses, found the way PHPStan finds them: anywhere in the
 *   comment's text;
 * - `psalm_suppressions`: issue handlers at `suppress` or `info`, and the
 *   `psalm-suppress` and `psalm-taint-escape` tags that open a docblock line
 *   in Psalm's project files, which is where Psalm reads them;
 * - `psalm_taint_baseline`: each occurrence `psalm-baseline.xml` accepts,
   one `<code>` element apiece, because CI runs the taint analysis against
   that file and an accepted flow is reported to nobody;
 * - `test_skips`: calls to `markTestSkipped()`, `markTestIncomplete()`,
 *   Pest's `skip()` family and `todo()`, and PHPUnit's `Requires*`
 *   attributes.
 *
 * Each count must EQUAL its ceiling. A ceiling with slack in it could be
 * spent later without touching the gate, so a commit that removes a skip
 * lowers the ceiling with it. The `thresholds` job fails a pull request that
 * raises a ceiling, as it fails one that lowers a floor.
 *
 * 🛑 Skips are counted as SITES IN THE SOURCE, not as skipped tests in a run.
 * CI reports 58 skipped tests and a machine without the services reports
 * more, because most skips depend on what the machine has, so a count taken
 * from a run would change with the runner and flake. A count of sites comes
 * from the committed tree alone and is the same everywhere. Its cost: one
 * site can skip many tests (a trait's `setUp`, a helper), so the ceiling
 * bounds the places a test can skip, not how many tests a run skips.
 *
 * Code is read as tokens, so a skip written in a comment or a string is not
 * counted. Pest's `only()`, which skips every test but the marked ones, is
 * refused outright rather than counted.
 *
 * The scope each tool analyses is held here too, because shrinking it is the
 * same move as an ignore: a path excluded from PHPStan is a path with every
 * error ignored.
 */
final class GateCeilingsTest extends TestCase
{
    private const string ROOT = __DIR__.'/../../..';

    /** The PHPStan tag, assembled so that this file's own text is not one. */
    private const string PHPSTAN_TAG = '@'.'phpstan-ignore';

    /**
     * Every namespace at level 9: §9.4's four, and each one a phase raised
     * since. None may leave. Add a path here in the commit that adds it to
     * phpstan-strict.neon, or it is not held.
     *
     * @var list<string>
     */
    private const array STRICT_PATHS = [
        'app/Serving', 'app/Auth', 'app/Artifacts', 'app/Config', 'app/Egress',
        'app/Source', 'app/Credentials', 'app/Logging', 'app/Builds', 'app/Webhooks',
        'app/Notifications', 'app/Automation', 'app/Composition', 'app/Collections',
        'app/Domains', 'app/Tls', 'app/Redirects', 'app/Seo', 'app/Access',
        'app/Readers', 'app/Support', 'app/Concerns', 'app/Models', 'app/Http/Middleware',
        'app/Branding', 'app/Addons', 'app/Search', 'app/Analytics', 'app/Previews',
        'app/Retention', 'app/DataProtection', 'app/Audit', 'app/Unsafe', 'app/Features',
        'app/Telemetry', 'app/Operations',
    ];

    /** The places a test can skip, against `test_skips`; and no `only()`. */
    public function test_skip_sites_equal_their_ceiling(): void
    {
        $skips = [];
        $focus = [];

        foreach (self::phpFiles(['tests']) as $file) {
            $sites = self::skipSites(self::relative($file), (string) file_get_contents($file));
            $skips = [...$skips, ...$sites['skips']];
            $focus = [...$focus, ...$sites['focus']];
        }

        $this->assertSame([], $focus, 'a test is marked `only()`, which skips every other test in the run');
        $this->assertCeiling('test_skips', $skips, 'places a test can skip');
    }

    /** `ignoreErrors` entries and inline ignores, against `phpstan_ignores`. */
    public function test_phpstan_ignores_equal_their_ceiling(): void
    {
        $sites = [];

        foreach (['phpstan.neon', 'phpstan-strict.neon'] as $config) {
            foreach (array_keys(self::neonItems(self::read($config), 'ignoreErrors')) as $index) {
                $sites[] = "{$config} ignoreErrors[{$index}]";
            }
        }

        foreach (self::phpFiles(self::neonItems(self::read('phpstan.neon'), 'paths')) as $file) {
            $sites = [...$sites, ...self::phpstanIgnores(self::relative($file), (string) file_get_contents($file))];
        }

        $this->assertCeiling('phpstan_ignores', $sites, 'ignored PHPStan errors');
    }

    /** Suppressing issue handlers and taint escapes, against `psalm_suppressions`. */
    public function test_psalm_suppressions_equal_their_ceiling(): void
    {
        $psalm = self::psalm();
        $sites = [];

        foreach ($psalm->getElementsByTagName('issueHandlers') as $handlers) {
            foreach ($handlers->childNodes as $handler) {
                if (! $handler instanceof \DOMElement) {
                    continue;
                }

                if (in_array($handler->getAttribute('errorLevel'), ['suppress', 'info'], true)) {
                    $sites[] = "psalm.xml {$handler->tagName}";
                }

                foreach ($handler->getElementsByTagName('errorLevel') as $scoped) {
                    if (in_array($scoped->getAttribute('type'), ['suppress', 'info'], true)) {
                        $sites[] = "psalm.xml {$handler->tagName} (scoped)";
                    }
                }
            }
        }

        foreach (self::phpFiles(self::psalmProjectFiles($psalm)) as $file) {
            $sites = [...$sites, ...self::psalmTags(self::relative($file), (string) file_get_contents($file))];
        }

        $this->assertCeiling('psalm_suppressions', $sites, 'Psalm suppressions');
    }

    /**
     * The taint flows `psalm-baseline.xml` accepts, against
     * `psalm_taint_baseline`. ScannerGateTest holds what the file may contain
     * and that CI reads it; this holds its size.
     */
    public function test_the_taint_baseline_equals_its_ceiling(): void
    {
        $baseline = new \DOMDocument;
        $this->assertTrue($baseline->load(self::ROOT.'/psalm-baseline.xml'), 'psalm-baseline.xml is not valid XML');

        $sites = [];

        foreach ($baseline->getElementsByTagName('file') as $file) {
            foreach ($file->getElementsByTagName('code') as $code) {
                $issue = $code->parentNode;
                $this->assertInstanceOf(\DOMElement::class, $issue);
                $sites[] = "psalm-baseline.xml {$file->getAttribute('src')} {$issue->tagName}";
            }
        }

        $this->assertCeiling('psalm_taint_baseline', $sites, 'accepted taint flows');
    }

    /**
     * 🛑 The `thresholds` job reads the numbers the gates run with, and no
     * copy of them. It parses config/docup.php's gates block as literals
     * (.github/scripts/gate-scope.php), and the PHPStan levels from the two
     * neon files PHPStan itself reads. So each committed number is named once
     * in config/docup.php, as the key of a plain integer alone on its line: a
     * value like `env()` or `20 + 4` would mean something at runtime that the
     * job cannot see, and a second mention, even in a comment, is one a reader
     * could take for the number. Each is the number the job reads.
     */
    public function test_the_thresholds_job_reads_what_the_gates_run_with(): void
    {
        require_once self::ROOT.'/.github/scripts/gate-scope.php';

        $manifest = \GateScope::manifest(
            static fn (string $path): ?string => is_file(self::ROOT.'/'.$path) ? self::read($path) : null,
            static fn (string $needle): int => 0,
        );

        foreach (['mutation_min_score', 'corpus_min_cases'] as $key) {
            $this->assertSame(self::committed($key), $manifest['gates.'.$key]['value'] ?? null, "the thresholds job does not read `{$key}`");
        }

        foreach (['phpstan_ignores', 'psalm_suppressions', 'psalm_taint_baseline', 'test_skips'] as $key) {
            $this->assertSame(self::committed($key), $manifest['gates.ceilings.'.$key]['value'] ?? null, "the thresholds job does not read `{$key}`");
        }

        foreach (['phpstan.neon' => 'phpstan', 'phpstan-strict.neon' => 'phpstan-strict'] as $config => $name) {
            $this->assertSame(1, preg_match_all('/^\s*level:/m', self::read($config)), "{$config} must state its level once");
            $this->assertSame(1, preg_match('/^ *level: *(\d+) *$/m', self::read($config), $level), "{$config} must state its level as a plain integer");
            $this->assertSame((int) ($level[1] ?? -1), $manifest[$name.'.level']['value'] ?? null, "the thresholds job reads a level {$config} does not run at");
        }
    }

    /**
     * 🛑 PHPStan analyses everything it did: no path dropped, nothing
     * excluded beyond the three that hold no first-party code, no first-party
     * include (a baseline file is a list of ignored errors the count above
     * would not see), and no strict namespace back at level 8.
     */
    public function test_phpstan_still_analyses_everything(): void
    {
        $config = self::read('phpstan.neon');
        $strict = self::read('phpstan-strict.neon');

        foreach (['app', 'config', 'database', 'routes', 'tests'] as $path) {
            $this->assertContains($path, self::neonItems($config, 'paths'), "phpstan.neon no longer analyses {$path}");
        }

        foreach (['phpstan.neon' => $config, 'phpstan-strict.neon' => $strict] as $name => $source) {
            foreach (self::neonItems($source, 'excludePaths') as $excluded) {
                $this->assertContains($excluded, ['bootstrap/cache', 'storage', 'vendor'], "{$name} excludes {$excluded} from analysis");
            }

            foreach (self::neonItems($source, 'includes') as $include) {
                $this->assertStringStartsWith('vendor/', $include, "{$name} includes first-party configuration, which can carry ignored errors");
            }
        }

        $this->assertSame([], array_values(array_diff(self::STRICT_PATHS, self::neonItems($strict, 'paths'))), 'a namespace left level 9');
    }

    /**
     * 🛑 Psalm's taint analysis still covers the application: `app/` is a
     * project directory, nothing first-party is ignored, psalm.xml names no
     * baseline (CI passes `psalm-baseline.xml`, whose size is the
     * `psalm_taint_baseline` ceiling), and no taint issue is configured away. Its ordinary issue
     * set is suppressed by design (psalm.xml says why); a `Tainted*` handler
     * is the one that would matter.
     */
    public function test_psalm_still_analyses_everything(): void
    {
        $psalm = self::psalm();
        $root = $psalm->documentElement;

        $this->assertInstanceOf(\DOMElement::class, $root);
        $this->assertFalse($root->hasAttribute('errorBaseline'), 'psalm.xml accepts a baseline of findings');
        $this->assertContains('app', self::psalmProjectFiles($psalm));

        foreach ($psalm->getElementsByTagName('ignoreFiles') as $ignored) {
            foreach ($ignored->getElementsByTagName('*') as $entry) {
                $this->assertContains($entry->getAttribute('name'), ['vendor', 'storage', 'bootstrap/cache'], "psalm.xml ignores {$entry->getAttribute('name')}");
            }
        }

        foreach ($psalm->getElementsByTagName('issueHandlers') as $handlers) {
            foreach ($handlers->childNodes as $handler) {
                if ($handler instanceof \DOMElement) {
                    $this->assertStringStartsNotWith('Tainted', $handler->tagName, "psalm.xml configures {$handler->tagName}, a taint finding");
                }
            }
        }
    }

    /**
     * The counters count what the tools act on. Skips written in a comment
     * or a string, and a helper whose name begins `markTestSkipped`, are not
     * sites; each real form is, including an attribute that is not first in
     * its group. A PHPStan tag counts wherever it sits in a comment, because
     * PHPStan reads it there; a Psalm tag only where it opens a line.
     */
    public function test_the_counters_count_what_the_tools_act_on(): void
    {
        $tests = <<<'PHP'
            <?php
            // $this->markTestSkipped('a comment');
            $text = '->skip(';
            $this->markTestSkippedUnlessPublished();
            $request->only('name');
            $this->markTestSkipped('one');
            self::markTestIncomplete('two');
            it('three')->skip();
            it('four')->skipOnWindows();
            test('five')->todo();
            todo('six');
            #[\PHPUnit\Framework\Attributes\RequiresPhpExtension('ldap')]
            #[Test, RequiresOperatingSystem('Linux')]
            function eight(): void {}
            it('focused')->only();
            PHP;

        $sites = self::skipSites('fixture', $tests);

        $this->assertCount(8, $sites['skips'], implode(', ', $sites['skips']));
        $this->assertSame(['fixture:15'], $sites['focus']);

        $tag = self::PHPSTAN_TAG;
        $annotated = <<<PHP
            <?php
            /**
             * The `@psalm-taint-escape` below is a claim; so is {$tag}-line here.
             *
             * @psalm-taint-escape html
             */
            // {$tag} argument.type
            /** {$tag}-next-line */
            PHP;

        $this->assertSame(['fixture:5'], self::psalmTags('fixture', $annotated));
        $this->assertSame(['fixture:3', 'fixture:7', 'fixture:8'], self::phpstanIgnores('fixture', $annotated));
    }

    /**
     * Fails unless the count equals the committed ceiling, naming every site
     * so that a new one can be found.
     *
     * @param  list<string>  $sites
     */
    private function assertCeiling(string $key, array $sites, string $what): void
    {
        $ceiling = self::committed($key);
        $count = count($sites);

        $advice = $count > $ceiling
            ? "a new one lowers the bar (§9.4). Remove it; raising `{$key}` in config/docup.php is a gate change the `thresholds` job refuses"
            : "lower `{$key}` in config/docup.php to {$count} in this commit, or the slack could be spent later without touching the gate";

        $this->assertSame($ceiling, $count, "{$count} {$what} against a ceiling of {$ceiling}: {$advice}.\n".implode("\n", $sites));
    }

    /**
     * The places in one PHP source that skip a test, and those that focus
     * the run on one test (`only()`), as `label:line`. Read from tokens with
     * comments dropped, so only code counts.
     *
     * @return array{skips: list<string>, focus: list<string>}
     */
    private static function skipSites(string $label, string $source): array
    {
        $tokens = array_values(array_filter(
            \PhpToken::tokenize($source),
            static fn (\PhpToken $token): bool => ! $token->isIgnorable(),
        ));

        $names = [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED];
        $calls = [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON];
        $sites = ['skips' => [], 'focus' => []];
        $attribute = 0;

        foreach ($tokens as $index => $token) {
            if ($token->is(T_ATTRIBUTE)) {
                $attribute = 1;

                continue;
            }

            if ($attribute > 0) {
                $attribute += match ($token->text) {
                    '[' => 1,
                    ']' => -1,
                    default => 0,
                };

                // Every attribute in the group, not only the first.
                if ($token->is($names) && str_starts_with(self::basename($token->text), 'Requires')) {
                    $sites['skips'][] = "{$label}:{$token->line}";
                }

                continue;
            }

            $previous = $tokens[$index - 1] ?? null;
            $next = $tokens[$index + 1] ?? null;

            if ($previous === null || $next?->text !== '(' || ! $token->is($names)) {
                continue;
            }

            $method = strtolower($token->text);

            if ($previous->is($calls)) {
                if (in_array($method, ['marktestskipped', 'marktestincomplete', 'skip', 'skiplocally', 'todo'], true) || str_starts_with($method, 'skipon')) {
                    $sites['skips'][] = "{$label}:{$token->line}";
                }

                if ($method === 'only' && ($tokens[$index + 2] ?? null)?->text === ')') {
                    $sites['focus'][] = "{$label}:{$token->line}";
                }

                continue;
            }

            // Pest's `todo('...')`, the function rather than the method.
            if (strtolower(self::basename($token->text)) === 'todo' && ! $previous->is([T_FUNCTION, T_NEW])) {
                $sites['skips'][] = "{$label}:{$token->line}";
            }
        }

        return $sites;
    }

    /**
     * Each PHPStan ignore tag in one PHP source's comments, as `label:line`.
     * PHPStan's parser looks for the tag anywhere in a comment, so this does
     * too: a tag in the middle of a sentence still ignores errors.
     *
     * @return list<string>
     */
    private static function phpstanIgnores(string $label, string $source): array
    {
        $sites = [];

        foreach (\PhpToken::tokenize($source) as $token) {
            if (! $token->is([T_COMMENT, T_DOC_COMMENT])) {
                continue;
            }

            $offset = 0;

            while (($position = strpos($token->text, self::PHPSTAN_TAG, $offset)) !== false) {
                $sites[] = $label.':'.($token->line + substr_count(substr($token->text, 0, $position), "\n"));
                $offset = $position + 1;
            }
        }

        return $sites;
    }

    /**
     * The Psalm suppressing tags in one PHP source, as `label:line`. Psalm
     * reads a tag only where it opens a docblock line, so a tag named
     * mid-sentence is prose and is not counted.
     *
     * @return list<string>
     */
    private static function psalmTags(string $label, string $source): array
    {
        $sites = [];

        foreach (\PhpToken::tokenize($source) as $token) {
            if (! $token->is([T_COMMENT, T_DOC_COMMENT])) {
                continue;
            }

            foreach (explode("\n", $token->text) as $offset => $line) {
                if (preg_match('~^\s*(?:/\*\*?|//|#|\*)?\s*@psalm-(?:suppress|taint-escape)\b~', $line) === 1) {
                    $sites[] = $label.':'.($token->line + $offset);
                }
            }
        }

        return $sites;
    }

    /**
     * The items of a NEON block list under `$key:`, at whatever depth the key
     * sits. An inline list (`key: [a, b]`) fails rather than reading as
     * empty, because an empty list is the answer a bypass wants.
     *
     * @return list<string>
     */
    private static function neonItems(string $source, string $key): array
    {
        $items = [];
        $keyIndent = null;
        $itemIndent = null;

        foreach (preg_split('/\R/', $source) ?: [] as $line) {
            $content = ltrim($line);

            if ($content === '' || str_starts_with($content, '#')) {
                continue;
            }

            $indent = strlen($line) - strlen($content);

            if ($keyIndent === null) {
                if (preg_match('/^'.preg_quote($key, '/').':\s*(\S.*)?$/', $content, $match) === 1) {
                    self::assertTrue(! isset($match[1]) || str_starts_with($match[1], '#'), "`{$key}` is written inline; the gate reads block lists only");
                    $keyIndent = $indent;
                }

                continue;
            }

            if ($indent <= $keyIndent) {
                break;
            }

            if (str_starts_with($content, '-')) {
                $itemIndent ??= $indent;

                if ($indent === $itemIndent) {
                    $items[] = trim(substr($content, 1));
                }
            }
        }

        return $items;
    }

    /**
     * A committed gate number, read the way the `thresholds` job reads it,
     * after checking that the job and PHP cannot read it differently.
     */
    private static function committed(string $key): int
    {
        $config = self::read('config/docup.php');

        $mentions = array_values(array_filter(
            \PhpToken::tokenize($config),
            static fn (\PhpToken $token): bool => preg_match('/\b'.$key.'\b/', $token->text) === 1,
        ));

        self::assertCount(1, $mentions, "config/docup.php must name `{$key}` once, as its key; a second mention can be taken for the number");
        self::assertSame("'{$key}'", $mentions[0]->text, "`{$key}` is mentioned in config/docup.php only in a comment or a string");
        self::assertSame(1, preg_match("/^ *'{$key}' => (\\d+),\$/m", $config, $value), "`{$key}` must be a plain integer alone on its line");

        return (int) $value[1];
    }

    /**
     * Psalm's project files: its `<directory>` and `<file>` entries, outside
     * `<ignoreFiles>`.
     *
     * @return list<string>
     */
    private static function psalmProjectFiles(\DOMDocument $psalm): array
    {
        $paths = [];

        foreach ($psalm->getElementsByTagName('projectFiles') as $project) {
            foreach ($project->childNodes as $entry) {
                if ($entry instanceof \DOMElement && in_array($entry->tagName, ['directory', 'file'], true)) {
                    $paths[] = $entry->getAttribute('name');
                }
            }
        }

        return $paths;
    }

    /**
     * Every PHP file under the given paths. A path that is a file is taken as
     * it is, whatever its extension (`artisan`).
     *
     * @param  list<string>  $paths
     * @return list<string>
     */
    private static function phpFiles(array $paths): array
    {
        $files = [];

        foreach ($paths as $path) {
            $absolute = self::ROOT.'/'.$path;

            if (is_file($absolute)) {
                $files[] = $absolute;

                continue;
            }

            self::assertDirectoryExists($absolute);

            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($absolute, \FilesystemIterator::SKIP_DOTS));

            foreach ($iterator as $file) {
                if ($file instanceof \SplFileInfo && $file->isFile() && $file->getExtension() === 'php') {
                    $files[] = $file->getPathname();
                }
            }
        }

        sort($files);

        return $files;
    }

    private static function psalm(): \DOMDocument
    {
        $psalm = new \DOMDocument;
        self::assertTrue($psalm->load(self::ROOT.'/psalm.xml'), 'psalm.xml does not parse');

        return $psalm;
    }

    private static function basename(string $name): string
    {
        return basename(str_replace('\\', '/', $name));
    }

    private static function relative(string $file): string
    {
        return ltrim(str_replace('\\', '/', substr($file, strlen(self::ROOT))), '/');
    }

    private static function read(string $file): string
    {
        return (string) file_get_contents(self::ROOT.'/'.$file);
    }
}
