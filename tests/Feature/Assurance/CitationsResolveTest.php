<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Assurance;

use Tests\TestCase;

/**
 * 🛑 Every section citation in the repository names a section the
 * specification has (RM-101 L-04).
 *
 * A citation is how a reader finds the reason for a rule, and one that
 * resolves nowhere is a reason nobody can check. The review found roughly a
 * hundred: there were 105, from nine numbers, each a requirement's earlier
 * place — the upload API, now §8.19.6, was cited 42 times as 8.21.6. The
 * numbers are in `tests/Requirements/sections.txt`, generated from the
 * specification by `tests/Requirements/sections.php`: numbers only, for the
 * reason stop-requirements.txt gives, and compared with the specification
 * wherever it is present.
 *
 * A citation is `§` or `SPEC ` and a number. One of another document — an
 * RFC, OIDC Core, SAML Profiles, ASVS, PCI DSS — names that document just
 * before it, on its line or at the end of the line above, and is not DocUp's
 * to resolve.
 *
 * The same walk holds the other citation a comment makes: the name of the
 * test that holds a rule (RM-264).
 */
final class CitationsResolveTest extends TestCase
{
    private const string LIST = 'tests/Requirements/sections.txt';

    private const string SPECIFICATION = '_docs/01-CORE-SPECIFICATION.md';

    /** Where the product's own text is. */
    private const array ROOTS = ['.github', 'app', 'bootstrap', 'config', 'database', 'deploy', 'docs', 'lang', 'resources', 'routes', 'tests'];

    /**
     * Inside those roots and not the product's text: a generated cache,
     * local certificates (both ignored by git), and the lists citations are
     * resolved against.
     */
    private const array SKIPPED = ['bootstrap/cache/', 'deploy/keycloak-tls/', 'deploy/openldap-tls/', 'tests/Requirements/'];

    /**
     * At the top level: the environment (🛑 never read: it holds secrets),
     * the construction-only notes `.gitignore` keeps out of the repository,
     * and two lock files with nothing to cite.
     */
    private const array SKIPPED_AT_TOP = ['.env', 'CLAUDE.md', '.phpunit.result.cache', 'composer.lock', 'package-lock.json'];

    private const array BINARY = ['ico', 'png', 'jpg', 'jpeg', 'gif', 'webp', 'woff', 'woff2', 'ttf', 'eot', 'pdf', 'gz', 'tgz', 'zip', 'tar', 'phar'];

    /** Bytes, not /u: a hostile fixture is not valid UTF-8, and is still read. */
    private const string CITATION = '/(?:\xC2\xA7 ?|SPEC )(\d+(?:\.\d+)*)/';

    /**
     * A test's short name — a class name ending in `Test` — and the
     * `::test_` method after it when one is named: bare, in a `{@see}` or at
     * the end of a path.
     */
    private const string TEST_NAME = '/\b([A-Z][A-Za-z0-9]+Test)\b(?:::(test_\w+))?/';

    /**
     * Names that are examples of a shape, not citations:
     * - `SomeTest` and `ToTest`, which `resources/assurance/asvs-matrix.yaml`
     *   uses to show its citation forms and `AsvsMatrixTest` repeats in a
     *   message;
     * - the metasyntactic `FooTest`, `BarTest` and `OtherTest`, which
     *   `AsvsEvidence` and its test use as invented classes in a JUnit
     *   report. No real test carries one of these names. A plausible
     *   name does not belong here, because a stale citation under that name
     *   would then pass unseen.
     */
    private const array PLACEHOLDER_TESTS = ['SomeTest', 'ToTest', 'FooTest', 'BarTest', 'OtherTest'];

    /** A named document just before the citation, or an RFC's number. */
    private const string ANOTHER_DOCUMENT = '/(?:RFC|OIDC|OpenID|Core|SAML|Profiles|Bindings|ASVS|WCAG|OAuth|JWS|JWT|JWA|ACME|NIST|PKCS|X\.509|draft-|ISO|DSS|PCI|CSS|Scoping|\d{4}\s*$)/';

    public function test_every_citation_names_a_section_that_exists(): void
    {
        $known = array_flip($this->sections());
        $unresolved = [];
        $scanned = 0;

        foreach ($this->files() as $relative => $absolute) {
            $scanned++;

            foreach ($this->unresolvedIn((string) file_get_contents($absolute), $known) as [$line, $number]) {
                $unresolved[] = "{$relative}:{$line} cites {$number}";
            }
        }

        $this->assertGreaterThan(1000, $scanned, 'the walk reached the product, not an empty tree');
        $this->assertSame([], $unresolved, "these citations name no section of the specification:\n".implode("\n", $unresolved));
    }

