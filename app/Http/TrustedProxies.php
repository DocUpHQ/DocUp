<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http;

use App\Http\Middleware\TrustEdgeProxies;

/**
 * 🛑 §8.9.5: "`TrustProxies` MUST be explicit CIDRs with a boot check
 * rejecting `*`" (RM-107, S2-13).
 *
 * The one reading of `docup.edge.trusted_proxies`, for the boot check in the
 * application's service provider, for {@see TrustEdgeProxies} and for the
 * identity drivers' probes, so the three cannot disagree about what is
 * trusted.
 *
 * `*` and `private` used to be accepted. In the shipped Caddy topology the
 * application IS the edge and its ports are published, so `*` trusted the
 * client itself: any client could write its own `X-Forwarded-For` and choose
 * `$request->ip()`, past `ip_allowlist` gates, the penalty box and every
 * per-address limit. `private` does the same for any client on a private
 * network. A `/0` is `*` written as a CIDR, and is refused with it.
 */
final class TrustedProxies
{
    /** Spellings that trust a class of address rather than a named one. */
    private const array REFUSED = ['*', 'private', 'private_subnets', 'remote_addr'];

    /**
     * The configured proxies, as a list of addresses and CIDRs.
     *
     * @return list<string> empty when nothing is trusted
     *
     * @throws \InvalidArgumentException when an entry is a wildcard, a `/0`, or
     *                                   not an IPv4 or IPv6 address or CIDR
     */
    public static function parse(mixed $configured): array
    {
        if ($configured === null || $configured === '') {
            return [];
        }

        if (! is_string($configured)) {
            throw new \InvalidArgumentException('DOCUP_TRUSTED_PROXIES must be a comma-separated list of addresses or CIDRs');
        }

        $entries = array_values(array_filter(
            array_map(trim(...), explode(',', $configured)),
            static fn (string $entry): bool => $entry !== '',
        ));

        foreach ($entries as $entry) {
            self::assertExplicit($entry);
        }

        return $entries;
    }

    /**
     * The configured proxies, or none when the setting is refused.
     *
     * For the request path. Boot has already refused a bad value, so a
     * refusal here means the configuration changed after boot, as a test
     * does; trusting nothing is the safe reading of a value that was refused.
     *
     * @return list<string>
     */
    public static function configured(): array
    {
        try {
            return self::parse(config('docup.edge.trusted_proxies'));
        } catch (\InvalidArgumentException) {
            return [];
        }
    }

    /** @throws \InvalidArgumentException */
    private static function assertExplicit(string $entry): void
    {
        if (in_array(strtolower($entry), self::REFUSED, true)) {
            throw new \InvalidArgumentException(
                'DOCUP_TRUSTED_PROXIES may not be `'.$entry.'` (§8.9.5): name the proxy\'s own address or CIDR. '
                .'A wildcard lets any client that can reach the application choose its own address.'
            );
        }

        [$address, $prefix] = array_pad(explode('/', $entry, 2), 2, null);

        $family = match (true) {
            filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false => 32,
            filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false => 128,
            default => 0,
        };

        if ($family === 0) {
            throw new \InvalidArgumentException('DOCUP_TRUSTED_PROXIES entry `'.$entry.'` is not an IP address or CIDR');
        }

        if ($prefix === null) {
            return;
        }

        if (preg_match('/^\d{1,3}$/', $prefix) !== 1 || (int) $prefix > $family) {
            throw new \InvalidArgumentException('DOCUP_TRUSTED_PROXIES entry `'.$entry.'` has an invalid prefix length');
        }

        if ((int) $prefix === 0) {
            throw new \InvalidArgumentException(
                'DOCUP_TRUSTED_PROXIES may not be `'.$entry.'` (§8.9.5): a /0 trusts every address, which is `*` by another name.'
            );
        }
    }
}
