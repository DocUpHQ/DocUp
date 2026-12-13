<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Support\LocalPath;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * 🛑 The evidence behind LocalPath's taint escapes: nothing that a browser
 * would take to another origin, or to a scheme, survives it.
 */
final class LocalPathTest extends TestCase
{
    /** @return array<string, array{mixed}> */
    public static function hostile(): array
    {
        return [
            'empty' => [''],
            'relative' => ['dashboard'],
            'protocol-relative' => ['//evil.example/x'],
            'backslash host' => ['/\\evil.example/x'],
            'absolute http' => ['http://evil.example/x'],
            'javascript scheme' => ['javascript:alert(1)'],
            'data scheme' => ['data:text/html,<p>'],
            'a space' => ['/a b'],
            'a tab' => ["/a\tb"],
            'an LF inside' => ["/a\nLocation: //evil.example"],
            'a trailing LF' => ["/dashboard\n"],
            'a CR' => ["/a\rb"],
            'a NUL' => ["/a\0b"],
            'DEL' => ["/a\x7fb"],
            'a dot-dot segment' => ['/o/acme/../../admin'],
            'a trailing dot-dot' => ['/o/..'],
            'a dot segment' => ['/o/./acme'],
            'an encoded dot-dot' => ['/o/%2e%2e/admin'],
            'an encoded dot-dot, upper case' => ['/o/%2E%2E/admin'],
            'a half-encoded dot-dot' => ['/o/.%2e/admin'],
            'not a string' => [['/dashboard']],
            'null' => [null],
        ];
    }

    #[DataProvider('hostile')]
    public function test_a_path_that_could_leave_the_origin_is_none(mixed $path): void
    {
        $this->assertNull(LocalPath::of($path));
    }

    public function test_a_same_origin_path_comes_back_unchanged(): void
    {
        foreach (['/', '/dashboard', '/o/acme/projects/docs/access?status=1', '/a%20b', '/a/b#c', '/a/.well-known/x', '/a/b..c', '/a?return=/x/../y'] as $path) {
            $this->assertSame($path, LocalPath::of($path));
        }
    }

    /** @return array<string, array{string, string}> */
    public static function queried(): array
    {
        return [
            'no query' => ['/access', '/access?status=failed'],
            'another parameter kept' => ['/access?tab=oidc', '/access?tab=oidc&status=failed'],
            'the same name replaced' => ['/access?status=passed', '/access?status=failed'],
            'the same name twice' => ['/access?status=passed&tab=a&status=passed', '/access?tab=a&status=failed'],
            'percent-encoded name' => ['/access?st%61tus=passed', '/access?status=failed'],
            'array name' => ['/access?status[]=passed', '/access?status=failed'],
            'fragment dropped' => ['/access?tab=a#status=passed', '/access?tab=a&status=failed'],
            'empty pairs dropped' => ['/access?&&tab=a&', '/access?tab=a&status=failed'],
        ];
    }

    /** 🛑 The evidence behind withQuery()'s `@psalm-taint-escape url_component`. */
    #[DataProvider('queried')]
    public function test_a_query_parameter_set_on_a_path_cannot_be_overridden_by_it(string $path, string $expected): void
    {
        $this->assertSame($expected, LocalPath::withQuery($path, ['status' => 'failed']));
    }

    public function test_a_query_value_is_encoded(): void
    {
        $this->assertSame('/a?status=a%26b%3Dc', LocalPath::withQuery('/a', ['status' => 'a&b=c']));
    }
}
