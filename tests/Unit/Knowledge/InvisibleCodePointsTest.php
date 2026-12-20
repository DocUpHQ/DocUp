<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Unit\Knowledge;

use App\Knowledge\InvisibleCodePoints;
use App\Knowledge\RemovedCodePoints;
use PHPUnit\Framework\TestCase;

/**
 * 🛑 §8.24.9: "Invisible code points with no use in documentation prose MUST
 * be removed from knowledge and search text before any agent or reader sees
 * them … A page that lost a tag character, a bidirectional control or a
 * variation-selector run MUST be flagged."
 *
 * Each case pins both counts exactly, because the flag is what an
 * administrator acts on: a removal that stopped counting would hide an attack,
 * and a zero-width space that started flagging would bury it in false alarms.
 */
final class InvisibleCodePointsTest extends TestCase
{
    public function test_tag_characters_are_removed_and_flagged(): void
    {
        // "Hi" spelled in tag characters: what ASCII smuggling looks like.
        [$text, $tally] = $this->clean("Read me\u{E0001}\u{E0048}\u{E0069}\u{E007F} please");

        $this->assertSame('Read me please', $text);
        $this->assertSame(4, $tally->removed);
        $this->assertSame(4, $tally->flagged);
        $this->assertTrue($tally->isFlagged());
    }

    public function test_bidirectional_overrides_and_isolates_are_removed_and_flagged(): void
    {
        [$text, $tally] = $this->clean("a\u{202A}b\u{202B}c\u{202C}d\u{202D}e\u{202E}f\u{2066}g\u{2067}h\u{2068}i\u{2069}j");

        $this->assertSame('abcdefghij', $text);
        $this->assertSame(9, $tally->removed);
        $this->assertSame(9, $tally->flagged);
    }

    public function test_a_run_of_variation_selectors_is_removed_and_flagged(): void
    {
        // One selector per hidden byte, after a visible character.
        [$text, $tally] = $this->clean("ok\u{FE01}\u{FE02}\u{E0100}\u{E0120} done");

        $this->assertSame('ok done', $text);
        $this->assertSame(4, $tally->removed);
        $this->assertSame(4, $tally->flagged);
    }

    public function test_a_single_variation_selector_is_kept(): void
    {
        // An emoji's presentation selector and an ideographic variation sequence.
        $input = "Love \u{2764}\u{FE0F} and \u{845B}\u{E0100}";
        [$text, $tally] = $this->clean($input);

        $this->assertSame($input, $text);
        $this->assertSame(0, $tally->removed);
        $this->assertSame(0, $tally->flagged);
    }

    public function test_joiners_scripts_need_are_kept(): void
    {
        // Persian's ZWNJ, an emoji ZWJ sequence, and the bidirectional marks.
        $input = "\u{0645}\u{06CC}\u{200C}\u{062E}\u{0648}\u{0627}\u{0647}\u{0645} \u{1F469}\u{200D}\u{1F4BB} a\u{200E}b\u{200F}c\u{061C}";
        [$text, $tally] = $this->clean($input);

        $this->assertSame($input, $text);
        $this->assertSame(0, $tally->removed);
    }

    public function test_zero_width_characters_are_removed_without_the_flag(): void
    {
        [$text, $tally] = $this->clean("word\u{2060}joiner\u{2061}\u{2062}\u{2063}\u{2064} \u{FEFF}bom");

        $this->assertSame('wordjoiner bom', $text);
        $this->assertSame(6, $tally->removed);
        $this->assertSame(0, $tally->flagged);
        $this->assertFalse($tally->isFlagged());
    }

    public function test_a_zero_width_space_is_counted_but_left_for_each_rendering(): void
    {
        // Thai marks word breaks with it; the renderings decide what replaces it.
        $input = "\u{0E2A}\u{0E27}\u{0E31}\u{0E2A}\u{200B}\u{0E14}\u{0E35}";
        [$text, $tally] = $this->clean($input);

        $this->assertSame($input, $text);
        $this->assertSame(1, $tally->removed);
        $this->assertSame(0, $tally->flagged);
        $this->assertSame("\u{0E2A}\u{0E27}\u{0E31}\u{0E2A} \u{0E14}\u{0E35}", InvisibleCodePoints::forSearch($input));
    }

    public function test_ascii_passes_untouched_and_uncounted(): void
    {
        [$text, $tally] = $this->clean("def f():\n    return 1\t# fine");

        $this->assertSame("def f():\n    return 1\t# fine", $text);
        $this->assertSame(0, $tally->removed);
    }

    public function test_invalid_utf8_is_scrubbed_rather_than_passed_unchecked(): void
    {
        [$text, $tally] = $this->clean("bad \xC3\x28 then \u{E0041}");

        $this->assertTrue(mb_check_encoding($text, 'UTF-8'));
        $this->assertStringNotContainsString("\u{E0041}", $text);
        $this->assertSame(1, $tally->flagged);
    }

    public function test_a_tally_accumulates_across_calls(): void
    {
        $tally = new RemovedCodePoints;

        InvisibleCodePoints::clean("\u{E0041}", $tally);
        InvisibleCodePoints::clean("\u{2060}", $tally);

        $other = new RemovedCodePoints;
        InvisibleCodePoints::clean("\u{202E}", $other);
        $tally->add($other);

        $this->assertSame(3, $tally->removed);
        $this->assertSame(2, $tally->flagged);
    }

    /** @return array{0: string, 1: RemovedCodePoints} */
    private function clean(string $text): array
    {
        $tally = new RemovedCodePoints;

        return [InvisibleCodePoints::clean($text, $tally), $tally];
    }
}
