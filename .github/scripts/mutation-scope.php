<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

/*
|------------------------------------------------------------------------------
| The mutation gate's classes, computed from the diff (SPEC 9.4, Phase 45 Q-02)
|------------------------------------------------------------------------------
| SPEC 9.4 asks for "a mutation score ≥75% on changed domain code" in the
| security-critical areas. Until Phase 45 the gate measured six classes named
| in the workflow, so a change to `EffectiveAccess`, the `Resolver` or the
| ingestor was never mutation-tested at all.
|
| The plan has two parts, both read from `config/docup.php`:
|
|   - the permanent groups, `mutation_groups`. The core deciders are on it
|     whatever a pull request touches, because they are where a surviving
|     mutant is a disclosure;
|   - a `changed` group per area: every class whose CODE the diff changes
|     under `mutation_namespaces`, and that is not already in a permanent
|     group. It is measured with the tests that name it, plus the test
|     folders of its area.
|
| "Changed" means the code changed: the file's tokens, without comments and
| whitespace, differ between the merge base and the head. A pull request
| that only corrects comments changes no domain code, and mutating every
| class it touched would turn a typo fix into hours of CI.
|
| Each group is one job in the workflow's matrix, so the groups run side by
| side rather than end to end.
|
| 🛑 A changed security-critical class that no test names, and whose area has
| no test folder, is refused here rather than measured. Mutating it with no
| test would report every mutant UNCOVERED, which fails the gate anyway, but
| this says why in one line. Pest given no test path runs the whole suite,
| which is the other thing this refusal prevents.
|
| 🛑 Each group carries its FILES, and the workflow gives Pest those, as
| `--path`, rather than the class names. Pest matches a `--class` value by
| prefix, and only where `class` or `trait` precedes the name. That has two
| consequences. `App\Auth\Role` also mutated `RoleGrants`, `RoleInheritance`
| and `RoleAssignments`, none of which the group named. And the `Role` enum
| it did name was never mutated (RM-257). A file names one class exactly.
|
| Usage in CI:  php .github/scripts/mutation-scope.php <base, or empty> [<head>]
| It writes `matrix=<json>` to $GITHUB_OUTPUT when that is set, and prints the
| plan either way.
*/

require_once __DIR__.'/gate-scope.php';

final class MutationScope
{
    /**
     * The matrix: one entry per permanent group, and one for the changed classes.
     *
     * @param  array<array-key, mixed>  $critical  `docup.gates.security_critical`
     * @param  list<string>  $changed  paths the diff added, modified or renamed
     * @param  callable(string): list<string>  $testsNaming  test files that name a short class name
     * @param  callable(string): bool  $isDirectory  whether a test folder exists
     * @param  callable(string): bool  $codeChanged  whether a changed path's code changed, not only its comments
     * @return list<array{name: string, classes: string, paths: string, tests: string}>
     *
     * @throws RuntimeException when the configuration has no groups, a permanent group names a class with no file, or a changed class has no test
     */
    public static function plan(array $critical, array $changed, callable $testsNaming, callable $isDirectory, callable $codeChanged): array
    {
        $matrix = [];
        $permanent = [];

        foreach (is_array($critical['mutation_groups'] ?? null) ? $critical['mutation_groups'] : [] as $name => $group) {
            $classes = array_map(strval(...), is_array($group['classes'] ?? null) ? $group['classes'] : []);
            $tests = array_map(strval(...), is_array($group['tests'] ?? null) ? $group['tests'] : []);

            if ($classes === [] || $tests === []) {
                throw new RuntimeException("mutation group [{$name}] needs both classes and tests");
            }

            // A class with no file would be a group that mutates nothing:
            // Pest skips a path that does not exist, without a word.
            $paths = array_map(self::pathOf(...), $classes);

            foreach ($paths as $index => $path) {
                if (! is_file($path)) {
                    throw new RuntimeException("mutation group [{$name}] names {$classes[$index]}, and {$path} does not exist");
                }
            }

            $matrix[] = ['name' => (string) $name, 'classes' => implode(',', $classes), 'paths' => implode(',', $paths), 'tests' => implode(' ', $tests)];
            array_push($permanent, ...$classes);
        }

        if ($matrix === []) {
            throw new RuntimeException('docup.gates.security_critical.mutation_groups is empty');
        }

        $namespaces = array_values(array_map(strval(...), is_array($critical['mutation_namespaces'] ?? null) ? $critical['mutation_namespaces'] : []));

        /** @var array<string, array{classes: list<string>, paths: list<string>, tests: list<string>}> $areas */
        $areas = [];

        foreach ($changed as $path) {
            if (preg_match('#^app/(.+)\.php$#', $path, $match) !== 1) {
                continue;
            }

            $class = 'App\\'.str_replace('/', '\\', $match[1]);
            $namespace = self::namespaceOf($class, $namespaces);

            if ($namespace === null || in_array($class, $permanent, true) || ! $codeChanged($path)) {
                continue;
            }

            $short = substr($class, (int) strrpos($class, '\\') + 1);
            $area = substr($namespace, (int) strrpos($namespace, '\\') + 1);
            $found = $testsNaming($short);

            foreach (["tests/Unit/{$area}", "tests/Feature/{$area}"] as $folder) {
                if ($isDirectory($folder)) {
                    $found[] = $folder;
                }
            }

            if ($found === []) {
                throw new RuntimeException("{$class} is security-critical and changed, and no test names it or sits in tests/*/{$area}");
            }

            $areas[$area] ??= ['classes' => [], 'paths' => [], 'tests' => []];
            $areas[$area]['classes'][] = $class;
            $areas[$area]['paths'][] = $path;
            array_push($areas[$area]['tests'], ...$found);
        }

        ksort($areas);

        foreach ($areas as $area => $group) {
            $matrix[] = ['name' => "changed {$area}", 'classes' => implode(',', $group['classes']), 'paths' => implode(',', $group['paths']), 'tests' => implode(' ', self::withoutNested($group['tests']))];
        }

        return $matrix;
    }

