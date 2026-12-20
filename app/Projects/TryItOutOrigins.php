<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Projects;

use App\Support\Origins;
use Illuminate\Support\Facades\DB;

/**
 * 🛑 §8.23.7's "Try it out" allowlist, validated.
 *
 * > "A project administrator MAY enable it per reference, with an allowlist
 * > of at most ten exact `https://` origins that become that page's
 * > `connect-src` additions. 🛑 The allowlist is server-side state. It is
 * > never read from the document's `servers`, which an author controls …
 * > and it MUST refuse the installation's own origins: the dashboard host
 * > and every documentation and asset host."
 *
 * Each origin becomes part of a Content-Security-Policy, so the grammar is
 * strict and the value is written back in one canonical form:
 * `https://host` or `https://host:port`, lower-case, nothing after it. Why
 * the installation's own hosts are refused: "Try it out" sends requests from
 * the reader's browser, and a call to the dashboard or another documentation
 * host would carry the reader's cookies there from a page an author wrote.
 */
final readonly class TryItOutOrigins
{
    /** §8.23.7's ceiling. */
    public const int MAX = 10;

    /** @param  list<string>  $origins  canonical, unique, in the order given */
    private function __construct(public array $origins) {}

    /**
     * Validate an allowlist, or say what is wrong with each entry.
     *
     * @param  list<mixed>  $values
     *
     * @throws \InvalidArgumentException naming every refused entry and why
     */
    public static function from(array $values): self
    {
        $origins = [];
        $refused = [];

        foreach ($values as $value) {
            $reason = null;
            $origin = is_string($value) ? self::canonical(trim($value), $reason) : null;

            if ($origin === null) {
                $refused[] = (is_string($value) ? $value : gettype($value)).': '.($reason ?? 'not a string');

                continue;
            }

            if (self::isInstallations($origin)) {
                $refused[] = $value.": this installation's own address, which Try it out may never call";

                continue;
            }

            $origins[$origin] = true;
        }

        if (count($origins) > self::MAX) {
            $refused[] = 'at most '.self::MAX.' origins';
        }

        if ($refused !== []) {
            throw new \InvalidArgumentException(implode('; ', $refused));
        }

        return new self(array_keys($origins));
    }

    /** `https://host[:port]`, or null with the reason. */
    private static function canonical(string $value, ?string &$reason): ?string
    {
        $parts = parse_url($value);

        if ($parts === false || ($parts['scheme'] ?? null) === null || ($parts['host'] ?? null) === null) {
            $reason = 'not an absolute address';

            return null;
        }

        if (strtolower($parts['scheme']) !== 'https') {
            $reason = 'only https:// is allowed';

            return null;
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            $reason = 'an address may not carry a user name or password';

            return null;
        }

        if (($parts['path'] ?? '/') !== '/' || isset($parts['query']) || isset($parts['fragment'])) {
            $reason = 'an origin is a scheme and a host, with no path';

            return null;
        }

        $host = strtolower($parts['host']);

        if (str_contains($host, '*')) {
            $reason = 'no wildcards';

            return null;
        }

        if (filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) !== false) {
            $reason = 'a host name, not an IP address';

            return null;
        }

        if (preg_match('/^(?=.{1,253}$)([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9-]{2,63}$/', $host) !== 1) {
            $reason = 'not a valid host name';

            return null;
        }

        $port = $parts['port'] ?? null;

        return 'https://'.$host.($port === null || $port === 443 ? '' : ':'.$port);
    }

    /** The dashboard, a documentation host, a preview host or the asset host. */
    private static function isInstallations(string $origin): bool
    {
        $host = (string) parse_url($origin, PHP_URL_HOST);
        $configured = config('docup.origins');
        $configured = is_array($configured) ? $configured : [];

        foreach (['app', 'assets'] as $exact) {
            if (is_string($configured[$exact] ?? null) && $host === Origins::normalise($configured[$exact])) {
                return true;
            }
        }

        // Every default subdomain lives under these apexes.
        foreach (['docs', 'preview'] as $apex) {
            $value = $configured[$apex] ?? null;

            if (is_string($value) && $value !== '') {
                $apexHost = Origins::normalise($value);

                if ($host === $apexHost || str_ends_with($host, '.'.$apexHost)) {
                    return true;
                }
            }
        }

        // A verified custom domain serves documentation too.
        return DB::table('domains')->where('host', $host)->exists();
    }
}
