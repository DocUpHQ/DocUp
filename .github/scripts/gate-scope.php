<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

/*
|------------------------------------------------------------------------------
| What every quality gate covers, read at one revision (SPEC 9.4, Phase 45 Q-03)
|------------------------------------------------------------------------------
| SPEC 9.4: "a CI check that fails when a threshold decreases". Until Phase 45
| that check compared four numbers. A gate can be weakened without changing
| any number: delete a namespace from the level-9 paths, add an
| `ignoreErrors` entry, exempt a namespace from an architecture preset, drop
| a class from the mutation run, let uncovered mutants out of the score, or
| mark a job `continue-on-error`. Each of those is cheaper than lowering a
| threshold, so each is measured here.
|
| Every measure has a direction:
|
|   floor    a number that must not go down (a level, a minimum score);
|   ceiling  a count of exemptions that must not go up;
|   members  a list that must not lose an entry (paths, classes, presets).
|
| `compare` fails on any measure that moved the wrong way, or that the head
| no longer has. A measure the base does not have yet is new, and passes.
|
| 🛑 This file only READS. It never executes code from either revision, and it
| parses `config/docup.php`'s gates block as literals, so the gates block must
| stay data. A function call there is refused, because a value computed at
| run time is a value this check cannot see.
|
| Usage in CI:  php .github/scripts/gate-scope.php compare <base> <head>
*/

final class GateScope
{
    public const string FLOOR = 'floor';

    public const string CEILING = 'ceiling';

    public const string MEMBERS = 'members';

    /**
     * Every measure, read through two callables so a test can supply files.
     *
     * @param  callable(string): ?string  $read  a file's text, or null when it does not exist
     * @param  callable(string): int  $count  occurrences of a fixed string across app/
     * @return array<string, array{kind: string, value: int|list<string>}>
     *
     * @throws RuntimeException when the gates block holds anything but literals
     */
    public static function manifest(callable $read, callable $count): array
    {
        $measures = [];

        foreach (['phpstan.neon' => 'phpstan', 'phpstan-strict.neon' => 'phpstan-strict'] as $file => $name) {
            $neon = $read($file) ?? '';

            $measures[$name.'.level'] = [self::FLOOR, self::neonScalar($neon, 'level')];
            $measures[$name.'.paths'] = [self::MEMBERS, self::neonList($neon, 'paths')];
            $measures[$name.'.ignoreErrors'] = [self::CEILING, self::neonItems($neon, 'ignoreErrors', topLevelOnly: true)];
            $measures[$name.'.excludePaths'] = [self::CEILING, self::neonItems($neon, 'excludePaths', topLevelOnly: false)];
            $measures[$name.'.includes'] = [self::CEILING, self::neonItems($neon, 'includes', topLevelOnly: true)];
        }

        $gates = self::gates($read('config/docup.php') ?? '');
        $critical = is_array($gates['security_critical'] ?? null) ? $gates['security_critical'] : [];

        foreach (['mutation_min_score', 'corpus_min_cases', 'corpus_min_drivers'] as $key) {
            $measures['gates.'.$key] = [self::FLOOR, is_int($critical[$key] ?? null) ? $critical[$key] : 0];
        }

        $measures['gates.mutation_max_uncovered'] = [self::CEILING, is_int($critical['mutation_max_uncovered'] ?? null) ? $critical['mutation_max_uncovered'] : 0];

        $classes = [];
        $tests = [];

        foreach (is_array($critical['mutation_groups'] ?? null) ? $critical['mutation_groups'] : [] as $group) {
            foreach (is_array($group['classes'] ?? null) ? $group['classes'] : [] as $class) {
                $classes[] = (string) $class;
            }

            foreach (is_array($group['tests'] ?? null) ? $group['tests'] : [] as $test) {
                $tests[] = (string) $test;
            }
        }

        $measures['gates.mutation_classes'] = [self::MEMBERS, $classes];
        $measures['gates.mutation_tests'] = [self::MEMBERS, $tests];
        $measures['gates.mutation_namespaces'] = [self::MEMBERS, array_map(strval(...), is_array($critical['mutation_namespaces'] ?? null) ? $critical['mutation_namespaces'] : [])];

        $presets = $read('tests/Arch/PresetsTest.php') ?? '';
        preg_match_all('/preset\(\)->(\w+)\(/', $presets, $named);
        $measures['arch.presets'] = [self::MEMBERS, $named[1]];
        $measures['arch.ignoring'] = [self::CEILING, self::ignoringEntries($presets)];

        // Exemptions written into the code itself.
        $measures['app.phpstan-ignore'] = [self::CEILING, $count('@phpstan-ignore')];
        $measures['app.pest-mutate-ignore'] = [self::CEILING, $count('@pest-mutate-ignore')];
        $measures['app.psalm-suppress'] = [self::CEILING, $count('@psalm-suppress')];
        $measures['psalm.suppressed'] = [self::CEILING, substr_count($read('psalm.xml') ?? '', 'errorLevel="suppress"')];

        $workflow = self::uncommented($read('.github/workflows/gate.yml') ?? '');
        $mutation = self::job($workflow, 'mutation');

        $measures['workflow.mutation_runs'] = [self::FLOOR, str_contains($mutation, '--mutate') ? 1 : 0];
        $measures['workflow.mutation_diff_scope'] = [self::FLOOR, str_contains($workflow, 'mutation-scope.php') ? 1 : 0];
        $measures['workflow.mutation_uncovered_check'] = [self::FLOOR, str_contains($mutation, 'mutation_max_uncovered') ? 1 : 0];
        $measures['workflow.mutation_narrowing_flags'] = [self::CEILING, preg_match_all('/--(?:covered-only|except|ignore)\b/', $mutation)];
        $measures['workflow.continue_on_error'] = [self::CEILING, preg_match_all('/continue-on-error:\s*true/', $workflow)];

        $out = [];

        foreach ($measures as $name => [$kind, $value]) {
            if (is_array($value)) {
                $value = array_values(array_unique($value));
                sort($value);
            }

            $out[$name] = ['kind' => $kind, 'value' => $value];
        }

        return $out;
    }

