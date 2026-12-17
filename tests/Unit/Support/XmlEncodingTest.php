<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Support\XmlEncoding;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** §8.12.18, §8.14.11, RM-307: which documents a byte scan can be trusted on. */
final class XmlEncodingTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function readable(): array
    {
        return [
            'no declaration' => ['<r/>'],
            'a declaration with no encoding' => ['<?xml version="1.0"?><r/>'],
            'UTF-8' => ['<?xml version="1.0" encoding="UTF-8"?><r>é</r>'],
            'single quotes, spaces and lower case' => ["<?xml version='1.0' encoding = 'utf-8' standalone='yes'?><r/>"],
            'a UTF-8 byte-order mark' => ["\xEF\xBB\xBF<?xml version=\"1.0\" encoding=\"UTF-8\"?><r/>"],
            'US-ASCII' => ['<?xml version="1.0" encoding="US-ASCII"?><r/>'],
            'ASCII' => ['<?xml version="1.0" encoding="ASCII"?><r/>'],
            'ISO-8859-1, with a letter that is not valid UTF-8' => ["<?xml version=\"1.0\" encoding=\"ISO-8859-1\"?><r>\xE9</r>"],
            'the word in the body, not the declaration' => ['<?xml version="1.0"?><r encoding="UTF-7"/>'],
            'another processing instruction first' => ['<?xml-stylesheet encoding="UTF-7"?><r/>'],
        ];
    }

    #[DataProvider('readable')]
    public function test_an_encoding_that_keeps_ascii_is_readable(string $xml): void
    {
        $this->assertTrue(XmlEncoding::isReadable($xml));
    }

    /** @return array<string, array{string}> */
    public static function disguised(): array
    {
        return [
            'UTF-7' => ['<?xml version="1.0" encoding="UTF-7"?>+ADwAIQ-DOCTYPE r><r/>'],
            'UTF-7 behind a byte-order mark' => ["\xEF\xBB\xBF<?xml version=\"1.0\" encoding=\"UTF-7\"?><r/>"],
            'UTF-7 after a tab' => ["<?xml\tversion=\"1.0\" encoding=\"UTF-7\"?><r/>"],
            'UTF-16 with a byte-order mark' => ["\xFE\xFF\0<\0r\0/\0>"],
            'UTF-16 without one' => ["\0<\0r\0/\0>"],
            'EBCDIC' => [(string) iconv('UTF-8', 'IBM037', '<?xml version="1.0" encoding="IBM037"?><r/>')],
            'bytes that are not UTF-8' => ["<r>\xE9</r>"],
            'an encoding nobody listed' => ['<?xml version="1.0" encoding="ISO-2022-JP"?><r/>'],
            'a name that only starts like UTF-8' => ['<?xml version="1.0" encoding="UTF-8-X"?><r/>'],
            'the encoding named twice' => ['<?xml version="1.0" encoding="UTF-8" encoding="UTF-7"?><r/>'],
            'no quotes' => ['<?xml version="1.0" encoding=UTF-8?><r/>'],
            'a declaration that never ends' => ['<?xml version="1.0" encoding="UTF-8"><r/>'],
        ];
    }

    #[DataProvider('disguised')]
    public function test_an_encoding_that_could_disguise_markup_is_not(string $xml): void
    {
        $this->assertFalse(XmlEncoding::isReadable($xml));
    }
}
