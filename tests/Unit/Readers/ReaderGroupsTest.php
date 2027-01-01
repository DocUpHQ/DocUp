<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Unit\Readers;

use App\Readers\ReaderGroups;
use PHPUnit\Framework\TestCase;

/**
 * 🛑 RM-817, §12.3: a reader group counts for the organisation it was
 * written for and no other, and a bare name (stored before the change)
 * counts for none.
 */
final class ReaderGroupsTest extends TestCase
{
    private const string A = "\x01\x96\x00\x00\x00\x00\x70\x00\x80\x00\x00\x00\x00\x00\x00\x0a";

    private const string B = "\x01\x96\x00\x00\x00\x00\x70\x00\x80\x00\x00\x00\x00\x00\x00\x0b";

    public function test_a_group_holds_for_its_own_organisation_only(): void
    {
        $stored = (string) json_encode([ReaderGroups::qualify(self::A, 'engineers')]);

        $this->assertTrue(ReaderGroups::holdsFor($stored, self::A));
        $this->assertFalse(ReaderGroups::holdsFor($stored, self::B));
        $this->assertSame(['engineers'], ReaderGroups::namesFor($stored, self::A));
        $this->assertSame([], ReaderGroups::namesFor($stored, self::B));
    }

    public function test_a_bare_name_holds_for_nobody(): void
    {
        $this->assertFalse(ReaderGroups::holdsFor('["engineers"]', self::A));
        $this->assertFalse(ReaderGroups::holdsFor(null, self::A));
        $this->assertFalse(ReaderGroups::holdsFor('not json', self::A));
        $this->assertFalse(ReaderGroups::holdsFor((string) json_encode([bin2hex(self::A).':']), self::A), 'a prefix with no name is no group');
    }

    public function test_an_old_list_is_qualified_with_its_bindings_organisation_once(): void
    {
        $once = ReaderGroups::requalify('["writers", "engineers"]', self::A);

        $this->assertSame((string) json_encode([ReaderGroups::qualify(self::A, 'engineers'), ReaderGroups::qualify(self::A, 'writers')]), $once);
        $this->assertSame($once, ReaderGroups::requalify($once, self::B), 'an already-qualified group keeps its organisation');
        $this->assertSame('[]', ReaderGroups::requalify(null, self::A));
    }
}