    /**
     * What moved the wrong way between two manifests, one line per measure.
     *
     * @param  array<string, array{kind: string, value: int|list<string>}>  $before
     * @param  array<string, array{kind: string, value: int|list<string>}>  $after
     * @return list<string>
     */
    public static function compare(array $before, array $after): array
    {
        $problems = [];

        foreach ($before as $name => $measure) {
            if (! isset($after[$name])) {
                $problems[] = "[{$name}] was removed";

                continue;
            }

            $was = $measure['value'];
            $now = $after[$name]['value'];

            if ($measure['kind'] === self::MEMBERS && is_array($was) && is_array($now)) {
                $lost = array_values(array_diff($was, $now));

                if ($lost !== []) {
                    $problems[] = "[{$name}] lost ".implode(', ', $lost);
                }
            } elseif ($measure['kind'] === self::FLOOR && is_int($was) && is_int($now) && $now < $was) {
                $problems[] = "[{$name}] decreased: {$was} -> {$now}";
            } elseif ($measure['kind'] === self::CEILING && is_int($was) && is_int($now) && $now > $was) {
                $problems[] = "[{$name}] increased: {$was} -> {$now}";
            }
        }

        return $problems;
    }

    /**
     * `config/docup.php`'s gates block, parsed as literals.
     *
     * @return array<array-key, mixed>
     *
     * @throws RuntimeException when there is no gates block, or it holds anything but literals
     */
    public static function gates(string $php): array
    {
        $tokens = array_values(array_filter(
            token_get_all($php),
            static fn (array|string $token): bool => ! is_array($token) || ! in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true),
        ));

        foreach ($tokens as $i => $token) {
            if (is_array($token) && $token[0] === T_CONSTANT_ENCAPSED_STRING && $token[1] === "'gates'"
                && is_array($tokens[$i + 1] ?? null) && $tokens[$i + 1][0] === T_DOUBLE_ARROW
                && ($tokens[$i + 2] ?? null) === '[') {
                $position = $i + 2;
                $gates = self::literal($tokens, $position);

                return is_array($gates) ? $gates : [];
            }
        }

