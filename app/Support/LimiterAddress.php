<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Support;

use App\Analytics\VisitorHash;

/**
 * The part of a client address a per-address limiter counts (§8.11.8, §9.3.5).
 *
 * 🛑 An IPv6 address counts as its /64 (RM-626). An ordinary IPv6 connection
 * comes with a whole /64, so one machine can take a new source address for
 * every request; counted one address at a time, no budget ever filled, and a
 * 404 flood or a run of password-reset mail went unslowed. A /64 is the
 * smallest block a network hands one subscriber, so two customers do not
 * share one. IPv4 is counted as it is: a NAT already puts many people behind
 * one address, and widening that would lock out offices.
 *
 * {@see VisitorHash} truncates the same way for a different
 * reason, privacy, and to /24 for IPv4; this does not, because a limiter
 * needs to tell apart the people a NAT does not already merge.
 */
final class LimiterAddress
{
    /**
     * The limiter's view of an address: IPv4 unchanged, IPv6 as `prefix::/64`.
     * Anything that is not an address is returned as it came, so a limiter
     * keyed on it still counts it.
     */
    public static function of(?string $address): string
    {
        $address = (string) $address;
        $packed = @inet_pton($address);

        if (! is_string($packed) || strlen($packed) !== 16) {
            return $address;
        }

        $prefix = inet_ntop(substr($packed, 0, 8).str_repeat("\0", 8));

        return (is_string($prefix) ? $prefix : $address).'/64';
    }
}
