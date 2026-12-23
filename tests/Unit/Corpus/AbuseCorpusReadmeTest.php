<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Unit\Corpus;

use PHPUnit\Framework\TestCase;

/**
 * The abuse corpus README's category table names every family in the corpus,
 * and only those (§9.4).
 *
 * A contributor reads the table to learn what is guarded. It listed 19 of the
 * corpus's families and went unnoticed (RM-772, B71-3), because nothing
 * compared the two. A family added to `corpus.json` now fails here until the
 * table says what it defends.
 */
final class AbuseCorpusReadmeTest extends TestCase
{
    private const DIRECTORY = __DIR__.'/../../Fixtures/AbuseCorpus';

    public function test_the_category_table_names_every_family_in_the_corpus(): void
    {
        /** @var array{cases: list<array{id: string}>} $corpus */
        $corpus = json_decode((string) file_get_contents(self::DIRECTORY.'/corpus.json'), true, 512, JSON_THROW_ON_ERROR);

        $families = array_values(array_unique(array_map(
            static fn (array $case): string => substr($case['id'], 0, (int) strrpos($case['id'], '-')),
            $corpus['cases'],
        )));
        sort($families);

        $tabled = $this->tabled();
        sort($tabled);

        $this->assertSame($families, $tabled, 'the README\'s category table and the corpus\'s families differ');
    }

    /**
     * The first column of the table under "Categories and what they defend".
     *
     * @return list<string>
     */
    private function tabled(): array
    {
        $readme = (string) file_get_contents(self::DIRECTORY.'/README.md');
        $start = strpos($readme, '## Categories and what they defend');
        $this->assertNotFalse($start, 'the README has its category table');

        $section = substr($readme, $start);
        $next = strpos($section, "\n#", 3);
        $section = $next === false ? $section : substr($section, 0, $next);

        preg_match_all('/^\| `([a-z_]+)` \|/m', $section, $matches);

        return $matches[1];
    }
}
