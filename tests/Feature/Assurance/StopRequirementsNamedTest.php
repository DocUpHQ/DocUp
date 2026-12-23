<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Assurance;

use Tests\TestCase;

/**
 * 🛑 Every 🛑 requirement of §8 is named by at least one test, with no
 * exceptions (RM-154 L-05; CLAUDE.md rule 4).
 *
 * The review found requirements marked 🛑 that no test named, which is how a
 * guard can be deleted with CI green. The list is
 * `tests/Requirements/stop-requirements.txt`, generated from the specification
 * by `tests/Requirements/generate.php`: numbers only, because the
 * specification itself is not in the repository (§17, Phase 46's Q-01 is the
 * maintainer's decision about that).
 *
 * A requirement is named when a test file cites it as `§8.x.y` or
 * `SPEC 8.x.y`. The list and this file are excluded from the search, so a
 * number cannot name itself.
 *
 * Where the specification is present — a maintainer's checkout — the list is
 * also compared with it, so a requirement newly marked 🛑 cannot be left off
 * the list. In CI, where it is absent, the committed list is the authority.
 *
 * 🛑 **A phase not yet built owes no named tests yet.** §17 now grows ahead
 * of the code (P49 and P50 were planned on 2026-12-20, after every earlier
 * phase had shipped), and a 🛑 requirement of a phase nobody has started is
 * not "a guard deleted with CI green": it is a guard not yet written. So a
 * requirement whose every owner (`tests/Requirements/owners.txt`) is listed
 * in `tests/Requirements/unbuilt-phases.txt` is skipped, and the phase's
 * line is deleted in the commit that completes it. A requirement that any
 * built phase also owns is never skipped, and a listed phase that owns no
 * requirement fails the run, so the file cannot hold a made-up line.
 */
final class StopRequirementsNamedTest extends TestCase
{
    private const string LIST = 'tests/Requirements/stop-requirements.txt';

    private const string SPECIFICATION = '_docs/01-CORE-SPECIFICATION.md';

    private const string OWNERS = 'tests/Requirements/owners.txt';

    private const string UNBUILT = 'tests/Requirements/unbuilt-phases.txt';

    public function test_every_stop_requirement_is_named_by_a_test(): void
    {
        $requirements = $this->listed(self::LIST);

        $this->assertGreaterThan(100, count($requirements), 'the list is the generated one, not a stub');

        $owed = array_values(array_diff($requirements, self::notYetOwed($this->owners(), $this->listed(self::UNBUILT))));

        $corpus = $this->corpus();
        $unnamed = array_values(array_filter(
            $owed,
            static fn (string $number): bool => preg_match(
                '/(?:§|SPEC\s)'.preg_quote($number, '/').'(?!\d)/u',
                $corpus,
            ) !== 1,
        ));

        $this->assertSame([], $unnamed, 'these 🛑 requirements are named by no test: §'.implode(', §', $unnamed));
    }

    /**
     * The generator reads the mark on continuation lines too: an indented
     * amendment bullet or a quoted condition belongs to the numbered item
     * above it, until the next item or heading (RM-761, B48-2).
     */
    public function test_the_generator_reads_the_mark_on_a_continuation_line(): void
    {
        $fixture = implode("\n", [
            '# Spec',
            '## 8. Requirements',
            '### 8.1 One',
            '1. 🛑 On its own line.',
            '2. Plain, with an amendment:',
            '   - 🛑 **AMENDED:** on an indented bullet.',
            '3. Plain, with a quoted condition:',
            '   > 🛑 on a quoted line.',
            '4. Plain and unmarked.',
            '### 8.2 Two',
            '1. Plain.',
            'A paragraph under the list with no mark.',
            '#### A sub-heading ends the item',
            '🛑 so this mark belongs to no item.',
            '## 9. Next',
            '1. 🛑 Outside §8.',
        ])."\n";

        $path = tempnam(sys_get_temp_dir(), 'spec');
        $this->assertIsString($path);
        file_put_contents($path, $fixture);

        try {
            $generated = shell_exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg(base_path('tests/Requirements/generate.php')).' '.escapeshellarg($path));
        } finally {
            unlink($path);
        }

