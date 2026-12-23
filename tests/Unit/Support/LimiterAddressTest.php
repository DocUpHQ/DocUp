<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Support\LimiterAddress;
use PHPUnit\Framework\TestCase;

/**
 * 🛑 RM-626 (§8.11.8): a per-address limiter counts an IPv6 /64 as one
 * source, and IPv4 as it is.
 */
final class LimiterAddressTest extends TestCase
{
    public function test_two_addresses_in_one_slash_64_are_one_source(): void
    {
        $this->assertSame('2001:db8:1:2::/64', LimiterAddress::of('2001:db8:1:2::1'));
        $this->assertSame(LimiterAddress::of('2001:db8:1:2::1'), LimiterAddress::of('2001:0db8:0001:0002:ffff:ffff:ffff:ffff'));
    }

    public function test_two_slash_64s_are_two_sources(): void
    {
        $this->assertNotSame(LimiterAddress::of('2001:db8:1:2::1'), LimiterAddress::of('2001:db8:1:3::1'));
    }

    public function test_ipv4_and_non_addresses_are_unchanged(): void
    {
        $this->assertSame('198.51.100.7', LimiterAddress::of('198.51.100.7'));
        $this->assertNotSame(LimiterAddress::of('198.51.100.7'), LimiterAddress::of('198.51.100.8'));
        $this->assertSame('', LimiterAddress::of(null));
        $this->assertSame('not-an-address', LimiterAddress::of('not-an-address'));
    }
}
