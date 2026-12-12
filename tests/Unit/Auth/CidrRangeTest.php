<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Unit\Auth;

use App\Auth\CidrRange;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * 🛑 The CIDR arithmetic behind §8.11's IP allowlist and the trusted-proxy
 * list.
 *
 * A wrong answer here admits an address the operator excluded, so each case
 * is chosen to separate the right mask from a near miss: prefixes that end
 * inside a byte (`/12`, `/15`), addresses that differ from the network only
 * in the first bit past the prefix or only in the last bit inside it, and
 * an IPv4 range asked about an IPv6 address.
 */
final class CidrRangeTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string, bool}>
     */
    public static function containment(): iterable
    {
        // A prefix that ends inside the second byte: 10.0.0.0/12 is 10.0.0.0
        // to 10.15.255.255.
        yield '/12, the network itself' => ['10.0.0.0/12', '10.0.0.0', true];
        yield '/12, inside the partial byte' => ['10.0.0.0/12', '10.8.0.0', true];
        yield '/12, the last address' => ['10.0.0.0/12', '10.15.255.255', true];
        yield '/12, the first bit past the prefix' => ['10.0.0.0/12', '10.16.0.0', false];
        yield '/12, a different first byte' => ['10.0.0.0/12', '11.0.0.1', false];
        yield '/12, written with host bits set' => ['10.9.8.7/12', '10.1.2.3', true];

        // A prefix that leaves one bit of its byte: 192.168.0.0/15 is
        // 192.168.0.0 to 192.169.255.255.
        yield '/15, the odd half' => ['192.168.0.0/15', '192.169.0.1', true];
        yield '/15, the next block' => ['192.168.0.0/15', '192.170.0.1', false];

        // Whole bytes.
        yield '/8 inside' => ['10.0.0.0/8', '10.255.255.255', true];
        yield '/8 outside' => ['10.0.0.0/8', '11.0.0.0', false];
        yield '/32 is one address' => ['203.0.113.7/32', '203.0.113.7', true];
        yield '/32 is only that address' => ['203.0.113.7/32', '203.0.113.8', false];
        yield 'no suffix is one address' => ['203.0.113.7', '203.0.113.7', true];
        yield 'no suffix excludes its neighbour' => ['203.0.113.7', '203.0.113.6', false];
        yield '/0 is every IPv4 address' => ['0.0.0.0/0', '198.51.100.1', true];

        // IPv6, with a prefix that ends inside a byte.
        yield 'IPv6 /36 inside' => ['2001:db8::/36', '2001:db8:fff:ffff::1', true];
        yield 'IPv6 /36 outside' => ['2001:db8::/36', '2001:db8:1000::1', false];

        // 🛑 The families never mix: /0 is every IPv4 address and no IPv6 one.
        yield 'an IPv4 /0 does not cover IPv6' => ['0.0.0.0/0', '::1', false];
        yield 'an IPv6 /0 does not cover IPv4' => ['::/0', '10.0.0.1', false];

        // Whitespace around a range is the operator's, not part of it.
        yield 'surrounding whitespace is ignored' => [" 10.0.0.0/8\n", '10.1.1.1', true];
    }

    #[DataProvider('containment')]
    public function test_a_range_covers_exactly_its_addresses(string $range, string $address, bool $covered): void
    {
        $this->assertSame($covered, CidrRange::covers($range, $address));
    }

    /**
     * 🛑 A range or address that does not parse covers nothing. Each of these
     * would otherwise fall back to a prefix of zero, which covers everything.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function refused(): iterable
    {
        yield 'an empty range' => ['', '10.0.0.1'];
        yield 'a blank range' => ['   ', '10.0.0.1'];
        yield 'an empty suffix' => ['10.0.0.0/', '10.0.0.1'];
        yield 'a word for a suffix' => ['10.0.0.0/abc', '10.0.0.1'];
        yield 'a signed suffix' => ['10.0.0.0/-1', '10.0.0.1'];
        yield 'a four-digit suffix' => ['10.0.0.0/0008', '10.0.0.1'];
        yield 'a prefix wider than IPv4' => ['10.0.0.0/33', '10.0.0.1'];
        yield 'a prefix wider than IPv6' => ['2001:db8::/129', '2001:db8::1'];
        yield 'a hostname for a range' => ['example.com/8', '10.0.0.1'];
        yield 'an address that is not one' => ['10.0.0.0/8', 'not-an-address'];
        yield 'an empty address' => ['10.0.0.0/8', ''];
    }

    #[DataProvider('refused')]
    public function test_what_does_not_parse_covers_nothing(string $range, string $address): void
    {
        $this->assertFalse(CidrRange::covers($range, $address));
    }

    /**
     * The canonical form zeroes every bit after the prefix. It is what an
     * allowlist stores and shows, so two spellings of one range compare
     * equal.
     *
     * @return iterable<string, array{string, ?string}>
     */
    public static function canonical(): iterable
    {
        yield '/12 clears the low half of the second byte' => ['10.255.255.255/12', '10.240.0.0/12'];
        yield '/15 clears one bit' => ['10.255.0.0/15', '10.254.0.0/15'];
        yield '/8 clears every later byte' => ['10.1.2.3/8', '10.0.0.0/8'];
        yield '/16 clears the bytes from the third' => ['10.1.2.3/16', '10.1.0.0/16'];
        yield '/24 clears the last byte' => ['192.0.2.77/24', '192.0.2.0/24'];
        yield '/32 keeps every bit' => ['192.0.2.77/32', '192.0.2.77/32'];
        yield 'no suffix is the full width' => ['192.0.2.77', '192.0.2.77/32'];
        yield '/0 is all zeros' => ['192.0.2.77/0', '0.0.0.0/0'];
        yield 'IPv6 /36' => ['2001:db8:ffff::1/36', '2001:db8:f000::/36'];
        yield 'IPv6 without a suffix' => ['2001:db8::1', '2001:db8::1/128'];
        yield 'whitespace is trimmed' => ["\t10.1.2.3/8 ", '10.0.0.0/8'];
        yield 'an empty range has none' => ['', null];
        yield 'a bad suffix has none' => ['10.0.0.0/x', null];
        yield 'a prefix too wide has none' => ['10.0.0.0/33', null];
    }

    #[DataProvider('canonical')]
    public function test_the_canonical_form_masks_the_host_bits(string $range, ?string $expected): void
    {
        $this->assertSame($expected, CidrRange::canonicalise($range));
    }

    /**
     * 🛑 Any range covering the address is enough, and every range is
     * consulted: a match late in the list still counts.
     */
    public function test_any_range_in_a_list_may_cover_the_address(): void
    {
        $ranges = ['192.0.2.0/24', 'not a range', '10.0.0.0/12'];

        $this->assertTrue(CidrRange::anyCovers($ranges, '10.15.0.1'));
        $this->assertTrue(CidrRange::anyCovers($ranges, '192.0.2.200'));
        $this->assertFalse(CidrRange::anyCovers($ranges, '10.16.0.1'));
        $this->assertFalse(CidrRange::anyCovers([], '10.0.0.1'));
    }
}