        throw new RuntimeException('config/docup.php has no gates block');
    }

    /**
     * One literal value starting at $position, which moves past it.
     *
     * @param  list<array{int, string, int}|string>  $tokens
     *
     * @throws RuntimeException on anything that is not a literal
     */
    private static function literal(array $tokens, int &$position): mixed
    {
        $token = $tokens[$position] ?? null;

        if ($token === '[') {
            $position++;
            $array = [];

            while (($tokens[$position] ?? null) !== ']') {
                if (! isset($tokens[$position])) {
                    throw new RuntimeException('the gates block is not closed');
                }

                $value = self::literal($tokens, $position);
                $next = $tokens[$position] ?? null;

                if (is_array($next) && $next[0] === T_DOUBLE_ARROW) {
                    $position++;
                    $array[is_int($value) ? $value : (string) (is_scalar($value) ? $value : '')] = self::literal($tokens, $position);
                } else {
                    $array[] = $value;
                }

                if (($tokens[$position] ?? null) === ',') {
                    $position++;
                }
            }

            $position++;

            return $array;
        }

        if ($token === '-' && is_array($tokens[$position + 1] ?? null) && $tokens[$position + 1][0] === T_LNUMBER) {
            $position += 2;

            return -(int) $tokens[$position - 1][1];
        }

        if (is_array($token)) {
            $position++;

            if ($token[0] === T_LNUMBER) {
                return (int) $token[1];
            }

            if ($token[0] === T_CONSTANT_ENCAPSED_STRING && $token[1][0] === "'") {
                return strtr(substr($token[1], 1, -1), ['\\\\' => '\\', "\\'" => "'"]);
            }

            if ($token[0] === T_STRING && in_array(strtolower($token[1]), ['true', 'false', 'null'], true)) {
                return match (strtolower($token[1])) {
                    'true' => true,
                    'false' => false,
                    default => null,
                };
            }

            throw new RuntimeException('the gates block must hold literals only; found '.token_name($token[0]).' '.$token[1]);
        }

        throw new RuntimeException('the gates block must hold literals only; found '.var_export($token, true));
    }

    /**
     * A top-level scalar under `parameters:`, such as `level: 9`.
     */
    private static function neonScalar(string $neon, string $key): int
    {
        return preg_match('/^\s+'.preg_quote($key, '/').':\s*(\d+)\s*$/m', $neon, $match) === 1 ? (int) $match[1] : 0;
    }

    /**
     * The block of lines under `$key:`, ending at the first line indented no deeper.
     *
     * @return list<string>
     */
    private static function neonBlock(string $neon, string $key): array
    {
        $lines = preg_split('/\R/', $neon) ?: [];
        $block = [];
        $indent = null;

        foreach ($lines as $line) {
            if ($indent === null) {
                if (preg_match('/^(\s*)'.preg_quote($key, '/').':\s*$/', $line, $match) === 1) {
                    $indent = strlen($match[1]);
                }

                continue;
            }

            if (trim($line) === '' || str_starts_with(ltrim($line), '#')) {
                continue;
            }

            if (strlen($line) - strlen(ltrim($line)) <= $indent) {
                break;
            }

            $block[] = $line;
        }

        return $block;
    }

    /**
     * The values of a NEON list, such as `paths:`.
     *
     * @return list<string>
     */
    private static function neonList(string $neon, string $key): array
    {
        $values = [];

        foreach (self::neonBlock($neon, $key) as $line) {
            if (preg_match('/^\s*-\s+(\S.*?)\s*$/', $line, $match) === 1) {
                $values[] = trim($match[1], '\'"');
            }
        }

        return $values;
    }

    /**
     * How many items a NEON list holds: at its own first level, or at any depth.
     */
    private static function neonItems(string $neon, string $key, bool $topLevelOnly): int
    {
        $items = array_values(array_filter(self::neonBlock($neon, $key), static fn (string $line): bool => preg_match('/^\s*-(\s|$)/', $line) === 1));

        if (! $topLevelOnly || $items === []) {
            return count($items);
        }

        $depth = min(array_map(static fn (string $line): int => strlen($line) - strlen(ltrim($line)), $items));

        return count(array_filter($items, static fn (string $line): bool => strlen($line) - strlen(ltrim($line)) === $depth));
    }

    /**
     * Every entry inside an `->ignoring([...])` list.
     */
    private static function ignoringEntries(string $php): int
    {
        $tokens = array_values(array_filter(
            token_get_all($php),
            static fn (array|string $token): bool => ! is_array($token) || ! in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true),
        ));
        $entries = 0;

        foreach ($tokens as $i => $token) {
            if (! is_array($token) || $token[0] !== T_STRING || $token[1] !== 'ignoring' || ($tokens[$i + 1] ?? null) !== '(') {
                continue;
            }

            $depth = 0;

            for ($j = $i + 1; isset($tokens[$j]); $j++) {
                $t = $tokens[$j];

                if ($t === '(' || $t === '[') {
                    $depth++;
                } elseif ($t === ')' || $t === ']') {
                    $depth--;

                    if ($depth === 0) {
                        break;
                    }
                } elseif (is_array($t) && in_array($t[0], [T_CONSTANT_ENCAPSED_STRING, T_CLASS], true)) {
                    $entries++;
                }
            }
        }

        return $entries;
    }

    /**
     * A workflow with its comment lines removed, so a word in a comment counts for nothing.
     */
    private static function uncommented(string $yaml): string
    {
        return implode("\n", array_filter(
            preg_split('/\R/', $yaml) ?: [],
            static fn (string $line): bool => ! str_starts_with(ltrim($line), '#'),
        ));
    }

    /**
     * One job's block in a workflow, from its key to the next job's.
     */
    private static function job(string $yaml, string $name): string
    {
        return preg_match('/^  '.preg_quote($name, '/').':\s*$(.*?)(?=^  [A-Za-z0-9_-]+:\s*$|\z)/ms', $yaml, $match) === 1 ? $match[1] : '';
    }
}

