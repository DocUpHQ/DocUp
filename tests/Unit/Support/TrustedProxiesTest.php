<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Support\TrustedProxies;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * §8.9.5's "explicit CIDRs": what {@see TrustedProxies::parse()} accepts and
 * refuses (RM-107, S2-13).
 */
final class TrustedProxiesTest extends TestCase
{
    public function test_explicit_addresses_and_cidrs_are_accepted_in_order(): void
    {
        $this->assertSame([], TrustedProxies::parse(''));
        $this->assertSame([], TrustedProxies::parse(null));
        $this->assertSame(
            ['10.0.0.5', '172.20.0.0/16', '2001:db8::/32', '::1'],
            TrustedProxies::parse(' 10.0.0.5, 172.20.0.0/16 ,2001:db8::/32,::1,, '),
        );
        $this->assertSame(['192.0.2.1/32', '2001:db8::1/128'], TrustedProxies::parse('192.0.2.1/32,2001:db8::1/128'));
    }

    /** @return iterable<string, array{mixed}> */
    public static function refused(): iterable
    {
        yield 'star' => ['*'];
        yield 'star among CIDRs' => ['10.0.0.0/8, *'];
        yield 'private' => ['private'];
        yield 'Private' => ['Private'];
        yield 'Symfony magic' => ['PRIVATE_SUBNETS'];
        yield 'REMOTE_ADDR' => ['REMOTE_ADDR'];
        yield 'IPv4 /0' => ['0.0.0.0/0'];
        yield 'IPv6 /0' => ['::/0'];
        yield 'a name' => ['proxy.internal'];
        yield 'IPv4 prefix too long' => ['10.0.0.0/33'];
        yield 'IPv6 prefix too long' => ['2001:db8::/129'];
        yield 'empty prefix' => ['10.0.0.0/'];
        yield 'negative prefix' => ['10.0.0.0/-1'];
        yield 'not a string' => [['10.0.0.5']];
    }

    #[DataProvider('refused')]
    public function test_a_wildcard_or_a_malformed_entry_is_refused(mixed $configured): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('DOCUP_TRUSTED_PROXIES');

        TrustedProxies::parse($configured);
    }
}
