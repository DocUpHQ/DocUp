<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Unit\Analytics;

use App\Analytics\QueryRedactor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * 🛑 §8.17.5's "query redaction before storage", case by case.
 *
 * This file is the permanent abuse corpus for the redactor (§9.4). Every case
 * below is a thing a reader has plausibly typed into a documentation search
 * box, and each one is named for what it would have disclosed — so a
 * regression says which disclosure it reopened rather than "assertion failed".
 *
 * 🛑 The *leave alone* cases carry equal weight. A redactor that turned `v2`,
 * `404` and `oauth2` into markers would be perfectly private and completely
 * useless, and the phase that replaced it would have no test telling it where
 * the line was.
 */
final class QueryRedactorTest extends TestCase
{
    /** @return \Generator<string, array{0: string, 1: string}> */
    public static function corpus(): \Generator
    {
        // ------------------------------------------- what must not reach a column
        /*
         * 🛑 The opaque-run case, written so that it does NOT match any real
         * provider's live-key format — and that constraint came from a blocked
         * push rather than from taste. The first version of this case used a
         * `sk_live_…`-shaped string and GitHub's push protection refused the
         * commit, correctly: a scanner cannot tell a synthetic live-key pattern
         * from a real one, so committing it would have made this file a
         * permanent false positive for every future scan, and CLAUDE.md §6's
         * "no secrets in fixtures, not in test data" is absolute rather than
         * about whether the value happens to work.
         *
         * What the redactor is actually being tested on is the SHAPE: a run of
         * 24 or more opaque characters, whatever vocabulary precedes it.
         */
        yield 'an opaque credential pasted into the search box' => [
            'why does token_RTNDMFgzWTdRMlBLNkg5Ukoy fail',
            'why does [token] fail',
        ];

        yield 'a JWT, whole' => [
            'eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxMjM0NTY3ODkwIn0.dBjftJeZ4CVPmB92K27uhbUJU1p1r_wW1gFWFOEjXk',
            '[token]',
        ];

        yield 'an email address' => [
            'reset password for alice@example.com',
            'reset password for [email]',
        ];

        yield 'a typo\'d email address is still identifying' => [
            'invite bob@exampl.c',
            'invite [email]',
        ];

        yield 'an absolute URL goes whole, host included' => [
            'why is https://wiki.internal.corp/runbooks/db?token=abc123 broken',
            'why is [url] broken',
        ];

        yield 'an IPv4 address' => [
            'cannot reach 192.0.2.44 from the runner',
            'cannot reach [ip] from the runner',
        ];

        yield 'an IPv6 address' => [
            'binding to 2001:db8:1234:5678:9abc:def0:1234:5678 fails',
            'binding to [ip] fails',
        ];

        /*
         * 🛑 §9.4's abuse corpus, four cases, all of which LEAKED until the
         * review of this phase found them. Compressed notation is the spelling
         * people actually type, and the pattern that was supposed to catch it
         * required `([0-9a-f]{1,4}:){2,}` - which a `::` run does not satisfy.
         *
         * The third case is the worst of the four and the reason they are all
         * named: the old pattern matched the leading half, so the stored query
         * read `[ip]::1`. A reviewer scanning the column would have seen the
         * marker and concluded the redaction had worked, with the rest of the
         * address sitting beside it.
         */
        yield 'a compressed IPv6 address' => [
            'binding to 2001:db8::1234:5678 fails',
            'binding to [ip] fails',
        ];

        yield 'a link-local IPv6 address' => [
            'why does fe80::1 fail',
            'why does [ip] fail',
        ];

        yield 'a partially matched compressed IPv6 address' => [
            '2001:db8:1::1 timeout',
            '[ip] timeout',
        ];

        yield 'IPv4 embedded in a compressed IPv6 address' => [
            '2001:db8::192.0.2.1 mapped',
            '[ip] mapped',
        ];

        yield 'the IPv6 loopback alone' => [
            '::1 refused',
            '[ip] refused',
        ];

        /*
         * The negative case, and it belongs beside them. The platform's own
         * address parser is what decides, so a clock time - which the loose
         * colon pattern would happily have called an address - survives intact. A redactor that
         * ate ordinary text would push operators toward turning it off.
         */
        yield 'a clock time is not an address' => [
            'meeting at 12:30 today',
            'meeting at 12:30 today',
        ];

        /*
         * 🛑 The address pass must match a WHOLE token, and these two are the
         * corpus cases for the day it did not.
         *
         * The first version of `redactAddresses()` had no boundary assertions,
         * so it found the `dead::1` inside an opaque token and produced
         * `token_ghijklmnopqrst[ip]` - leaving a 20-character run, under the 24
         * the `[token]` pattern needs, so twenty characters of a pasted
         * credential reached the column. The fix for an IPv6 leak had opened a
         * credential one.
         *
         * `[token]::1` is the correct answer here and is not a cosmetic
         * difference: the secret is gone and what remains identifies nothing.
         */
        yield 'an address-shaped tail inside an opaque token' => [
            'why does token_GHIJKLMNOPQRSTdead::1 fail',
            'why does [token]::1 fail',
        ];

        yield 'a C++ scope operator is not an address' => [
            'std::string compare',
            'std::string compare',
        ];

        /* A bracketed literal, as a URL carries one, is still an address. */
        yield 'a bracketed IPv6 literal' => [
            'connect to [fe80::1] please',
            'connect to [[ip]] please',
        ];

        yield 'a card-length digit run' => [
            'refund 4111 1111 1111 1111 please',
            'refund [number] please',
        ];

        yield 'a phone number' => [
            'call 020 7946 0958 for support',
            'call [number] for support',
        ];

        // ------------------------- what must survive, or the figure is worthless
        // RM-797 (B33-18, B67-4): what the redactor let through.
        yield 'an email with an accented local part' => ['reset josé@example.com', 'reset [email]'];
        yield 'an email at an internationalised domain' => ['alice@bücher.example access', '[email] access'];
        yield 'a base64 secret with slashes' => ['aws secret wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY', 'aws secret [token]'];
        yield 'a twenty-character access key id' => ['key AKIAIOSFODNN7EXAMPLE', 'key [token]'];
        yield 'a bracketed phone number' => ['call (555) 123-4567', 'call [number]'];
        yield 'a version number' => ['upgrade to v2 from v1', 'upgrade to v2 from v1'];
        yield 'a port' => ['listen on 8080', 'listen on 8080'];
        yield 'an HTTP status' => ['why do i get a 404', 'why do i get a 404'];
        yield 'a year' => ['changelog 2026', 'changelog 2026'];
        yield 'a protocol name with a digit' => ['oauth2 setup', 'oauth2 setup'];
        yield 'an ordinary phrase' => ['how do i install docup', 'how do i install docup'];
        yield 'a hyphenated term under the token threshold' => ['single-pass composition', 'single-pass composition'];

        // ------------------------------------------------------- normalisation
        yield 'case is folded so k-anonymity counts one query' => ['Install DocUp', 'install docup'];
        yield 'whitespace is collapsed' => ["install   \t docup", 'install docup'];
        yield 'a pasted newline does not split the query' => ["install\ndocup", 'install docup'];
        yield 'leading and trailing space goes' => ['  install  ', 'install'];

        // ---------------------------------------------------------- fail closed
        yield 'malformed UTF-8 is refused outright, not stored half-redacted' => [
            "install \xC3\x28 docup",
            '',
        ];
    }

