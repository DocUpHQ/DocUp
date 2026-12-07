<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Support\Changes;
use PHPUnit\Framework\TestCase;

/**
 * The typed reader a PATCH handler's change map goes through (§8.6.8, §8.6.9).
 *
 * 🛑 These assertions are the reason the class exists. `(bool) 'false'` is
 * `true` and `(string) ['a']` is `'Array'`, and both of those casts compile,
 * run and write a column. Each test below is one of those casts, written as
 * the value a caller would have stored without this reader.
 */
final class ChangesTest extends TestCase
{
    public function test_an_absent_key_keeps_the_stored_value(): void
    {
        $this->assertSame('keep', Changes::string([], 'label', 'keep'));
        $this->assertSame(7, Changes::int([], 'position', 7));
        $this->assertTrue(Changes::bool([], 'enabled', true));
        $this->assertSame('keep', Changes::nullableString([], 'pr_label', 'keep'));
        $this->assertSame(['a'], Changes::stringList([], 'path_globs', ['a']));
    }

    public function test_a_present_value_of_the_right_type_is_taken(): void
    {
        $this->assertSame('new', Changes::string(['label' => 'new'], 'label', 'old'));
        $this->assertSame(3, Changes::int(['position' => 3], 'position', 7));
        $this->assertFalse(Changes::bool(['enabled' => false], 'enabled', true));
        $this->assertSame(['x', 'y'], Changes::stringList(['g' => ['x', 'y']], 'g', null));
    }

    /**
     * 🛑 The cast this class replaces. `(bool) 'false'` is `true`, so a client
     * that spells a disable the way JSON spells it in a form body would have
     * enabled the rule instead.
     */
    public function test_the_six_forms_a_boolean_arrives_in_are_all_read_correctly(): void
    {
        foreach ([true, 1, '1', 'true', 'on', 'yes'] as $truthy) {
            $this->assertTrue(
                Changes::bool(['enabled' => $truthy], 'enabled', false),
                'truthy form: '.var_export($truthy, true),
            );
        }

        foreach ([false, 0, '0', 'false', 'off', 'no'] as $falsy) {
            $this->assertFalse(
                Changes::bool(['enabled' => $falsy], 'enabled', true),
                'falsy form: '.var_export($falsy, true),
            );
        }
    }

    /**
     * A numeric string is what a form body carries, and refusing it would make
     * the documented request bodies behave differently by content type.
     */
    public function test_an_integer_sent_as_a_string_is_still_an_integer(): void
    {
        $this->assertSame(12, Changes::int(['position' => '12'], 'position', 1));
        $this->assertSame(-3, Changes::int(['position' => '-3'], 'position', 1));
        $this->assertSame(1, Changes::int(['position' => '1.5'], 'position', 1));
        $this->assertSame(1, Changes::int(['position' => '12x'], 'position', 1));
    }

    /**
     * 🛑 `null` clears a nullable column and a missing key keeps it. Collapsing
     * the two would make every PATCH that omits `ref_pattern` erase the filter
     * the rule was matching on.
     */
    public function test_clearing_a_nullable_field_is_distinct_from_omitting_it(): void
    {
        $this->assertNull(Changes::nullableString(['ref_pattern' => null], 'ref_pattern', 'v*'));
        $this->assertSame('v*', Changes::nullableString([], 'ref_pattern', 'v*'));
        $this->assertNull(Changes::stringList(['path_globs' => null], 'path_globs', ['docs/**']));
        $this->assertSame(['docs/**'], Changes::stringList([], 'path_globs', ['docs/**']));
    }

    /**
     * 🛑 A wrong type leaves the row alone rather than writing `'Array'` into
     * it. The endpoint answers with the stored row, so the change visibly did
     * not apply — which is what makes validator/reader drift findable.
     */
    public function test_a_value_of_the_wrong_type_leaves_the_stored_one_alone(): void
    {
        $this->assertSame('old', Changes::string(['label' => ['a']], 'label', 'old'));
        $this->assertSame('old', Changes::string(['label' => 42], 'label', 'old'));
        $this->assertSame(7, Changes::int(['position' => ['9']], 'position', 7));
        $this->assertTrue(Changes::bool(['enabled' => 'maybe'], 'enabled', true));
        $this->assertSame('old', Changes::nullableString(['pr_label' => ['a']], 'pr_label', 'old'));
        $this->assertSame(['keep'], Changes::stringList(['g' => 'not-a-list'], 'g', ['keep']));
    }

    /**
     * 🛑 One non-string member discards the whole list. Dropping just that
     * member would leave a path-glob filter shorter than the operator wrote,
     * and a shorter glob list matches more commits, not fewer.
     */
    public function test_a_list_with_one_bad_member_is_discarded_whole(): void
    {
        $this->assertSame(
            ['docs/**'],
            Changes::stringList(['g' => ['docs/**', ['nested']]], 'g', ['docs/**']),
        );

        $this->assertSame(
            ['docs/**'],
            Changes::stringList(['g' => ['src/**', 99]], 'g', ['docs/**']),
        );
    }

    /**
     * A list arrives from `json_decode` with integer keys, and a column cast
     * to `array` round-trips it as an object if the keys are not a list.
     */
    public function test_a_list_comes_back_reindexed(): void
    {
        $this->assertSame(
            ['a', 'b'],
            Changes::stringList(['g' => [3 => 'a', 9 => 'b']], 'g', null),
        );
    }
}
