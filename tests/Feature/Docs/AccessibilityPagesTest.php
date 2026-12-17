<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Docs;

use PHPUnit\Framework\TestCase;

/**
 * §9.5.1: the accessibility statement and report are claims made to public
 * buyers, so what they say in words has to be what their own table says.
 */
final class AccessibilityPagesTest extends TestCase
{
    private const string PAGES = __DIR__.'/../../../docs/operator/docs/';

    /** WCAG 2.2 has 55 criteria at levels A and AA. */
    private const int CRITERIA = 55;

    /** A draft of this report said 9 were partly met when its table said 2. */
    public function test_the_totals_are_the_ones_in_the_table(): void
    {
        $results = $this->results();
        $counts = array_count_values($results);

        $this->assertCount(self::CRITERIA, $results);
        $this->assertStringContainsString(
            'Of the '.self::CRITERIA.' criteria, DocUp supports '.$counts['Supports'].', partially supports '
                .$counts['Partially supports'].', and '.$counts['Not applicable'].' do not apply.',
            $this->page('accessibility-report'),
        );
    }

    /** 🛑 A criterion that is only partly met is named as a gap, and the statement has one line for each. */
    public function test_every_gap_is_admitted_in_both_pages(): void
    {
        $partly = array_keys($this->results(), 'Partially supports', true);
        sort($partly);

        preg_match_all('/^- \*\*(\d\.\d\.\d+) /m', $this->between($this->page('accessibility-report'), '## Known gaps', '## EN 301 549'), $named);
        $gaps = $named[1];
        sort($gaps);

        $this->assertNotSame([], $partly);
        $this->assertSame($partly, $gaps);
        $this->assertSame(
            count($partly),
            preg_match_all('/^- /m', $this->between($this->page('accessibility'), '## How accessible DocUp is', '## How we checked')),
        );
    }

    public function test_both_pages_say_who_to_write_to(): void
    {
        foreach (['accessibility', 'accessibility-report'] as $page) {
            $this->assertStringContainsString('<accessibility@docup.co.uk>', $this->page($page));
        }
    }

    /** @return array<string, string> criterion number => result */
    private function results(): array
    {
        preg_match_all('/^\| (\d\.\d\.\d+) [^|]+\| ([^|]+) \|/m', $this->between($this->page('accessibility-report'), '## Level A', '## Known gaps'), $rows);

        return array_combine($rows[1], $rows[2]);
    }

    private function between(string $text, string $from, string $to): string
    {
        $start = strpos($text, $from);
        $end = strpos($text, $to);

        $this->assertIsInt($start, $from);
        $this->assertIsInt($end, $to);

        return substr($text, $start, $end - $start);
    }

    private function page(string $name): string
    {
        // One line per paragraph, so a sentence is found wherever it wraps.
        return (string) preg_replace('/(?<=[^\n|])\n(?=[^\n|#-])/', ' ', (string) file_get_contents(self::PAGES.$name.'.md'));
    }
}
