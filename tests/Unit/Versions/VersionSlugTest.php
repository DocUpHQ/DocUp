<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Unit\Versions;

use App\Versions\VersionSlug;
use PHPUnit\Framework\TestCase;

/**
 * §8.6.6: a version slug comes from "one stated, deterministic function"
 * with a documented permitted set, collision suffix, maximum length and
 * empty-name rule (Phase 45, RM-115).
 *
 * Until Phase 45 the suffix, the 80-character cap and the empty-name rule
 * had no test. The expected values come from the rules in VersionSlug's own
 * documentation, not from running the code, so a changed rule fails here.
 */
final class VersionSlugTest extends TestCase
{
    public function test_a_ref_is_lowercased_and_everything_outside_the_set_becomes_one_hyphen(): void
    {
        $this->assertSame('feature-new-thing', VersionSlug::normalise('refs/heads/Feature/New Thing!'));
        $this->assertSame('v1.2.3', VersionSlug::normalise('refs/tags/v1.2.3'), 'a dot is in the permitted set');
        $this->assertSame(
            VersionSlug::normalise('release/2.0'),
            VersionSlug::normalise('release//2.0'),
            'runs collapse, so two spellings of one name are one slug',
        );
    }

    /** 🛑 "a documented rule for a name that reduces to the empty string". */
    public function test_a_name_that_reduces_to_nothing_takes_the_documented_fallback(): void
    {
        foreach (['///', '...', '-.-', '!!!'] as $ref) {
            $this->assertSame(VersionSlug::EMPTY_FALLBACK, VersionSlug::normalise($ref), $ref);
        }

        // Two such refs stay distinct: the second takes the suffix rule.
        $this->assertSame(
            VersionSlug::EMPTY_FALLBACK.'-'.substr(hash('sha256', '///'), 0, 6),
            VersionSlug::fromRef('///', [VersionSlug::EMPTY_FALLBACK]),
        );
    }

    /**
     * 🛑 The cap is applied before the uniqueness check. Two refs that
     * differ only past character 80 must not both pass and then collide on
     * insert.
     */
    public function test_a_slug_is_cut_to_the_maximum_before_it_is_checked_for_collision(): void
    {
        $this->assertSame(80, VersionSlug::MAX_LENGTH);

        $first = VersionSlug::fromRef(str_repeat('a', 80).'x');
        $this->assertSame(str_repeat('a', 80), $first);

        $second = VersionSlug::fromRef(str_repeat('a', 80).'y', [$first]);

        $this->assertNotSame($first, $second, '🛑 §8.6.6: two refs collided past the cap');
        $this->assertSame(80, strlen($second), 'the suffixed slug still fits the column');
        $this->assertSame(str_repeat('a', 73).'-'.substr(hash('sha256', str_repeat('a', 80).'y'), 0, 6), $second);
    }

    /**
     * 🛑 The suffix is derived from the full ref name, never from a counter.
     * The same ref must slug the same way on every sync, however the provider
     * orders its refs.
     */
    public function test_the_collision_suffix_comes_from_the_ref_and_not_from_an_order(): void
    {
        $taken = ['release-2.0'];

        $this->assertSame('release-2.0-'.substr(hash('sha256', 'release//2.0'), 0, 6), VersionSlug::fromRef('release//2.0', $taken));
        $this->assertSame(VersionSlug::fromRef('release//2.0', $taken), VersionSlug::fromRef('release//2.0', array_reverse([...$taken, 'other'])));
        $this->assertNotSame(VersionSlug::fromRef('release//2.0', $taken), VersionSlug::fromRef('release/2.0/', $taken));
    }

    public function test_a_reserved_segment_is_suffixed_rather_than_taken(): void
    {
        $this->assertSame('api-'.substr(hash('sha256', 'API'), 0, 6), VersionSlug::fromRef('API'));
    }
}
