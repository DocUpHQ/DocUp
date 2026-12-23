<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Support\Uuid;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What {@see Uuid::toText()} tells the taint scan: its answer is one UUID and
 * can be nothing else. The OpenID Connect callback address is built from it.
 */
final class UuidTextTest extends TestCase
{
    public function test_the_answer_is_only_ever_a_uuid(): void
    {
        foreach ([Uuid::v7(), '0192A3B4-C5D6-7E8F-9A0B-1C2D3E4F5061'] as $given) {
            $this->assertMatchesRegularExpression('/^[0-9a-fA-F]{8}(-[0-9a-fA-F]{4}){3}-[0-9a-fA-F]{12}$/D', Uuid::toText($given));
        }
    }

    /** @return array<string, array{0: string}> */
    public static function notAUuid(): array
    {
        return [
            'an address' => ['https://evil.example.test/'],
            'a UUID with an address after it' => ['0192a3b4-c5d6-7e8f-9a0b-1c2d3e4f5061@evil.example.test'],
            'a UUID with a line break after it' => ["0192a3b4-c5d6-7e8f-9a0b-1c2d3e4f5061\n"],
            'sixteen characters that are not sixteen bytes of a UUID' => ['//evil.test/path'],
            'nothing' => [''],
        ];
    }

    #[DataProvider('notAUuid')]
    public function test_anything_else_is_refused(string $given): void
    {
        $this->expectException(\InvalidArgumentException::class);

        Uuid::toText($given);
    }
}