        $this->assertIsString($generated);
        $this->assertSame(['8.1.1', '8.1.2', '8.1.3'], array_values(array_filter(explode("\n", trim($generated)))));
    }

    public function test_every_unbuilt_phase_owns_a_requirement(): void
    {
        $owning = array_unique(array_merge(...array_values($this->owners())));

        foreach ($this->listed(self::UNBUILT) as $phase) {
            $this->assertMatchesRegularExpression('/^P\d{2}[a-z]?$/', $phase, self::UNBUILT.' holds phase labels only');
            $this->assertContains($phase, $owning, "{$phase} owns no requirement: delete its line from ".self::UNBUILT);
        }
    }

    public function test_only_a_requirement_every_owner_of_which_is_unbuilt_is_skipped(): void
    {
        $owners = [
            '8.23.1' => ['P49'],
            '8.24.2' => ['P50'],
            '8.4.5' => ['P09', 'P12', 'P49'],
            '8.11.7' => [],
        ];

        // §8.4.5 is shared with built phases, and an unowned requirement is
        // RequirementOwnershipTest's business: neither may be skipped.
        $this->assertSame(['8.23.1'], self::notYetOwed($owners, ['P49']));
        $this->assertSame(['8.23.1', '8.24.2'], self::notYetOwed($owners, ['P49', 'P50']));
        $this->assertSame([], self::notYetOwed($owners, []));
    }

    public function test_the_list_matches_the_specification_where_it_is_present(): void
    {
        $specification = base_path(self::SPECIFICATION);

        if (! is_file($specification)) {
            /*
             * Not a skip: the repository does not carry the specification, so
             * there is nothing to compare, and the committed list is what the
             * test above enforces. Counted as an assertion so the run says so.
             */
            $this->assertFileDoesNotExist($specification);

            return;
        }

        $generated = shell_exec(
            escapeshellarg(PHP_BINARY).' '.escapeshellarg(base_path('tests/Requirements/generate.php')).' '.escapeshellarg($specification),
        );

        $this->assertIsString($generated);
        $this->assertSame(
            array_values(array_filter(explode("\n", trim($generated)))),
            $this->listed(self::LIST),
            'tests/Requirements/stop-requirements.txt is stale: regenerate it with tests/Requirements/generate.php',
        );
    }

    /**
     * The requirements owned only by phases not yet built.
     *
     * @param  array<string, list<string>>  $owners
     * @param  list<string>  $unbuilt
     * @return list<string>
     */
    private static function notYetOwed(array $owners, array $unbuilt): array
    {
        return array_keys(array_filter(
            $owners,
            static fn (array $phases): bool => $phases !== [] && array_diff($phases, $unbuilt) === [],
        ));
    }

    /**
     * `owners.txt` as requirement => the phases that name it.
     *
     * @return array<string, list<string>>
     */
    private function owners(): array
    {
        $owners = [];

        foreach ($this->listed(self::OWNERS) as $line) {
            [$number, $phases] = array_map('trim', explode(':', $line, 2) + [1 => '']);
            $owners[$number] = $phases === '-' ? [] : array_map('trim', explode(',', $phases));
        }

        $this->assertNotSame([], $owners, self::OWNERS.' must list the requirements');

        return $owners;
    }

    /** @return list<string> */
    private function listed(string $list = self::LIST): array
    {
        $lines = file(base_path($list), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);

        $this->assertIsArray($lines, $list.' must exist');

        return array_values(array_filter(
            array_map(static fn (string $line): string => trim($line), $lines),
            static fn (string $line): bool => $line !== '' && ! str_starts_with($line, '#'),
        ));
    }

    /** Every test source but the list, its generator and this file. */
    private function corpus(): string
    {
        $corpus = '';
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(base_path('tests'), \FilesystemIterator::SKIP_DOTS));

        foreach ($files as $file) {
            if (! $file instanceof \SplFileInfo || ! in_array($file->getExtension(), ['php', 'mjs', 'js', 'sh'], true)) {
                continue;
            }

            $path = str_replace('\\', '/', $file->getPathname());

            if (str_contains($path, '/tests/Requirements/') || $file->getRealPath() === realpath(__FILE__)) {
                continue;
            }

            $corpus .= (string) file_get_contents($file->getPathname())."\n";
        }

        return $corpus;
    }
}
