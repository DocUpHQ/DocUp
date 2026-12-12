<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Assurance;

use Tests\TestCase;

/**
 * 🛑 Every 🛑 requirement of §8 is named by at least one test, with no
 * exceptions (Phase 45, RM-154 L-05; CLAUDE.md rule 4).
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
 */
final class StopRequirementsNamedTest extends TestCase
{
    private const string LIST = 'tests/Requirements/stop-requirements.txt';

    private const string SPECIFICATION = '_docs/01-CORE-SPECIFICATION.md';

    public function test_every_stop_requirement_is_named_by_a_test(): void
    {
        $requirements = $this->listed();

        $this->assertGreaterThan(100, count($requirements), 'the list is the generated one, not a stub');

        $corpus = $this->corpus();
        $unnamed = array_values(array_filter(
            $requirements,
            static fn (string $number): bool => preg_match(
                '/(?:§|SPEC\s)'.preg_quote($number, '/').'(?!\d)/u',
                $corpus,
            ) !== 1,
        ));

        $this->assertSame([], $unnamed, 'these 🛑 requirements are named by no test: §'.implode(', §', $unnamed));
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
            $this->listed(),
            'tests/Requirements/stop-requirements.txt is stale: regenerate it with tests/Requirements/generate.php',
        );
    }

    /** @return list<string> */
    private function listed(): array
    {
        $lines = file(base_path(self::LIST), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);

        $this->assertIsArray($lines, self::LIST.' must exist');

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