/**
 * Runs git with an argument list and returns its exit status and output.
 *
 * No shell is involved, so nothing needs quoting and the same call works on
 * a Linux runner and on a contributor's Windows machine.
 *
 * @param  list<string>  $arguments
 * @return array{int, string}
 */
function gate_scope_git(array $arguments): array
{
    $process = proc_open(['git', ...$arguments], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);

    if (! is_resource($process)) {
        return [1, ''];
    }

    $output = (string) stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return [proc_close($process), $output];
}

/**
 * A file at a git revision, or null when the revision does not have it.
 */
function gate_scope_read(string $revision, string $path): ?string
{
    [$status, $output] = gate_scope_git(['show', $revision.':'.$path]);

    return $status === 0 ? $output : null;
}

/**
 * How often a fixed string occurs across app/ at a git revision.
 */
function gate_scope_count(string $revision, string $needle): int
{
    [, $output] = gate_scope_git(['grep', '-c', '-F', $needle, $revision, '--', 'app']);
    $total = 0;

    foreach (preg_split('/\R/', trim($output)) ?: [] as $line) {
        $total += $line === '' ? 0 : (int) substr($line, (int) strrpos($line, ':') + 1);
    }

    return $total;
}

if (PHP_SAPI === 'cli' && isset($argv) && realpath($argv[0]) === __FILE__) {
    [$command, $base, $head] = [$argv[1] ?? '', $argv[2] ?? '', $argv[3] ?? 'HEAD'];

    if ($command !== 'compare' || $base === '') {
        fwrite(STDERR, "usage: php .github/scripts/gate-scope.php compare <base> <head>\n");
        exit(2);
    }

    $manifests = [];

    foreach (['base' => $base, 'head' => $head] as $label => $revision) {
        try {
            $manifests[$label] = GateScope::manifest(
                static fn (string $path): ?string => gate_scope_read($revision, $path),
                static fn (string $needle): int => gate_scope_count($revision, $needle),
            );
        } catch (RuntimeException $unreadable) {
            echo "::error::the {$label} revision ({$revision}) could not be read: {$unreadable->getMessage()}\n";
            exit(1);
        }
    }

    foreach ($manifests['head'] as $name => $measure) {
        $was = $manifests['base'][$name]['value'] ?? 'new';
        $show = static fn (mixed $value): string => is_array($value) ? count($value).' entries' : (string) json_encode($value);
        printf("%-42s %-8s %12s -> %s\n", $name, $measure['kind'], $show($was), $show($measure['value']));
    }

    $problems = GateScope::compare($manifests['base'], $manifests['head']);

    foreach ($problems as $problem) {
        echo "::error::a gate narrowed (SPEC 9.4): {$problem}\n";
    }

    exit($problems === [] ? 0 : 1);
}
