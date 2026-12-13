<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Support\HeaderValue;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * 🛑 The evidence behind HeaderValue's `@psalm-taint-escape header`: every
 * byte that can end a header line is refused, wherever it sits, and an
 * ordinary value comes back unchanged.
 */
final class HeaderValueTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function splitting(): array
    {
        return [
            'a CR' => ["/_internal/a\rSet-Cookie: x=1"],
            'an LF' => ["/_internal/a\nSet-Cookie: x=1"],
            'a CRLF' => ["/_internal/a\r\nSet-Cookie: x=1"],
            'a NUL' => ["/_internal/a\0b"],
            'a trailing LF' => ["/_internal/a\n"],
            'a leading CR' => ["\r/_internal/a"],
        ];
    }

    #[DataProvider('splitting')]
    public function test_a_value_that_could_split_a_header_is_refused(string $value): void
    {
        $this->expectException(\InvalidArgumentException::class);

        HeaderValue::of($value);
    }

    public function test_an_ordinary_value_comes_back_unchanged(): void
    {
        $this->assertSame('/_internal/0190f0aa/html/a b%20c.html', HeaderValue::of('/_internal/0190f0aa/html/a b%20c.html'));
        $this->assertSame('', HeaderValue::of(''));

    }
}
