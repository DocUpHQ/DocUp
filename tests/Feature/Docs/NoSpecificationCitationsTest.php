<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Docs;

use App\Docs\DogfoodPlan;
use App\Docs\GeneratedBlocks;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * 🛑 No page of the manual cites the specification (RM-349).
 *
 * The specification is a construction document, and it is not published: the
 * repository excludes `_docs/`. A manual page that says "(§8.17.3)" or "SPEC
 * 8.22.1" sends an operator to a document they cannot open, and a sentence
 * that leans on one ("§4.2 excludes it") does not say what it means. Code and
 * tests cite the specification freely, because a maintainer reads them beside
 * it. The manual is read without it.
 *
 * The walk covers every page the manual is built from, generated blocks
 * included. The registries those blocks are rendered from carry citations of
 * their own, and `GeneratedBlocks::withoutCitations()` strips only the
 * bracketed kind, so a citation woven into a registry's sentence reaches the
 * page and fails here.
 */
final class NoSpecificationCitationsTest extends TestCase
{
    /** A section sign, or `SPEC`, followed by a section number. */
    private const string CITATION = '/§\s*\d|\bSPEC\s+\d/u';

    #[Test]
    public function no_manual_page_cites_the_specification(): void
    {
        $citing = [];

        foreach ([...DogfoodPlan::sourcePages(), 'docs/index.md'] as $page) {
            $text = (string) file_get_contents(base_path($page));

            // An HTML comment is not rendered, so a maintainer's note in one may
            // cite. Its newlines are kept, so the line numbers reported still
            // match the file.
            $text = (string) preg_replace_callback(
                '/<!--.*?-->/s',
                static fn (array $comment): string => str_repeat("\n", substr_count($comment[0], "\n")),
                $text,
            );

            foreach (explode("\n", $text) as $index => $line) {
                if (preg_match(self::CITATION, $line) === 1) {
                    $citing[] = $page.':'.($index + 1).': '.trim($line);
                }
            }
        }

        $this->assertSame([], $citing, "these lines cite the unpublished specification:\n".implode("\n", $citing));
    }

    #[Test]
    public function a_planted_citation_is_caught_and_ordinary_text_is_not(): void
    {
        foreach (['an ordering §8.9.6 calls the whole defence', '(§ 4.2)', 'see SPEC 8.22.1'] as $citation) {
            $this->assertSame(1, preg_match(self::CITATION, $citation), "not caught: {$citation}");
        }

        foreach (['section 4 of the licence', 'the SPECIFICATION file', 'a spec 2 file'] as $text) {
            $this->assertSame(0, preg_match(self::CITATION, $text), "caught, and harmless: {$text}");
        }
    }

    #[Test]
    public function a_generated_block_loses_its_bracketed_citations(): void
    {
        $this->assertSame(
            'Retention is bounded.',
            GeneratedBlocks::withoutCitations('Retention is bounded (§8.22.4).'),
        );

        $this->assertSame(
            'Two rules apply.',
            GeneratedBlocks::withoutCitations('Two rules apply (§8.17.3, §8.17.4).'),
        );

        $this->assertSame(
            'See the audit log.',
            GeneratedBlocks::withoutCitations('See the audit log (SPEC 8.22.1).'),
        );
    }
}
