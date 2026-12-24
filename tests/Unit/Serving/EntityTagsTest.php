<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Unit\Serving;

use App\Serving\EntityTags;
use Illuminate\Http\Request;
use PHPUnit\Framework\TestCase;

/**
 * RFC 9110's weak comparison, as every 304 on the serving path reads it.
 *
 * 🛑 The weak form is the case that mattered: nginx marks a tag weak when it
 * compresses, and the chrome loader compared strongly, so it never answered
 * 304 behind nginx (RM-807, B21-13).
 */
final class EntityTagsTest extends TestCase
{
    private const string TAG = '"abc123"';

    public function test_a_weak_tag_matches_its_strong_form(): void
    {
        $this->assertTrue(EntityTags::matches($this->asking('W/"abc123"'), self::TAG));
    }

    public function test_one_of_several_tags_matches(): void
    {
        $this->assertTrue(EntityTags::matches($this->asking('"old", W/"abc123" , "older"'), self::TAG));
    }

    public function test_a_star_matches_anything(): void
    {
        $this->assertTrue(EntityTags::matches($this->asking(' * '), self::TAG));
    }

    public function test_another_tag_an_empty_header_and_none_do_not_match(): void
    {
        $this->assertFalse(EntityTags::matches($this->asking('"abc124"'), self::TAG));
        $this->assertFalse(EntityTags::matches($this->asking('W/"abc12"'), self::TAG));
        $this->assertFalse(EntityTags::matches($this->asking(''), self::TAG));
        $this->assertFalse(EntityTags::matches(Request::create('/'), self::TAG));
    }

    private function asking(string $ifNoneMatch): Request
    {
        $request = Request::create('/');
        $request->headers->set('If-None-Match', $ifNoneMatch);

        return $request;
    }
}
