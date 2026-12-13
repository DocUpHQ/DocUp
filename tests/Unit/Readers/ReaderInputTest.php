<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Unit\Readers;

use App\Readers\ReaderInput;
use PHPUnit\Framework\TestCase;

/**
 * 🛑 §8.12.23: a reader request's value is read as a non-empty string or as
 * nothing, so a route refuses a list as it refuses an absent value, with its
 * uniform answer and never with a 500.
 *
 * A plain `PHPUnit\Framework\TestCase`: the rule is a function of its
 * argument, and the routes that rely on it are driven end to end elsewhere.
 */
final class ReaderInputTest extends TestCase
{
    public function test_a_non_empty_string_is_read_as_itself(): void
    {
        $this->assertSame('state', ReaderInput::string('state'));
        $this->assertSame(' ', ReaderInput::string(' '), 'whitespace is the caller\'s to judge');
        $this->assertSame('0', ReaderInput::string('0'), 'a falsy string is still a string');
    }

    public function test_anything_else_is_read_as_nothing(): void
    {
        $values = [
            'absent' => null,
            'empty' => '',
            'a list, as `?state[]=x` parses' => ['x'],
            'an empty list' => [],
            'a map' => ['state' => 'x'],
            'an integer' => 1,
            'a boolean' => true,
        ];

        foreach ($values as $case => $value) {
            $this->assertNull(ReaderInput::string($value), $case);
        }
    }
}