    /**
     * The check catches what it exists to catch and passes what it must: a
     * planted citation of a section that does not exist, in either spelling,
     * fails; one of another document does not.
     */
    public function test_a_planted_citation_is_caught_and_a_foreign_one_is_not(): void
    {
        $known = array_flip($this->sections());

        // Built rather than written, so this file holds no citation of its own.
        $mark = "\u{00A7}";
        $spec = 'SPEC'.' ';

        $this->assertSame([[2, '8.99.1']], $this->unresolvedIn("/**\n * The rule ({$mark}8.99.1) and its reason.\n */", $known));
        $this->assertSame([[1, '8.21.6']], $this->unresolvedIn("# {$spec}8.21.6 documented a 1 GB ceiling", $known));
        $this->assertSame([], $this->unresolvedIn("# {$spec}8.19.6 documents a 1 GB ceiling, {$mark}18.18 too", $known));
        $this->assertSame([], $this->unresolvedIn(" * RFC 8555 {$mark}7.5.1 says so, and 9700 {$mark}2.1.1 agrees.", $known));
        $this->assertSame([], $this->unresolvedIn(" * the hash OIDC\n * Core {$mark}3.1.3.6 describes", $known));
    }

    /**
     * 🛑 Every test a comment names exists, and so does the test method it
     * names (RM-264).
     *
     * A comment naming the test that asserts a rule is how a reader learns
     * the rule is held, and a name that resolves to no test is a guarantee
     * nobody holds. Thirty resolved to nothing when this was written: tests
     * cited by a name they no longer had, and five rules whose test had never
     * been written.
     */
    public function test_every_test_a_comment_names_exists(): void
    {
        $tests = $this->indexOfTests();
        $unresolved = [];

        foreach ($this->files() as $relative => $absolute) {
            foreach ($this->unresolvedTestsIn((string) file_get_contents($absolute), $tests) as [$line, $name]) {
                $unresolved[] = "{$relative}:{$line} names {$name}";
            }
        }

        $this->assertGreaterThan(300, count($tests), 'the index reached the suite, not an empty tree');
        $this->assertSame([], $unresolved, "these name a test that does not exist:\n".implode("\n", $unresolved));
    }

    /**
     * The check catches a test that does not exist and a method a real test
     * does not have, and passes a real test, a real method and a class of the
     * product's own whose name ends in `Test`.
     */
    public function test_a_planted_test_name_is_caught_and_a_real_one_is_not(): void
    {
        $tests = $this->indexOfTests();

        // Built rather than written, so this file names no missing test of its own.
        $missing = 'Nowhere'.'Test';
        $method = 'test_'.'nowhere';

        $this->assertSame([[2, $missing]], $this->unresolvedTestsIn("/**\n * `{$missing}` asserts it.\n */", $tests));
        $this->assertSame([[1, 'CitationsResolveTest::'.$method]], $this->unresolvedTestsIn(" * {@see CitationsResolveTest::{$method}()}", $tests));
        $this->assertSame([], $this->unresolvedTestsIn(' * `CitationsResolveTest::test_every_test_a_comment_names_exists()` and `IsolationSelfTest`', $tests));
    }

    public function test_the_list_matches_the_specification_where_it_is_present(): void
    {
        $specification = base_path(self::SPECIFICATION);

        if (! is_file($specification)) {
            // Not a skip, for the reason StopRequirementsNamedTest gives.
            $this->assertFileDoesNotExist($specification);

            return;
        }

        $generated = shell_exec(
            escapeshellarg(PHP_BINARY).' '.escapeshellarg(base_path('tests/Requirements/sections.php')).' '.escapeshellarg($specification),
        );

        $this->assertIsString($generated);
        $this->assertSame(
            array_values(array_filter(explode("\n", trim($generated)))),
            $this->sections(),
            'tests/Requirements/sections.txt is stale: regenerate it with tests/Requirements/sections.php',
        );
    }

