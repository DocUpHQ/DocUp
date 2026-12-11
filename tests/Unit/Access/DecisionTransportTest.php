<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Unit\Access;

use App\Access\DecisionTransport;
use App\Access\UserAgentFamily;
use Illuminate\Http\Request;
use PHPUnit\Framework\TestCase;

/**
 * 🛑 §8.22.1's `ip_hash = HMAC(daily_salt, ip)`, and what else of a request
 * the decision log may keep (D2-08).
 *
 * The salts here are fixed bytes built at run time: what matters is the
 * function, and a test that minted a real salt would be asserting
 * `DailySalt`. `DecisionLogTest` drives the real one.
 */
final class DecisionTransportTest extends TestCase
{
    /**
     * 🛑 One source is one hash, however its address is spelled.
     *
     * A dual-stack edge presents an IPv4 client in the mapped form on one
     * request and the bare form on the next, and IPv6 has a compressed and an
     * expanded spelling of every address. Keyed as text, one scanner would be
     * several, and counting its refusals would undercount it.
     */
    public function test_one_address_in_any_spelling_is_one_hash(): void
    {
        $salt = self::salt(7);

        $this->assertSame(
            DecisionTransport::ipHash('192.0.2.1', $salt),
            DecisionTransport::ipHash('::ffff:192.0.2.1', $salt),
        );

        $this->assertSame(
            DecisionTransport::ipHash('2001:db8::1', $salt),
            DecisionTransport::ipHash('2001:0db8:0000:0000:0000:0000:0000:0001', $salt),
        );

        $this->assertNotSame(
            DecisionTransport::ipHash('192.0.2.1', $salt),
            DecisionTransport::ipHash('192.0.2.2', $salt),
        );
    }

    /**
     * 🛑 The hash is §8.22.1's formula, keyed by the day's salt and by nothing
     * a reader of the table could recompute without it.
     */
    public function test_the_hash_is_the_days_hmac_of_the_address(): void
    {
        $today = self::salt(7);
        $tomorrow = self::salt(8);

        $hash = DecisionTransport::ipHash('198.51.100.23', $today);

        $this->assertSame(hash_hmac('sha256', (string) inet_pton('198.51.100.23'), $today, true), $hash);
        $this->assertSame(32, strlen((string) $hash));

        $this->assertNotSame(
            $hash,
            DecisionTransport::ipHash('198.51.100.23', $tomorrow),
            '🛑 another day\'s salt must not re-link the same address',
        );

        $this->assertNotSame(
            hash('sha256', (string) inet_pton('198.51.100.23'), true),
            $hash,
            '🛑 an unkeyed digest of an address is reversible by enumeration',
        );
    }

    /** No salt, no address, no hash — and never a fallback. */
    public function test_without_a_salt_or_an_address_there_is_no_hash(): void
    {
        $this->assertNull(DecisionTransport::ipHash('198.51.100.23', null));
        $this->assertNull(DecisionTransport::ipHash('198.51.100.23', ''));
        $this->assertNull(DecisionTransport::ipHash(null, self::salt(7)));
        $this->assertNull(DecisionTransport::ipHash('unix:/run/php/php-fpm.sock', self::salt(7)));
        $this->assertNull(DecisionTransport::ipHash('198.51.100.256', self::salt(7)));
    }

    /**
     * 🛑 A request is reduced to three facts, and the address is not one of
     * them.
     */
    public function test_a_request_is_reduced_to_three_facts(): void
    {
        $request = Request::create('/', 'GET', [], [], [], [
            'REMOTE_ADDR' => '198.51.100.23',
            'HTTP_USER_AGENT' => 'curl/8.5.0',
        ]);

        $requestId = str_repeat('a', 32);

        $facts = DecisionTransport::of($request, $requestId, self::salt(7));

        $this->assertSame(DecisionTransport::ipHash('198.51.100.23', self::salt(7)), $facts->ipHash);
        $this->assertSame(UserAgentFamily::Script, $facts->userAgentFamily);
        $this->assertSame($requestId, $facts->requestId);

        foreach ([$facts->ipHash, $facts->userAgentFamily->value, $facts->requestId] as $fact) {
            $this->assertStringNotContainsString('198.51.100.23', (string) $fact);
            $this->assertStringNotContainsString((string) inet_pton('198.51.100.23'), (string) $fact);
        }
    }

    /**
     * Thirty-two bytes, plainly not a secret: the function is under test, not the salt.
     *
     * @param  int<0, 255>  $byte
     */
    private static function salt(int $byte): string
    {
        return str_repeat(chr($byte), 32);
    }
}
