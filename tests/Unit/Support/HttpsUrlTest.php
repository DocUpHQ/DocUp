<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Support\HttpsUrl;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * 🛑 The evidence behind HttpsUrl's `@psalm-taint-escape url_scheme`: no
 * other scheme, no userinfo and no unsafe path survives it.
 */
final class HttpsUrlTest extends TestCase
{
    /** @return array<string, array{mixed}> */
    public static function hostile(): array
    {
        return [
            'http' => ['http://docs.example.test/en/latest/'],
            'javascript' => ['javascript:alert(1)'],
            'data' => ['data:text/html,<p>'],
            'protocol-relative' => ['//docs.example.test/en/'],
            'a bare path' => ['/en/latest/'],
            'userinfo' => ['https://docs.example.test@evil.example/'],
            'no host' => ['https:///en/'],
            'a space in the host' => ['https://docs example.test/'],
            'an LF in the path' => ["https://docs.example.test/en\nX: y"],
            'a trailing LF' => ["https://docs.example.test/en/\n"],
            'a backslash path' => ['https://docs.example.test/\\evil.example/'],
            'a dot-dot segment' => ['https://docs.example.test/en/../admin'],
            'not a string' => [null],
        ];
    }

    #[DataProvider('hostile')]
    public function test_anything_but_an_https_url_to_a_bare_host_is_none(mixed $url): void
    {
        $this->assertNull(HttpsUrl::of($url));
    }

    public function test_an_https_url_to_a_bare_host_comes_back_unchanged(): void
    {
        foreach ([
            'https://docs.example.test',
            'https://docs.example.test/',
            'https://platform-0ea7ba.docup-docs.localhost/en/v1/only-english.html',
            'https://docs.example.test:8443/fr/latest/page.html?x=1#top',
            'HTTPS://Docs.Example.Test/en/',
        ] as $url) {
            $this->assertSame($url, HttpsUrl::of($url));
        }
    }
}
