<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Support;

use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\Namespace_;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;

/**
 * Measures the quantities the code-health ratchet holds down (Q-07, Q-08 and
 * Q-17): long methods, large classes, public methods without PHPDoc, and
 * phases of the build plan named in the tree.
 *
 * Length is counted in CODE lines: a line holding nothing but a comment or
 * whitespace counts for nothing. This codebase puts the reason beside the rule,
 * so a ceiling on raw lines would make deleting a reason the cheapest way under
 * it. That is the opposite of what the ceiling is for.
 *
 * A public method counts as documented when it has its own docblock, or when
 * the method it implements or overrides has one: an interface's contract is
 * written once, on the interface. Q-17's recommendation accepts that, and
 * copying the text onto every implementation would leave copies to drift apart.
 *
 * The parser is nikic/php-parser, which PHPUnit's own coverage library
 * requires, so measuring adds no dependency.
 */
final class CodeHealth
{
    /** A phase of §17's plan named in prose: the word, a space, and its number with an optional letter suffix. */
    private const string PHASE = '/\bPhases? \d+[a-z]?\b/';

    /** The directories measured for phase history, beside the files at the root. */
    private const array ROOTS = ['.github', 'app', 'bootstrap', 'config', 'database', 'deploy', 'docs', 'lang', 'resources', 'routes', 'tests'];

    /** Directories `.gitignore` ignores wherever they appear. */
    private const array IGNORED_NAMES = ['.git', '.pnpm-store', 'node_modules', 'vendor'];

    /** Directories `.gitignore` ignores under the measured roots. Two of them hold private keys. */
    private const array IGNORED_DIRECTORIES = ['bootstrap/cache/', 'bootstrap/ssr/', 'deploy/keycloak-tls/', 'deploy/openldap-tls/', 'tests/Fixtures/AbuseCorpus/_generated/'];

    /**
     * Files `.gitignore` ignores, the construction files among them, and the
     * generated lock files. 🛑 Key material and environment files are never
     * opened, whatever they might hold.
     */
    private const string IGNORED_FILES = '/^(?:\.env(?!\.example$).*|.*\.(?:pem|key|crt|p12|pfx|sqlite|sqlite-journal|swp|swo|tsbuildinfo|scratch)|CLAUDE(?:\.local)?\.md|.*\.local\.md|TODO\.local.*|scratch\..*|.*-probe\.php|auth\.json|composer\.lock|package-lock\.json|\.phpunit\.result\.cache|\.phpstan\.cache|\.php-cs-fixer\.cache|\.pint\.cache|\.aider.*|Homestead\.(?:json|yaml)|(?:pnpm|npm)-debug\.log.*|yarn-error\.log|infection\.log|\.DS_Store|Thumbs\.db|desktop\.ini|core(?:\..*)?|.*\.stackdump)$/';

    /**
     * Every method over the method ceiling, every class over the class
     * ceiling, and every file with an undocumented public method.
     *
     * Methods are keyed `Class::method` and classes by name, each with its
     * code lines. Files are keyed by path from the project root, each with
     * how many undocumented public methods it holds.
     *
     * @param  string  $directory  the tree to measure, relative to the project root
     * @return array{methods: array<string, int>, classes: array<string, int>, undocumented: array<string, int>}
     *
     * @throws \ReflectionException when a measured class cannot be loaded
     */
    public static function measure(string $directory, int $methodCeiling, int $classCeiling): array
    {
        $parser = (new ParserFactory)->createForHostVersion();
        $finder = new NodeFinder;
        $methods = [];
        $classes = [];
        $undocumented = [];

        foreach (self::files($directory) as $path) {
            $source = (string) file_get_contents($path);
            $statements = $parser->parse($source) ?? [];
            $code = self::codeLines($source);
            $namespace = $finder->findFirstInstanceOf($statements, Namespace_::class)?->name?->toString() ?? '';

            foreach ($finder->findInstanceOf($statements, ClassLike::class) as $type) {
                // An anonymous class is measured as part of the method around it.
                if ($type->name === null) {
                    continue;
                }

                $class = ltrim($namespace.'\\'.$type->name->toString(), '\\');
                $size = self::count($code, $type->getStartLine(), $type->getEndLine());

                if ($size > $classCeiling) {
                    $classes[$class] = $size;
                }

                foreach ($type->getMethods() as $method) {
                    $name = $method->name->toString();
                    $length = self::count($code, $method->getStartLine(), $method->getEndLine());

                    if ($length > $methodCeiling) {
                        $methods[$class.'::'.$name] = $length;
                    }

                    if ($method->isPublic() && $method->getDocComment() === null && ! self::inheritsDocumentation($class, $name)) {
                        $undocumented[$path] = ($undocumented[$path] ?? 0) + 1;
                    }
                }
            }
        }

        ksort($methods);
        ksort($classes);
        ksort($undocumented);

        return ['methods' => $methods, 'classes' => $classes, 'undocumented' => $undocumented];
    }