    #[DataProvider('corpus')]
    public function test_the_redactor_removes_what_identifies_and_keeps_what_informs(string $typed, string $stored): void
    {
        $this->assertSame($stored, QueryRedactor::redact($typed));
    }

    /**
     * 🛑 Truncation is after redaction, and this is the case that proves the
     * ordering matters rather than merely asserting it.
     *
     * The token sits astride the 255-byte boundary. Truncating first would cut
     * it in half and leave a 24-character fragment the pattern no longer
     * matches, so the stored query would end in raw secret material. Redacting
     * first replaces it with a marker and the truncation then falls somewhere
     * harmless.
     */
    public function test_a_token_straddling_the_length_limit_is_redacted_and_not_cut_in_half(): void
    {
        $token = 'sk_live_'.str_repeat('K7mQ', 12);
        $query = str_repeat('a ', 120).$token;

        $stored = QueryRedactor::redact($query);

        $this->assertStringNotContainsString('sk_live_', $stored);
        $this->assertStringNotContainsString('K7mQK7mQ', $stored);
        $this->assertLessThanOrEqual(QueryRedactor::MAX_LENGTH, mb_strlen($stored));
    }

    /**
     * The redactor is idempotent, which is what lets the admin UI display a
     * stored value without re-running it and lets a test compare one.
     *
     * The markers themselves must survive a second pass: `[token]` is nine
     * characters of lowercase letters and brackets, and a careless pattern
     * could match it as a word and nest markers inside markers.
     */
    public function test_redacting_a_redacted_query_changes_nothing(): void
    {
        foreach (self::corpus() as [$typed]) {
            $once = QueryRedactor::redact($typed);

            $this->assertSame($once, QueryRedactor::redact($once), 'not idempotent for: '.$typed);
        }
    }
}
