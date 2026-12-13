<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Unit\Access;

use App\Access\UserAgentFamily;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * §8.22.1's "user-agent family only", on the headers that break a naive
 * classifier.
 *
 * The hard cases are the ones that carry another family's token: Edge sends
 * `Chrome/` and `Safari/`, Firefox on iOS sends `Safari/`, a search engine's
 * smartphone crawler sends a whole Chrome header, and PowerShell begins
 * `Mozilla/5.0`. Each is here because the obvious order of tests gets it
 * wrong.
 */
final class UserAgentFamilyTest extends TestCase
{
    /** @return \Generator<string, array{0: string|null, 1: UserAgentFamily}> */
    public static function headers(): \Generator
    {
        yield 'chrome' => [
            'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36',
            UserAgentFamily::Chrome,
        ];
        yield 'chrome on iOS' => [
            'Mozilla/5.0 (iPhone; CPU iPhone OS 17_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) CriOS/120.0.6099.119 Mobile/15E148 Safari/604.1',
            UserAgentFamily::Chrome,
        ];

        /* Edge carries Chrome's token and Safari's, so it is tested first. */
        yield 'edge' => [
            'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36 Edg/120.0.2210.91',
            UserAgentFamily::Edge,
        ];
        yield 'firefox' => [
            'Mozilla/5.0 (X11; Linux x86_64; rv:121.0) Gecko/20100101 Firefox/121.0',
            UserAgentFamily::Firefox,
        ];
        yield 'firefox on iOS' => [
            'Mozilla/5.0 (iPhone; CPU iPhone OS 17_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) FxiOS/121.0 Mobile/15E148 Safari/605.1.15',
            UserAgentFamily::Firefox,
        ];
        yield 'safari' => [
            'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.1 Safari/605.1.15',
            UserAgentFamily::Safari,
        ];

        /* A crawler that sends a whole browser header is still a crawler. */
        yield 'a smartphone crawler' => [
            'Mozilla/5.0 (Linux; Android 6.0.1; Nexus 5X Build/MMB29P) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Mobile Safari/537.36 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)',
            UserAgentFamily::Crawler,
        ];
        yield 'a link previewer' => ['facebookexternalhit/1.1', UserAgentFamily::Crawler];

        yield 'curl' => ['curl/8.5.0', UserAgentFamily::Script];
        yield 'python' => ['python-requests/2.31.0', UserAgentFamily::Script];
        yield 'go' => ['Go-http-client/1.1', UserAgentFamily::Script];

        /* Automation dressed as a browser. */
        yield 'powershell' => [
            'Mozilla/5.0 (Windows NT; Windows NT 10.0; en-GB) WindowsPowerShell/5.1.22621.2506',
            UserAgentFamily::Script,
        ];
        yield 'headless chrome' => [
            'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) HeadlessChrome/120.0.0.0 Safari/537.36',
            UserAgentFamily::Script,
        ];

        /* The framework's synthetic request in a console command. */
        yield 'a console command' => ['Symfony', UserAgentFamily::Script];

        yield 'an unknown browser' => [
            'Mozilla/5.0 (Windows NT 10.0; WOW64; Trident/7.0; rv:11.0) like Gecko',
            UserAgentFamily::Other,
        ];

        yield 'no header' => [null, UserAgentFamily::None];
        yield 'an empty header' => ['   ', UserAgentFamily::None];
    }

    #[DataProvider('headers')]
    public function test_a_header_is_filed_under_its_family(?string $header, UserAgentFamily $family): void
    {
        $this->assertSame($family, UserAgentFamily::of($header));
    }

    /**
     * 🛑 The vocabulary stays closed, and fits its column.
     *
     * §8.22.1 keeps the family because the header is a fingerprint, so a new
     * case is a decision about how much of one the decision log may hold, not
     * a refactor. The count makes it a visible one. The width is
     * `access_decisions.user_agent_family`'s `VARCHAR(16)`: a longer value
     * would fail the insert, inside the log's fail-open, and every refusal
     * would lose its row.
     */
    public function test_the_vocabulary_is_closed_and_fits_its_column(): void
    {
        $this->assertCount(8, UserAgentFamily::cases());

        foreach (UserAgentFamily::cases() as $family) {
            $this->assertLessThanOrEqual(16, strlen($family->value), $family->name);
        }
    }

    /** Whatever a client sends, the column holds one of the eight values. */
    public function test_an_arbitrary_header_reduces_to_the_vocabulary(): void
    {
        $header = 'Mozilla/5.0 '.str_repeat('a', 16_000).' Firefox/121.0';

        $this->assertSame(UserAgentFamily::Firefox, UserAgentFamily::of($header));
        $this->assertSame(UserAgentFamily::Other, UserAgentFamily::of("\u{1F600} unicode, nothing known"));
    }
}
