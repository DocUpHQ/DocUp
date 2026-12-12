<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Access;

/**
 * 🛑 §8.22.1's "user-agent family only": what the decision log keeps of a
 * `User-Agent` header.
 *
 * The header itself is a fingerprint. A full user-agent string, joined to a
 * keyed address and a time, narrows a reader to one device, and the decision
 * log keeps rows for ninety days. A family answers the question an
 * investigator actually asks — "was this a browser, a script or a crawler,
 * and which browser" — in eight values, three bits, which is too coarse to
 * tell two colleagues apart. The vocabulary is closed for that reason: a
 * family that named versions or platforms would be the fingerprint again,
 * one case at a time.
 *
 * Classified in-house rather than by the device detector `App\Analytics`
 * uses. That library is confined to `BotFilter` by an architecture test, it
 * answers far finer questions than this one, and its cost would be paid on
 * every refusal, including a scanner's thousands.
 *
 * 🛑 **A hint for a person, never an input to a decision.** The header is
 * whatever the client chose to send, so a family is what a request *claimed*
 * to be. Nothing reads this column to decide anything, and §8.12.23 forbids
 * that anything should: an authorisation that varied with a header would be
 * one a client could choose.
 */
enum UserAgentFamily: string
{
    case Chrome = 'chrome';

    /** Chromium-based too, but named: it is the one readers name when they report a problem. */
    case Edge = 'edge';

    case Firefox = 'firefox';

    case Safari = 'safari';

    /** A self-declared crawler: a search engine, a link previewer, a monitor. */
    case Crawler = 'crawler';

    /** An HTTP library, a command-line client or a headless browser. */
    case Script = 'script';

    /** A header that matched no family. */
    case Other = 'other';

    /**
     * No header at all, which is a fact about the request worth keeping: a
     * client that sends none is almost never a reader's browser. Distinct from
     * a NULL column, which means nothing was recorded.
     */
    case None = 'none';

    /**
     * Substrings of a self-declared crawler, tested first: a search engine's
     * smartphone crawler sends a complete Chrome header with its own name at
     * the end, and it is a crawler.
     *
     * A substring test admits a rare false positive — a handset model with
     * "bot" in its name — which is harmless for a column a person reads.
     */
    private const array CRAWLER = ['bot', 'crawl', 'spider', 'slurp', 'facebookexternalhit'];

    /** How HTTP libraries and command-line clients begin their header. */
    private const array SCRIPT_PREFIXES = [
        'curl', 'wget', 'python', 'aiohttp', 'go-http-client', 'java', 'okhttp',
        'node', 'axios', 'undici', 'libwww', 'lwp', 'httpie', 'guzzlehttp',
        'symfony', 'ruby', 'faraday', 'apache-httpclient', 'dart', 'deno', 'bun',
        'postmanruntime', 'insomnia', 'reqwest',
    ];

    /**
     * Automation that dresses as a browser. PowerShell's web cmdlets begin
     * `Mozilla/5.0`, and a headless Chrome is a script whatever its engine.
     */
    private const array SCRIPT_ANYWHERE = ['powershell', 'headless', 'phantomjs'];

    /**
     * Browser tokens, most specific first. Edge and Firefox's iOS build carry
     * `Safari/` and Edge carries `Chrome/`, so the order is the
     * classification.
     *
     * @var list<array{0: self, 1: list<string>}>
     */
    private const array BROWSERS = [
        [self::Edge, ['edg/', 'edge/', 'edga/', 'edgios/']],
        [self::Firefox, ['firefox/', 'fxios/']],
        [self::Chrome, ['chrome/', 'crios/', 'chromium/']],
        [self::Safari, ['safari/']],
    ];

    /**
     * The family of a `User-Agent` header.
     *
     * Plain substring tests on a lower-cased copy, so the cost is linear in
     * the header whatever a client puts in it — a regular expression over an
     * attacker's sixteen kilobytes is a cost the refusal path should not pay.
     */
    public static function of(?string $userAgent): self
    {
        $agent = strtolower(trim((string) $userAgent));

        if ($agent === '') {
            return self::None;
        }

        if (self::contains($agent, self::CRAWLER)) {
            return self::Crawler;
        }

        foreach (self::SCRIPT_PREFIXES as $prefix) {
            if (str_starts_with($agent, $prefix)) {
                return self::Script;
            }
        }

        if (self::contains($agent, self::SCRIPT_ANYWHERE)) {
            return self::Script;
        }

        foreach (self::BROWSERS as [$family, $tokens]) {
            if (self::contains($agent, $tokens)) {
                return $family;
            }
        }

        return self::Other;
    }

    /** @param  list<string>  $needles */
    private static function contains(string $haystack, array $needles): bool
    {
        foreach ($needles as $needle) {
            if (str_contains($haystack, $needle)) {
                return true;
            }
        }

        return false;
    }
}
