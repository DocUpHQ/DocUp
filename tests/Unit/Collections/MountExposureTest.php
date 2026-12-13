<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Unit\Collections;

use App\Auth\AccessLevel;
use App\Collections\MountExposure;
use PHPUnit\Framework\TestCase;

/**
 * §10.5's vocabulary for a mount's exposure, held to the lattice it extends
 * (C-03).
 *
 * The domain-mount endpoint once carried its own list, and it was wrong in
 * both directions. These tests keep the one list there now equal to §12.3's
 * levels plus `inherit`, which is also what the column's ENUM holds.
 */
final class MountExposureTest extends TestCase
{
    /**
     * 🛑 §12.3's lattice plus `inherit`, and nothing else.
     *
     * A fifth level added to {@see AccessLevel} fails this until the
     * vocabulary, and the ENUM it mirrors, learn it too.
     */
    public function test_the_vocabulary_is_the_lattice_plus_inherit(): void
    {
        $levels = array_map(static fn (AccessLevel $level): string => $level->value, AccessLevel::cases());

        $this->assertSame(['inherit', ...$levels], MountExposure::VALUES);
    }

    /** `private` was the endpoint's word and is no level's; matching is exact, as the ENUM's is. */
    public function test_a_word_outside_it_is_not_known(): void
    {
        foreach (['private', 'Public', '', 'inherit '] as $word) {
            $this->assertFalse(MountExposure::isKnown($word), "[{$word}] would reach the column's ENUM");
        }

        foreach (MountExposure::VALUES as $value) {
            $this->assertTrue(MountExposure::isKnown($value), "[{$value}] is §10.5's");
        }
    }
}
