<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Unit\Artifacts;

use App\Artifacts\CrossReferences;
use PHPUnit\Framework\TestCase;

/**
 * 🛑 §8.7.16 (RM-542): a cross-reference never fails a publish.
 *
 * The pattern reads bytes. A page that is not UTF-8, which DocUp publishes
 * without chrome, gave a target that was not text, and a 512-byte cut could
 * end inside a character; either way the build row could not be saved, and
 * the whole publish failed.
 */
final class CrossReferencesTest extends TestCase
{
    public function test_a_target_that_is_not_utf8_is_dropped_and_counted(): void
    {
        $references = new CrossReferences;

        $references->scan('html/old.html', "<a href=\"/_/x/api/caf\xE9.html\">x</a>");

        $this->assertTrue($references->isEmpty());
        $this->assertSame(1, $references->dropped());
        $this->assertNotFalse(json_encode($references->toArray()), 'the build row could not be saved');
    }

    public function test_a_long_target_cut_inside_a_character_is_trimmed_to_text(): void
    {
        $references = new CrossReferences;
        // 171 three-byte characters are 513 bytes: the cap ends inside the last.
        $long = str_repeat("\u{4E2D}", 171);

        $references->scan('html/zh.html', '<a href="/_/x/api/'.$long.'">x</a>');

        $this->assertFalse($references->isEmpty());
        $this->assertSame(0, $references->dropped());
        $encoded = json_encode($references->toArray(), JSON_THROW_ON_ERROR);
        $this->assertStringContainsString(str_repeat('\u4e2d', 170), $encoded);
    }
}
