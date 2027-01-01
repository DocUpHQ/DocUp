<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Support\Alphabet;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * 🛑 The rebuild that stops Psalm following a stranger's text without an
 * escape annotation (RM-842): a value made only of the alphabet comes back
 * equal, and one character outside it refuses the whole value.
 */
final class AlphabetTest extends TestCase
{
    public function test_a_value_made_of_the_alphabet_comes_back_equal(): void
    {
        $this->assertSame('docs.example.test', Alphabet::only('docs.example.test', Alphabet::HOST));
        $this->assertSame("/a/b?c=d&e=%20f~!$'()*+,;=:@", Alphabet::only("/a/b?c=d&e=%20f~!$'()*+,;=:@", Alphabet::URL));
        $this->assertSame('http://[::1]:8080/cb', Alphabet::only('http://[::1]:8080/cb', Alphabet::URI));
    }

    /** @return array<string, array{string, string}> */
    public static function refused(): array
    {
        return [
            'empty' => ['', Alphabet::URL],
            'an upper-case host' => ['Docs.example.test', Alphabet::HOST],
            'a slash in a host' => ['docs.example.test/', Alphabet::HOST],
            'a CR' => ["/a\rb", Alphabet::URL],
            'an LF' => ["/a\nb", Alphabet::URL],
            'a NUL' => ["/a\0b", Alphabet::URL],
            'a space' => ['/a b', Alphabet::URL],
            'a quote' => ['/a"b', Alphabet::URL],
            'an angle bracket' => ['/a<b', Alphabet::URL],
            'a backslash' => ['/a\\b', Alphabet::URL],
            'a fragment' => ['/a#b', Alphabet::URI],
            'a square bracket outside a URI' => ['/a[b', Alphabet::URL],
            'a UTF-8 byte' => ['/caf'."\xC3\xA9", Alphabet::URI],
        ];
    }

    #[DataProvider('refused')]
    public function test_one_character_outside_the_alphabet_refuses_the_value(string $value, string $alphabet): void
    {
        $this->assertNull(Alphabet::only($value, $alphabet));
    }
}
