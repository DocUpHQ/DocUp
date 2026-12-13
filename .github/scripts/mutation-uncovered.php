<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

use PhpParser\Error;
use PhpParser\Node;
use PhpParser\Node\Stmt\ClassConst;
use PhpParser\Node\Stmt\Const_;
use PhpParser\Node\Stmt\EnumCase;
use PhpParser\Node\Stmt\Property;
use PhpParser\NodeFinder;
use PhpParser\Parser;
use PhpParser\ParserFactory;

/*
|------------------------------------------------------------------------------
| The uncovered mutants that count against the mutation gate (SPEC 9.4)
|------------------------------------------------------------------------------
| `mutation_max_uncovered` bounds the mutants that went unrun because no test
| reaches their line. Pest decides "reaches" from line coverage, and no
| coverage driver records the line of a class constant, an enum case or a
| property's default: PHP evaluates those initialisers without executing an
| opcode on their line. A mutant there is reported UNCOVERED whatever the
| tests do. `SearchRanking::DEFAULT_IGNORE` has a test that pins it, and its
| four mutants are still reported. A rule that counted them could never
| pass on a class that declares a constant.
|
| So this counts only the mutants on lines a test can reach, and lists the
| others. They still count against the score: Pest scores them as not
| killed, so the score errs low, never high.
|
| 🛑 A file that cannot be read or parsed has no declaration lines here, so
| every mutant in it counts. An error in this script makes the gate
| stricter, never looser.
|
| Usage in CI:  php .github/scripts/mutation-uncovered.php <log> <allowed>
*/

final class UncoveredMutants
{
    /**
     * The UNCOVERED mutants in a Pest mutation log, split by whether a test could reach their line.
     *
     * Each mutant appears once, however many times the log prints it.
     *
     * @param  string  $log  the output of `pest --mutate`
     * @param  callable(string): ?string  $source  a reported path's source, or null when it cannot be read
     * @return array{reachable: list<string>, declarations: list<string>} each mutant as `path:line Mutator`
     */
    public static function split(string $log, callable $source): array
    {
        $parser = (new ParserFactory)->createForHostVersion();
        $finder = new NodeFinder;
        $declarations = [];
        $seen = [];
        $split = ['reachable' => [], 'declarations' => []];

        preg_match_all('/^\s*UNCOVERED\s+(\S+\.php)\s+>\s+Line (\d+): (\S+) - ID: (\w+)/m', $log, $matches, PREG_SET_ORDER);

        foreach ($matches as [, $path, $line, $mutator, $id]) {
            if (isset($seen[$id])) {
                continue;
            }

            $seen[$id] = true;
            $declarations[$path] ??= self::declarationLines($parser, $finder, $source($path));
            $where = isset($declarations[$path][(int) $line]) ? 'declarations' : 'reachable';
            $split[$where][] = "{$path}:{$line} {$mutator}";
        }

        return $split;
    }

    /**
     * The lines of a source's constants, enum cases and property defaults, parsed here.
     *
     * The mutation score (mutation-score.php) leaves these lines out of what
     * it scores, for the reason this file's header gives (SPEC 9.4, as
     * amended by RM-28).
     *
     * @param  ?string  $source  a file's source, or null when it cannot be read
     * @return array<int, true> none when the source is null or does not parse
     */
    public static function declarationLinesOf(?string $source): array
    {
        return self::declarationLines((new ParserFactory)->createForHostVersion(), new NodeFinder, $source);
    }

    /**
     * The lines of a file's constants, enum cases and property defaults: the lines no coverage driver records.
     *
     * A property's own line is not one of them, only its default's: a
     * property hook's body is code a test runs.
     *
     * @return array<int, true>
     */
    private static function declarationLines(Parser $parser, NodeFinder $finder, ?string $source): array
    {
        if ($source === null) {
            return [];
        }

        try {
            $statements = $parser->parse($source) ?? [];
        } catch (Error) {
            return [];
        }

        $nodes = [];

        foreach ($finder->find($statements, static fn (Node $node): bool => $node instanceof ClassConst || $node instanceof Const_ || $node instanceof EnumCase || $node instanceof Property) as $node) {
            if ($node instanceof Property) {
                foreach ($node->props as $property) {
                    if ($property->default !== null) {
                        $nodes[] = $property->default;
                    }
                }

                continue;
            }

            $nodes[] = $node;
        }

        $lines = [];

        foreach ($nodes as $node) {
            foreach (range($node->getStartLine(), $node->getEndLine()) as $line) {
                $lines[$line] = true;
            }
        }

        return $lines;
    }
}

if (PHP_SAPI === 'cli' && isset($argv) && realpath($argv[0]) === __FILE__) {
    require_once 'vendor/autoload.php';

    [$log, $allowed] = [$argv[1] ?? '', $argv[2] ?? ''];

    if (! is_file($log) || filesize($log) === 0 || preg_match('/^\d+$/', $allowed) !== 1) {
        fwrite(STDOUT, "::error::usage: mutation-uncovered.php <non-empty log> <allowed count>\n");
        exit(1);
    }

    $split = UncoveredMutants::split(
        (string) file_get_contents($log),
        static fn (string $path): ?string => is_file($path) ? (string) file_get_contents($path) : null,
    );

    foreach ($split['declarations'] as $mutant) {
        echo "::notice::uncovered mutant on a declaration no coverage driver records, scored as not killed: {$mutant}\n";
    }

    echo 'uncovered mutants on lines a test can reach: '.count($split['reachable']).", allowed: {$allowed}\n";

    if (count($split['reachable']) > (int) $allowed) {
        foreach ($split['reachable'] as $mutant) {
            echo "::error::uncovered mutant: {$mutant}\n";
        }

        exit(1);
    }
}