    /**
     * How many times each file names a phase of the build plan, for every file that does.
     *
     * A phase is the order the product was built in, which is history: it
     * belongs in a commit message, and the reason for a rule belongs beside the
     * rule with the section it satisfies (Q-07). Every text file in the tree
     * counts, so a phase named in configuration, a script or a published page
     * counts as much as one in a comment.
     *
     * The walk mirrors `.gitignore`, because the app container has no git to
     * ask: it skips what git ignores under the measured roots, and never opens
     * key material or an environment file.
     *
     * @return array<string, int> keyed by path from the project root
     */
    public static function phaseHistory(): array
    {
        $counts = [];

        foreach (self::trackedText() as $path) {
            $found = preg_match_all(self::PHASE, (string) file_get_contents(base_path($path)));

            if ($found > 0) {
                $counts[$path] = $found;
            }
        }

        ksort($counts);

        return $counts;
    }

    /**
     * The text files git would track under the measured roots, relative to the project root.
     *
     * @return list<string>
     */
    private static function trackedText(): array
    {
        $root = rtrim(str_replace('\\', '/', base_path()), '/').'/';
        $files = [];

        foreach (new \DirectoryIterator($root) as $entry) {
            if ($entry->isFile() && self::readable($entry->getFilename(), $entry->getPathname())) {
                $files[] = $entry->getFilename();
            }
        }

        foreach (self::ROOTS as $directory) {
            $walk = new \RecursiveIteratorIterator(new \RecursiveCallbackFilterIterator(
                new \RecursiveDirectoryIterator($root.$directory, \FilesystemIterator::SKIP_DOTS),
                static function (\SplFileInfo $file) use ($root): bool {
                    $path = substr(str_replace('\\', '/', $file->getPathname()), strlen($root));

                    if ($file->isDir()) {
                        return ! in_array($file->getFilename(), self::IGNORED_NAMES, true)
                            && ! in_array($path.'/', self::IGNORED_DIRECTORIES, true);
                    }

                    return self::readable($file->getFilename(), $file->getPathname());
                },
            ));

            /** @var \SplFileInfo $file */
            foreach ($walk as $file) {
                $files[] = substr(str_replace('\\', '/', $file->getPathname()), strlen($root));
            }
        }

        sort($files);

        return $files;
    }

    /**
     * Whether a file is one to read: not ignored, not secret, and text.
     */
    private static function readable(string $name, string $path): bool
    {
        if (preg_match(self::IGNORED_FILES, $name) === 1) {
            return false;
        }

        $head = (string) file_get_contents($path, length: 8000);

        return ! str_contains($head, "\0");
    }

    /**
     * Whether the interface or parent method this one implements carries a docblock.
     *
     * @throws \ReflectionException when the class cannot be loaded
     */
    private static function inheritsDocumentation(string $class, string $method): bool
    {
        try {
            $prototype = (new \ReflectionMethod($class, $method))->getPrototype();
        } catch (\ReflectionException) {
            // getPrototype() throws for a method with no prototype: nothing to inherit.
            return false;
        }

        return $prototype->getDocComment() !== false;
    }

    /**
     * The PHP files under a directory, relative to the project root, in a stable order.
     *
     * @return list<string>
     */
    private static function files(string $directory): array
    {
        $files = [];
        $root = rtrim(str_replace('\\', '/', base_path()), '/').'/';

        /** @var \SplFileInfo $file */
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(base_path($directory), \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() === 'php') {
                $files[] = substr(str_replace('\\', '/', $file->getPathname()), strlen($root));
            }
        }

        sort($files);

        return $files;
    }

    /**
     * The line numbers that hold at least one token other than whitespace or a comment.
     *
     * @return array<int, true>
     */
    private static function codeLines(string $source): array
    {
        $lines = [];

        foreach (token_get_all($source) as $token) {
            if (! is_array($token) || in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            // A token can span lines (a heredoc, a multi-line string): each one is code.
            for ($line = $token[2], $last = $token[2] + substr_count($token[1], "\n"); $line <= $last; $line++) {
                $lines[$line] = true;
            }
        }

        return $lines;
    }

    /**
     * How many code lines fall between two line numbers, inclusive.
     *
     * @param  array<int, true>  $code
     */
    private static function count(array $code, int $from, int $to): int
    {
        $count = 0;

        for ($line = $from; $line <= $to; $line++) {
            $count += isset($code[$line]) ? 1 : 0;
        }

        return $count;
    }
}