    /**
     * The unresolved citations in one text, by line.
     *
     * @param  array<string, int>  $known  section number => any
     * @return list<array{int, string}> line number, cited number
     */
    private function unresolvedIn(string $text, array $known): array
    {
        $lines = explode("\n", $text);
        $unresolved = [];

        foreach ($lines as $index => $line) {
            if (preg_match_all(self::CITATION, $line, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) < 1) {
                continue;
            }

            foreach ($matches as $match) {
                $number = rtrim($match[1][0], '.');

                if (isset($known[$number])) {
                    continue;
                }

                // Fifty characters before it, across the line break: a comment
                // wraps "RFC 8555" and "§6.1" onto two lines as often as not.
                $before = ($index > 0 ? mb_substr($lines[$index - 1], -40).' ' : '').substr($line, 0, $match[0][1]);

                if (preg_match(self::ANOTHER_DOCUMENT, mb_substr($before, -50)) === 1) {
                    continue;
                }

                $unresolved[] = [$index + 1, $number];
            }
        }

        return $unresolved;
    }

    /**
     * Every class whose name ends in `Test`, by short name: the suite's, with
     * the test methods each declares, and the product's own with null — a
     * self-test the product runs is a class, not a citation of the suite.
     *
     * Short names, because that is how a comment names a test. Suite classes
     * that share one (there are several `ExitCriteriaTest`s) pool their
     * methods, so a method is checked against all of them.
     *
     * @return array<string, array<string, true>|null>
     */
    private function indexOfTests(): array
    {
        $classes = [];

        foreach ($this->files() as $relative => $absolute) {
            if (preg_match('#^(tests|app)/(?:.+/)?([A-Z][A-Za-z0-9]+Test)\.php$#', $relative, $name) !== 1) {
                continue;
            }

            if ($name[1] === 'app') {
                $classes[$name[2]] = null;

                continue;
            }

            preg_match_all('/function (test_\w+)\s*\(/', (string) file_get_contents($absolute), $methods);

            $classes[$name[2]] = ($classes[$name[2]] ?? []) + array_fill_keys($methods[1], true);
        }

        return $classes;
    }

    /**
     * The test names in one text that resolve to nothing, by line.
     *
     * @param  array<string, array<string, true>|null>  $tests  from {@see self::indexOfTests()}
     * @return list<array{int, string}> line number, the name as cited
     */
    private function unresolvedTestsIn(string $text, array $tests): array
    {
        $unresolved = [];

        foreach (explode("\n", $text) as $index => $line) {
            if (preg_match_all(self::TEST_NAME, $line, $matches, PREG_SET_ORDER) < 1) {
                continue;
            }

            foreach ($matches as $match) {
                $class = $match[1];
                $method = $match[2] ?? '';

                if (in_array($class, self::PLACEHOLDER_TESTS, true)) {
                    continue;
                }

                if (! array_key_exists($class, $tests)) {
                    $unresolved[] = [$index + 1, $class];
                } elseif ($method !== '' && $tests[$class] !== null && ! isset($tests[$class][$method])) {
                    $unresolved[] = [$index + 1, $class.'::'.$method];
                }
            }
        }

        return $unresolved;
    }

    /** @return list<string> */
    private function sections(): array
    {
        $lines = file(base_path(self::LIST), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);

        $this->assertIsArray($lines, self::LIST.' must exist');

        return array_values(array_filter(
            array_map(static fn (string $line): string => trim($line), $lines),
            static fn (string $line): bool => $line !== '' && ! str_starts_with($line, '#'),
        ));
    }

    /** @return array<string, string> relative path => absolute path */
    private function files(): array
    {
        $base = base_path();
        $files = [];

        foreach (self::ROOTS as $root) {
            if (! is_dir($base.'/'.$root)) {
                continue;
            }

            $walk = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($base.'/'.$root, \FilesystemIterator::SKIP_DOTS));

            foreach ($walk as $file) {
                if (! $file instanceof \SplFileInfo || ! $file->isFile() || in_array(strtolower($file->getExtension()), self::BINARY, true)) {
                    continue;
                }

                $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($base) + 1));

                foreach (self::SKIPPED as $skipped) {
                    if (str_starts_with($relative, $skipped)) {
                        continue 2;
                    }
                }

                $files[$relative] = $file->getPathname();
            }
        }

        foreach ((array) scandir($base) as $name) {
            if (! is_string($name) || ! is_file($base.'/'.$name) || in_array($name, self::SKIPPED_AT_TOP, true)) {
                continue;
            }

            // Every `.env.*` but the example: an environment file is never read.
            if (str_starts_with($name, '.env.') && $name !== '.env.example') {
                continue;
            }

            $files[$name] = $base.'/'.$name;
        }

        return $files;
    }
}
