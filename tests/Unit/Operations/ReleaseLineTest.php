<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Unit\Operations;

use App\Operations\ContractLedger;
use App\Operations\ReleaseLine;
use PHPUnit\Framework\TestCase;

/**
 * §15.3's supported jumps: "any 1.x → 1.y with a stated maximum skip".
 *
 * The skip is the part worth testing, because it is the part that is a decision
 * rather than an implementation. These cases are the boundary of what this
 * project says it has tested, and an operator outside it gets a refusal with
 * the next hop named instead of an upgrade nobody has tried.
 */
final class ReleaseLineTest extends TestCase
{
    public function test_it_parses_a_semver_triple(): void
    {
        $line = ReleaseLine::parse('1.4.2');

        $this->assertSame(1, $line->major);
        $this->assertSame(4, $line->minor);
        $this->assertSame(2, $line->patch);
        $this->assertSame('1.4.2', (string) $line);
        $this->assertSame('1.4', $line->series());
    }

    /** A release candidate upgrades by the same rules as the release. */
    public function test_it_accepts_a_prefix_and_a_prerelease_suffix(): void
    {
        $this->assertSame('1.4.0', (string) ReleaseLine::parse('v1.4.0'));
        $this->assertSame('1.4.0', (string) ReleaseLine::parse('1.4.0-rc.1'));
        $this->assertSame('1.4.0', (string) ReleaseLine::parse('1.4.0+build.7'));
    }

    public function test_it_refuses_what_is_not_a_triple(): void
    {
        foreach (['', '1.4', 'latest', 'main', '1.4.x', 'nightly-2026-12-08'] as $rejected) {
            $this->assertNull(ReleaseLine::tryParse($rejected), $rejected.' is not a release');
        }

        $this->expectException(\InvalidArgumentException::class);

        ReleaseLine::parse('1.4');
    }

    /**
     * 🛑 The stamp is what the tree's RELEASE file says (RM-261): the number
     * in a tagged tree, and null in any other.
     */
    public function test_the_stamp_is_what_the_release_file_says(): void
    {
        $file = sys_get_temp_dir().'/docup-release-'.bin2hex(random_bytes(6));

        try {
            file_put_contents($file, "1.4.0\n");
            $this->assertSame('1.4.0', ReleaseLine::stampIn($file), 'the line ending is not part of the release');

            file_put_contents($file, ReleaseLine::UNRELEASED."\n");
            $this->assertNull(ReleaseLine::stampIn($file), 'between releases the tree is not one');

            file_put_contents($file, " \n");
            $this->assertNull(ReleaseLine::stampIn($file), 'an empty file names nothing');
        } finally {
            unlink($file);
        }

        $this->assertNull(ReleaseLine::stampIn($file), 'a tree with no file is not a release');
    }

    /**
     * 🛑 The value between releases cannot be read as one.
     *
     * Why it is a word and not a `-dev` suffix: {@see ReleaseLine::tryParse()}
     * discards suffixes on purpose, so `1.5.0-dev` would upgrade as `1.5.0`.
     */
    public function test_the_value_between_releases_is_not_a_release(): void
    {
        $this->assertNull(ReleaseLine::tryParse(ReleaseLine::UNRELEASED));
        $this->assertNotNull(ReleaseLine::tryParse('1.5.0-dev'), 'the reason UNRELEASED is not a suffix');
    }

    /**
     * 🛑 The stated maximum skip of §15.3, at its exact boundary.
     *
     * Two minors is supported and three is not. A test that only checked "a
     * big jump is refused" would pass with the limit set anywhere, which is to
     * say it would not be testing the stated number at all.
     */
    public function test_two_minors_is_the_boundary(): void
    {
        $from = ReleaseLine::parse('1.4.0');

        $this->assertTrue(ReleaseLine::parse('1.4.9')->permitsJumpFrom($from), 'a patch upgrade');
        $this->assertTrue(ReleaseLine::parse('1.5.0')->permitsJumpFrom($from), 'one minor');
        $this->assertTrue(ReleaseLine::parse('1.6.0')->permitsJumpFrom($from), 'two minors is the maximum');
        $this->assertFalse(ReleaseLine::parse('1.7.0')->permitsJumpFrom($from), 'three minors is not supported');
        $this->assertFalse(ReleaseLine::parse('1.12.0')->permitsJumpFrom($from), 'nor is eight');
    }

    /**
     * 🛑 The refusal names the next hop, or it is not actionable.
     *
     * An operator on 1.4 told only "unsupported jump" has to go and read the
     * source to find out what IS supported. The sentence says 1.6.
     */
    public function test_the_refusal_names_the_release_to_go_to_first(): void
    {
        $refusal = (string) ReleaseLine::parse('1.9.0')->refusalFrom(ReleaseLine::parse('1.4.0'));

        $this->assertStringContainsString('5 minor versions', $refusal);
        $this->assertStringContainsString('1.6', $refusal, 'the next supported hop is named');
        $this->assertStringContainsString('§8.1.11', $refusal, 'and so is the reason');
    }

    /** A major upgrade is not a jump this rule can bless. */
    public function test_a_major_change_is_not_a_supported_jump(): void
    {
        $refusal = (string) ReleaseLine::parse('2.0.0')->refusalFrom(ReleaseLine::parse('1.9.0'));

        $this->assertStringContainsString('major upgrade', $refusal);
        $this->assertFalse(ReleaseLine::parse('2.0.0')->permitsJumpFrom(ReleaseLine::parse('1.9.0')));
    }

    /**
     * 🛑 Migrations are forward-only (§15.3), so a downgrade is not an upgrade
     * run backwards and must not be reported as merely unsupported.
     */
    public function test_a_downgrade_is_refused_and_says_restore(): void
    {
        $refusal = (string) ReleaseLine::parse('1.4.0')->refusalFrom(ReleaseLine::parse('1.6.0'));

        $this->assertStringContainsString('newer', $refusal);
        $this->assertStringContainsString('restore from backup', $refusal);
    }

    /** Re-running the same release is a no-op, not a refusal. */
    public function test_the_same_release_is_permitted(): void
    {
        $this->assertNull(ReleaseLine::parse('1.4.0')->refusalFrom(ReleaseLine::parse('1.4.0')));
    }

    /**
     * 🛑 The maximum skip and the deprecation window are the SAME number, and
     * this asserts it rather than trusting two constants to stay in step.
     *
     * If the skip were allowed to exceed the window, an operator could jump
     * over the release that stopped writing a column and land on the one that
     * drops it - which is the exact failure expand/contract exists to prevent,
     * reintroduced by a configuration change nobody would read as dangerous.
     */
    public function test_the_skip_cannot_exceed_the_deprecation_window(): void
    {
        $this->assertLessThanOrEqual(
            ContractLedger::DEPRECATION_MINORS,
            ReleaseLine::MAXIMUM_MINOR_SKIP,
            'a jump wider than the deprecation window can cross a whole expand/contract cycle',
        );
    }
}
