<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Unit\Analytics;

use App\Analytics\VisitorHash;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * 🛑 §8.17.2's IP truncation, on the spellings that break a naive version.
 *
 * The cases that matter are the **alternative spellings**, for the reason
 * `IpAddressClassifierTest` gives about §8.3.4's deny table: one address
 * written two ways must truncate to one value, or one reader is two visitors
 * and every unique-visitor figure is inflated by however many of them use IPv6.
 */
final class VisitorHashTruncationTest extends TestCase
{
    /** @return \Generator<string, array{0: string, 1: string|null}> */
    public static function addresses(): \Generator
    {
        /* §8.17.2's last byte, discarded. */
        yield 'ipv4 keeps 24 bits' => ['192.0.2.44', '192.0.2.0'];
        yield 'ipv4 last byte zero already' => ['192.0.2.0', '192.0.2.0'];
        yield 'ipv4 broadcast-shaped' => ['255.255.255.255', '255.255.255.0'];

        /*
         * 🛑 IPv6 keeps the /64 prefix, which is more than §8.17.2's words say
         * and is the amendment this phase carries: SLAAC gives every host a
         * 64-bit interface identifier, so discarding one byte would leave 56
         * bits naming a single network card.
         */
        yield 'ipv6 discards the whole interface identifier' => [
            '2001:db8:1234:5678:9abc:def0:1234:5678',
            '2001:db8:1234:5678::',
        ];
        yield 'ipv6 two hosts on one /64 truncate identically' => [
            '2001:db8:1234:5678:ffff:ffff:ffff:ffff',
            '2001:db8:1234:5678::',
        ];
        yield 'ipv6 compressed zeroes' => ['2001:db8::1', '2001:db8::'];
        yield 'ipv6 loopback' => ['::1', '::'];

        /*
         * 🛑 The IPv4-mapped form, which is the case that found the bug.
         *
         * A dual-stack listener presents the same client as `192.0.2.44` on one
         * request and `::ffff:192.0.2.44` on the next, so the two spellings must
         * truncate to one value. Truncated as IPv6 they do not: a mapped
         * address's first eight bytes are all zero, so every mapped address
         * reduced to `::` and every reader behind a dual-stack edge became one
         * visitor. It is reduced to the IPv4 form first and truncated as IPv4.
         */
        yield 'ipv4-mapped ipv6 truncates as the ipv4 address it is' => [
            '::ffff:192.0.2.44',
            '192.0.2.0',
        ];

        /* Not addresses. */
        yield 'empty' => ['', null];
        yield 'a hostname' => ['docs.example.com', null];
        yield 'a v4 address with a port' => ['192.0.2.44:443', null];
        yield 'nonsense' => ['not-an-address', null];
        yield 'an out-of-range octet' => ['300.1.1.1', null];
    }

    #[DataProvider('addresses')]
    public function test_truncation_discards_the_host_part(string $address, ?string $expected): void
    {
        $packed = VisitorHash::truncate($address);

        if ($expected === null) {
            $this->assertNull($packed, $address.' is not an address and must yield no visitor');

            return;
        }

        $this->assertNotNull($packed);
        $this->assertSame($expected, inet_ntop($packed));
    }

    /**
     * 🛑 The property the whole mechanism rests on: two different addresses on
     * the same truncated network are one visitor, and two on different networks
     * are not.
     *
     * Asserted over packed bytes rather than presentation strings, because the
     * hash is taken over the packed form.
     */
    public function test_one_network_is_one_visitor_and_two_are_two(): void
    {
        $this->assertSame(
            VisitorHash::truncate('192.0.2.1'),
            VisitorHash::truncate('192.0.2.254'),
            'two addresses on one /24 must truncate to one value',
        );

        $this->assertNotSame(
            VisitorHash::truncate('192.0.2.1'),
            VisitorHash::truncate('192.0.3.1'),
            'two /24s must not collapse into one visitor',
        );

        $this->assertSame(
            VisitorHash::truncate('2001:db8:1:2:3:4:5:6'),
            VisitorHash::truncate('2001:db8:1:2:dead:beef:cafe:f00d'),
            'two addresses on one /64 must truncate to one value',
        );

        $this->assertNotSame(
            VisitorHash::truncate('2001:db8:1:2::1'),
            VisitorHash::truncate('2001:db8:1:3::1'),
            'two /64s must not collapse into one visitor',
        );
    }

    /**
     * 🛑 The regression this file earned its place with.
     *
     * One client, two spellings a dual-stack listener may hand to PHP, one
     * visitor. Before the mapped-form reduction, the second spelling truncated
     * to `::` — along with every other mapped address on the internet, so the
     * installation reported a single unique visitor per day and looked healthy
     * while doing it.
     */
    public function test_a_dual_stack_client_is_one_visitor_in_either_spelling(): void
    {
        $this->assertSame(
            VisitorHash::truncate('192.0.2.44'),
            VisitorHash::truncate('::ffff:192.0.2.44'),
            'the bare and mapped spellings of one address must be one visitor',
        );

        $this->assertNotSame(
            VisitorHash::truncate('::ffff:192.0.2.44'),
            VisitorHash::truncate('::ffff:198.51.100.44'),
            'two mapped addresses on different /24s must not collapse — the defect was that both became ::',
        );
    }

    /**
     * An IPv4 address and an IPv6 address must never truncate to the same
     * bytes, whatever their numeric value.
     *
     * The packed forms are 4 and 16 bytes, so this holds structurally — which
     * is the point of asserting it: it is a property of using `inet_pton`
     * rather than parsing, and a future version that normalised everything to a
     * string would lose it silently.
     */
    public function test_the_two_families_cannot_collide(): void
    {
        $v4 = VisitorHash::truncate('0.0.0.0');
        $v6 = VisitorHash::truncate('::');

        $this->assertNotNull($v4);
        $this->assertNotNull($v6);
        $this->assertNotSame($v4, $v6);
        $this->assertSame(4, strlen($v4));
        $this->assertSame(16, strlen($v6));
    }
}
