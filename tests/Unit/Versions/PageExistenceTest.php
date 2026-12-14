<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Unit\Versions;

use App\Serving\FileKind;
use App\Serving\MountMatch;
use App\Serving\Resolver;
use App\Versions\PageExistence;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * 🛑 §8.6.11's "does this page exist in that version" looks up the key the
 * resolver would serve (§8.9.7, RM-264).
 *
 * {@see PageExistence::manifestPathFor()} states the rule
 * {@see Resolver::resolveFile()} applies a second time, because the resolver
 * is frozen (§17.4). So each path goes through both: a manifest holding only
 * the key {@see PageExistence} names must be served from that key, and a
 * manifest without it must not be served at all.
 */
final class PageExistenceTest extends TestCase
{
    /** One manifest entry; the resolver reads its key, not its contents. */
    private const array ENTRY = ['sha256' => '0000000000000000000000000000000000000000000000000000000000000000', 'bytes' => 1, 'content_type' => 'text/html'];

    /** @return iterable<string, array{string}> */
    public static function paths(): iterable
    {
        yield 'the version root' => [''];
        yield 'a directory' => ['guide/'];
        yield 'a nested directory' => ['a/b/'];
        yield 'a file' => ['guide.html'];
        yield 'a nested file' => ['a/b/c.html'];
    }

    #[DataProvider('paths')]
    public function test_the_key_it_looks_up_is_the_key_the_resolver_serves(string $within): void
    {
        $key = PageExistence::manifestPathFor($within);
        $match = new MountMatch('', null, $within);

        $served = (new Resolver)->resolveFile([$key => self::ENTRY], $match);

        $this->assertSame(FileKind::File, $served->kind, "the resolver did not serve /{$within} from {$key}");
        $this->assertSame($key, $served->key);

        $absent = (new Resolver)->resolveFile(['html/elsewhere.html' => self::ENTRY], $match);

        $this->assertNotSame(FileKind::File, $absent->kind, "the resolver served /{$within} without {$key}");
    }
}
