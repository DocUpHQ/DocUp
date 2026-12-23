<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Unit\Composition;

use App\Builds\Toolchain\ToolchainPresets;
use App\Composition\ModeBehaviour;
use App\Composition\SinglePass\Composer;
use PHPUnit\Framework\TestCase;

/**
 * 🛑 §8.7.13's matrix, "as a table in the operator documentation and
 * **asserted by tests**".
 *
 * > "The two modes are different products; leaving the difference implicit
 * > is the single largest specification risk in the composition area."
 *
 * So this file asserts three things, and each closes a different way the
 * table could stop meaning anything:
 *
 *  1. every axis §8.7.13 names is present, so a behaviour cannot be
 *     dropped;
 *  2. every axis answers for both modes, so a column cannot be left blank;
 *  3. the committed documentation is byte-identical to what the table
 *     renders, so the two cannot drift.
 */
final class ModeBehaviourTest extends TestCase
{
    /**
     * §8.7.13's eight axes, verbatim and in its order.
     *
     * Hard-coded here on purpose. Reading them from `ModeBehaviour` would
     * make this test assert that the table equals itself.
     */
    private const SPECIFIED_AXES = [
        'navigation_source',
        'search_provenance',
        'not_found_chain',
        'cross_reference',
        'offline_formats',
        'provenance',
        'contributor_build_failure',
        'fragment_cacheability',
    ];

    public function test_every_axis_the_requirement_names_is_present(): void
    {
        $this->assertSame(self::SPECIFIED_AXES, ModeBehaviour::axes());
    }

    public function test_every_axis_answers_for_both_modes(): void
    {
        foreach (ModeBehaviour::table() as $key => $axis) {
            foreach (ModeBehaviour::MODES as $mode) {
                $this->assertArrayHasKey($mode, $axis, $key.' has no '.$mode.' behaviour');
                $this->assertNotSame('', trim($axis[$mode]), $key.'/'.$mode.' is blank');
            }

            $this->assertNotSame(
                $axis['mount'],
                $axis['single_pass'],
                $key.' describes both modes identically, which is the thing §8.7.13 forbids',
            );
        }
    }

    /**
     * 🛑 §8.7.12 defers `overlay` past 1.0, so it is not a mode.
     *
     * "it is a shadow-content vector by construction, including replacement
     * of another team's security notices, for a capability nobody asked
     * for." A row for it here would be the first step back toward shipping
     * it.
     */
    public function test_overlay_is_not_a_mode(): void
    {
        $this->assertSame(['mount', 'single_pass'], ModeBehaviour::MODES);
    }

    /**
     * 🛑 Both columns are live, and `overlay` is not a mode.
     *
     * A documented mode with no behaviour behind it is a column somebody will
     * take for behaviour. So every documented mode is implemented, and a mode
     * nobody has built is not in {@see ModeBehaviour::MODES} at all.
     */
    public function test_every_documented_mode_is_implemented(): void
    {
        foreach (ModeBehaviour::MODES as $mode) {
            $this->assertTrue(
                ModeBehaviour::implementedIn($mode),
                $mode.' is in the matrix, so it must be behaviour rather than intent',
            );
        }

        // §8.7.12 defers `overlay` past 1.0; it is neither a mode nor
        // implemented, and both halves of that have to stay true together.
        $this->assertFalse(ModeBehaviour::implementedIn('overlay'));
    }

    /**
     * 🛑 The committed documentation is what the table renders.
     *
     * One statement with two readers rather than two statements that
     * drift — which is the whole reason the table lives in code and the
     * Markdown is generated.
     */
    public function test_the_documented_table_matches_the_code(): void
    {
        $readme = dirname(__DIR__, 3).'/app/Composition/README.md';

        $this->assertFileExists($readme);

        $contents = (string) file_get_contents($readme);

        /*
         * The whole block, from its header row to the next blank line, as the
         * precedence test below compares its own: row by row as substrings
         * let a stale extra row or a lost separator through (RM-768, B67-5).
         */
        $table = trim(ModeBehaviour::toMarkdown());
        $header = strtok($table, "\n");
        $this->assertIsString($header);

        $start = strpos($contents, $header);
        $this->assertIsInt($start, 'app/Composition/README.md has lost the mode table');

        $end = strpos($contents, "\n\n", $start);
        $block = $end === false ? substr($contents, $start) : substr($contents, $start, $end - $start);

        $this->assertSame(
            $table,
            trim($block),
            'app/Composition/README.md is generated from ModeBehaviour::table(); re-render it',
        );
    }

    /**
     * 🛑 §8.7.12's per-preset precedence, documented and **closed**.
     *
     * §17's Phase 15 asks for "documented per-preset precedence when a
     * repository ships its own". Closed is the part that matters: a preset
     * with no entry is a preset whose `single_pass` behaviour nobody
     * decided, and {@see Composer} refuses what it cannot compose rather
     * than falling back to the other mode's rules.
     */
    public function test_every_preset_has_a_documented_single_pass_precedence(): void
    {
        $presets = ToolchainPresets::names();
        sort($presets, SORT_STRING);

        $documented = array_keys(Composer::precedence());
        sort($documented, SORT_STRING);

        $this->assertSame(
            $presets,
            $documented,
            'every shipped preset needs an entry, and no entry may name a preset that does not exist',
        );
    }

    /**
     * And the committed documentation carries what the code says, exactly:
     * the whole table, from its header to the blank line after it. Searching
     * row by row passed a table that had lost its header, its separator or
     * the first cell of every row, because each was still a substring of the
     * committed one.
     */
    public function test_the_documented_precedence_matches_the_code(): void
    {
        $contents = (string) file_get_contents(dirname(__DIR__, 3).'/app/Composition/README.md');

        $start = strpos($contents, '| Preset | `single_pass` |');
        $this->assertIsInt($start, 'app/Composition/README.md has lost the precedence table');

        $end = strpos($contents, "\n\n", $start);
        $this->assertIsInt($end, 'the precedence table runs to the end of app/Composition/README.md');

        $this->assertSame(
            substr($contents, $start, $end - $start + 1),
            Composer::precedenceMarkdown(),
            'app/Composition/README.md is generated from Composer::precedence(); re-render it',
        );
    }
}
