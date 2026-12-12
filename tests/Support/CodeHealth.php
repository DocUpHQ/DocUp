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
 * Measures the three quantities the code-health ratchet holds down (§17 Phase
 * 45, Q-08 and Q-17): long methods, large classes, and public methods without
 * PHPDoc.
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
