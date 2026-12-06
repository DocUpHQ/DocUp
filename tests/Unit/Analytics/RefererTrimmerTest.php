<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Unit\Analytics;

use App\Analytics\RefererTrimmer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * 🛑 §8.17.7's `Referer`, reduced to scheme, host and path at write.
 *
 * Part of the permanent abuse corpus (§9.4): each refusal case below is
 * something that arrives in a `Referer` header in the wild and must not reach
 * a column an admin UI renders.
 */
final class RefererTrimmerTest extends TestCase
{
    /** @return \Generator<string, array{0: string|null, 1: string|null}> */
    public static function headers(): \Generator
    {
        // ------------------------------------------------- kept, and trimmed
        yield 'a plain referrer' => [
            'https://example.com/guide/',
            'https://example.com/guide/',
        ];

        yield 'the query string goes' => [
            'https://example.com/search?q=secret+term&sid=abc123',
            'https://example.com/search',
        ];

        yield 'the fragment goes' => [
            'https://example.com/guide/#section-3',
            'https://example.com/guide/',
        ];

        yield 'a single-use link token goes' => [
            'https://example.com/invite?token=eyJhbGciOiJIUzI1NiJ9.x.y',
            'https://example.com/invite',
        ];

        yield '🛑 userinfo goes — a referrer is one of the last places a credential arrives' => [
            'https://alice:hunter2@wiki.internal/page',
            'https://wiki.internal/page',
        ];

        yield 'a non-default port is kept, because it identifies the service' => [
            'http://localhost:8080/docs',
            'http://localhost:8080/docs',
        ];

        yield 'a host with no path becomes the root' => [
            'https://example.com',
            'https://example.com/',
        ];

        yield 'the host is lowercased so one page is one row' => [
            'https://Example.COM/Guide/',
            'https://example.com/Guide/',
        ];

        yield 'the scheme is lowercased' => [
            'HTTPS://example.com/g',
            'https://example.com/g',
        ];

        // --------------------------------------------------------- refused
        yield 'absent' => [null, null];
        yield 'empty' => ['', null];
        yield 'whitespace only' => ['   ', null];

        yield '🛑 javascript: is a payload, not a referrer' => [
            'javascript:alert(document.cookie)',
            null,
        ];

        yield '🛑 data: is a payload, not a referrer' => [
            'data:text/html;base64,PHNjcmlwdD5hbGVydCgxKTwvc2NyaXB0Pg==',
            null,
        ];

        yield '🛑 file: names the reader\'s own disk' => [
            'file:///home/alice/notes.html',
            null,
        ];

        yield 'a scheme with no host' => ['https:///path', null];
        yield 'a bare path is not a referrer' => ['/guide/', null];
        yield 'a bare word is not a referrer' => ['referrer', null];
    }

    #[DataProvider('headers')]
    public function test_only_scheme_host_port_and_path_survive(?string $header, ?string $stored): void
    {
        $this->assertSame($stored, RefererTrimmer::trim($header));
    }

    /**
     * The trimmer never returns more than the column holds.
     *
     * A `Referer` is attacker-controlled and unbounded; the column is 512. A
     * value that overflowed would be rejected by MySQL in strict mode, which
     * would turn a 404 — the thing being reported — into a 500.
     */
    public function test_an_absurdly_long_path_is_cut_to_the_column_width(): void
    {
        $trimmed = RefererTrimmer::trim('https://example.com/'.str_repeat('a', 4000));

        $this->assertNotNull($trimmed);
        $this->assertLessThanOrEqual(RefererTrimmer::MAX_LENGTH, strlen($trimmed));
    }

    /**
     * 🛑 Idempotent, so the stored value is a fixed point.
     *
     * This matters because the admin UI displays the column directly. If
     * trimming a trimmed value changed it, the thing on screen would not be the
     * thing in the table, and a report somebody exported would not match a
     * report somebody read.
     */
    public function test_trimming_a_trimmed_referrer_changes_nothing(): void
    {
        foreach (self::headers() as [$header]) {
            $once = RefererTrimmer::trim($header);

            $this->assertSame($once, RefererTrimmer::trim($once), 'not idempotent for: '.var_export($header, true));
        }
    }
}