    /**
     * The file that holds an `App\` class, by the PSR-4 rule `composer.json` sets.
     *
     * @throws RuntimeException when the class is not in the `App\` namespace
     */
    private static function pathOf(string $class): string
    {
        if (! str_starts_with($class, 'App\\')) {
            throw new RuntimeException("{$class} is not an App\\ class, so no group can name its file");
        }

        return 'app/'.str_replace('\\', '/', substr($class, 4)).'.php';
    }

    /**
     * A file's code with its comments and whitespace removed.
     *
     * Two versions with the same result differ only in what a reader sees,
     * not in what PHP runs. Whitespace inside a string is a string's
     * content, and is kept.
     */
    public static function code(string $php): string
    {
        $code = '';

        foreach (token_get_all($php) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT, T_WHITESPACE], true)) {
                $code .= ' ';

                continue;
            }

            $code .= is_array($token) ? $token[1] : $token;
        }

        return (string) preg_replace('/ +/', ' ', $code);
    }

    /**
     * The longest configured namespace that holds a class, or null when none does.
     *
     * @param  list<string>  $namespaces
     */
    private static function namespaceOf(string $class, array $namespaces): ?string
    {
        $best = null;

        foreach ($namespaces as $namespace) {
            if (str_starts_with($class, $namespace.'\\') && strlen($namespace) > strlen($best ?? '')) {
                $best = $namespace;
            }
        }

        return $best;
    }

    /**
     * Test paths, sorted, with any path inside a listed folder dropped.
     *
     * Pest would otherwise collect a file twice: once on its own and once
     * through its folder.
     *
     * @param  list<string>  $paths
     * @return list<string>
     */
    private static function withoutNested(array $paths): array
    {
        $paths = array_values(array_unique($paths));
        sort($paths);

        return array_values(array_filter($paths, static function (string $path) use ($paths): bool {
            foreach ($paths as $other) {
                if ($other !== $path && str_starts_with($path, rtrim($other, '/').'/')) {
                    return false;
                }
            }

            return true;
        }));
    }
}

if (PHP_SAPI === 'cli' && isset($argv) && realpath($argv[0]) === __FILE__) {
    [$base, $head] = [$argv[1] ?? '', $argv[2] ?? 'HEAD'];

    $critical = GateScope::gates((string) file_get_contents('config/docup.php'))['security_critical'] ?? [];
    $changed = [];
    $mergeBase = '';

    // An empty or all-zero base is a new branch or a manual run: the
    // permanent groups only.
    if ($base !== '' && trim($base, '0') !== '') {
        [$status, $diff] = gate_scope_git(['diff', '--name-only', '--diff-filter=AMR', $base.'...'.$head, '--', 'app']);
        $changed = array_values(array_filter(preg_split('/\R/', trim($diff)) ?: [], static fn (string $line): bool => $line !== ''));

        [$found, $mergeBase] = gate_scope_git(['merge-base', $base, $head]);
        $mergeBase = trim($mergeBase);

        if ($status !== 0 || $found !== 0 || $mergeBase === '') {
            fwrite(STDOUT, "::error::could not diff {$base}...{$head}\n");
            exit(1);
        }
    }

    try {
        $matrix = MutationScope::plan(
            is_array($critical) ? $critical : [],
            $changed,
            static function (string $short): array {
                [, $files] = gate_scope_git(['grep', '-l', '-w', '-F', $short, '--', 'tests/Unit', 'tests/Feature']);

                return array_values(array_filter(preg_split('/\R/', trim($files)) ?: [], static fn (string $line): bool => $line !== ''));
            },
            is_dir(...),
            static function (string $path) use ($mergeBase, $head): bool {
                $before = gate_scope_read($mergeBase, $path);
                $after = gate_scope_read($head, $path);

                return $before === null || $after === null || MutationScope::code($before) !== MutationScope::code($after);
            },
        );
    } catch (RuntimeException $refused) {
        fwrite(STDOUT, "::error::{$refused->getMessage()}\n");
        exit(1);
    }

    foreach ($matrix as $group) {
        echo "::notice::mutation group [{$group['name']}]: {$group['classes']}\n";
        echo "  files: {$group['paths']}\n";
        echo "  tests: {$group['tests']}\n";
    }

    $output = getenv('GITHUB_OUTPUT');

    if (is_string($output) && $output !== '') {
        file_put_contents($output, 'matrix='.json_encode($matrix, JSON_UNESCAPED_SLASHES)."\n", FILE_APPEND);
    }
}
