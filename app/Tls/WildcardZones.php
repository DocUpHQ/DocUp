<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Tls;

/**
 * §8.10.10's own zones, and why nothing inside them is ever issued per host.
 *
 * > "🛑 Certificates for the installation's own wildcard zones MUST be
 * > obtained by a **single DNS-01 wildcard by default**, so creating a
 * > project consumes zero issuances. Per-host HTTP-01 as the default is
 * > rejected: Let's Encrypt's 50-new-certificates-per-registered-domain-per-7-days
 * > ceiling is global across accounts, so bootstrapping 500 projects under
 * > one apex would take roughly eleven weeks."
 *
 * 🛑 The arithmetic is the whole requirement, so it is worth restating where
 * somebody might weaken it: **50 per 7 days is per registered domain, not
 * per account**, so a second ACME account buys nothing, and every project's
 * default subdomain lives under one apex. 500 projects ÷ 50 per week is ten
 * weeks of bootstrap during which most projects have no HTTPS. One wildcard
 * for `*.docs.example.com` costs one issuance for all of them, for ever.
 *
 * 🛑 The corollary §8.10.11 asks this class for: a hostname inside an own
 * zone is **refused** on-demand issuance. Permitting it would mean the proxy
 * quietly issuing per-host certificates for names the wildcard already
 * covers, which is exactly the eleven weeks this requirement exists to avoid
 * — and it would happen silently, because each individual issuance succeeds.
 *
 * The wildcard itself is DNS-01 and therefore needs a credential that can
 * rewrite the operator's DNS, which DocUp does not hold (§8.10.10, amended).
 * {@see WildcardExpiry} warns before it expires. The operator obtains it (`certbot --manual`,
 * `lego`, their DNS provider's console, or whatever their organisation
 * already uses) and uploads it through §8.10.14's third source, under each of
 * {@see self::certificateNames()} with `docup:tls:certificate`. That is a
 * documented operator step, not a gap: an installation with one wildcard to
 * renew every sixty days is a different operational problem from one with
 * two thousand.
 */
final class WildcardZones
{
    /**
     * The apexes this installation serves its own names under.
     *
     * @return list<string>
     */
    public static function all(): array
    {
        $zones = [];

        foreach (['docs', 'preview', 'assets', 'app'] as $key) {
            $host = self::host($key);

            if ($host !== null && ! in_array($host, $zones, true)) {
                $zones[] = $host;
            }
        }

        return $zones;
    }

    /** The hostname one origin is configured with, or null when it has none. */
    private static function host(string $key): ?string
    {
        $origin = config('docup.origins.'.$key);

        if (! is_string($origin) || $origin === '') {
            return null;
        }

        $host = parse_url($origin, PHP_URL_HOST);
        $host = strtolower(trim(is_string($host) ? $host : $origin, '.'));

        return $host === '' ? null : $host;
    }

    /**
     * A name to handshake with for each zone, by the name its certificate
     * carries.
     *
     * The documentation and preview zones are asked under a label nobody
     * created, so only the wildcard can answer: a name in use might hold a
     * certificate of its own. The dashboard and the assets are one host each.
     * A `.localhost` zone is a development one, and has no certificate an
     * operator must renew.
     *
     * @return array<string, string>
     */
    public static function probeHosts(): array
    {
        $hosts = [];

        foreach (['app' => false, 'docs' => true, 'preview' => true, 'assets' => false] as $key => $wildcard) {
            $zone = self::host($key);

            if ($zone === null || $zone === 'localhost' || str_ends_with($zone, '.localhost')) {
                continue;
            }

            $hosts[$wildcard ? '*.'.$zone : $zone] = $wildcard ? 'docup-certificate-check.'.$zone : $zone;
        }

        return $hosts;
    }

    /**
     * Every name the installation's own certificates are imported under.
     *
     * The dashboard and the assets are one host each. The documentation and
     * preview apexes are two names each: the apex itself, and the wildcard
     * for every project under it. None of them belongs to an organisation,
     * so none has a row in `domains` to import a certificate against.
     *
     * @return list<string>
     */
    public static function certificateNames(): array
    {
        $names = [];

        foreach (['app' => false, 'docs' => true, 'preview' => true, 'assets' => false] as $key => $wildcard) {
            $zone = self::host($key);

            if ($zone === null) {
                continue;
            }

            $names[] = $zone;

            if ($wildcard) {
                $names[] = '*.'.$zone;
            }
        }

        return array_values(array_unique($names));
    }

    /**
     * The wildcard that covers a project's or preview's own address, or null.
     *
     * 🛑 The documentation and preview apexes only, and one label deep. A
     * customer's custom domain must never be answered with a certificate
     * somebody imported for the installation.
     */
    public static function wildcardFor(string $host): ?string
    {
        $host = strtolower(trim($host, '.'));

        foreach (['docs', 'preview'] as $key) {
            $zone = self::host($key);

            if ($zone === null || ! str_ends_with($host, '.'.$zone)) {
                continue;
            }

            $label = substr($host, 0, -strlen($zone) - 1);

            if ($label !== '' && ! str_contains($label, '.')) {
                return '*.'.$zone;
            }
        }

        return null;
    }

    /**
     * Whether a hostname is covered by a wildcard this installation holds.
     *
     * 🛑 One label, like a real wildcard (RFC 6125 §6.4.3). `*.docs.example.com`
     * covers `project.docs.example.com` and does **not** cover
     * `a.project.docs.example.com` — and the apex itself is covered too,
     * because the operator's certificate carries both names and because an
     * installation that issued per-host for its own apex would be issuing
     * for the one name it is certain to already have.
     */
    public static function covers(string $host): bool
    {
        $host = strtolower(trim($host, '.'));

        foreach (self::all() as $zone) {
            if ($host === $zone) {
                return true;
            }

            if (str_ends_with($host, '.'.$zone)) {
                $label = substr($host, 0, -strlen($zone) - 1);

                if ($label !== '' && ! str_contains($label, '.')) {
                    return true;
                }
            }
        }

        return false;
    }
}
