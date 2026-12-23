<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Egress;

/**
 * The one outbound HTTP client (§8.3.9).
 *
 * > "The system MUST route every outbound request derived from user-supplied
 * > configuration — repository probing, OIDC discovery, JWKS, SAML metadata,
 * > LDAP hosts, outgoing webhooks — through **one** `HardenedEgressClient`
 * > with a scheme allowlist, resolve-then-pin connection, disabled redirects,
 * > denial of private/loopback/link-local/metadata addresses, a 5-second
 * > timeout and a 256 KiB response cap. One class, sole call site,
 * > architecture-tested."
 *
 * 🛑 The reason the specification asks for one class rather than a convention
 * is the same reason §8.8.2 asks it of `ArtifactIngestor`: a second outbound
 * path is not a duplication bug but an **unvalidated** one. It gets written in
 * a hurry, for a webhook or an avatar fetch, by somebody who did not know this
 * class existed — and it is the one the attacker uses. The architecture test
 * that proves no such path exists is in `tests/Arch/ArchitectureTest.php`.
 *
 * The order of the checks below is itself load-bearing, and it is the order
 * §8.3.9 lists them in:
 *
 *   1. parse, and refuse a URL that embeds a credential;
 *   2. scheme, then port, from the allowlist;
 *   3. resolve, classify **every** address, detect rebinding, pin;
 *   4. connect to the pinned address with the original `Host`;
 *   5. refuse a 3xx rather than following it;
 *   6. stop at the byte cap, mid-transfer.
 *
 * Nothing after step 3 can reach an address step 3 refused, and nothing in
 * step 5 ever becomes a second request.
 */
final readonly class HardenedEgressClient
{
    /**
     * @param  AddressGuard  $guard  resolves the host and pins an allowed address
     *                               before a byte is sent
     * @param  Transport  $transport  sends to the pinned address and nowhere else
     * @param  EgressOptions  $options  the operator's destinations, schemes and limits
     */
    public function __construct(
        private AddressGuard $guard,
        private Transport $transport,
        private EgressOptions $options,
    ) {}

    /**
     * @param  array<string, string>  $headers
     *
     * @throws EgressRefused
     */
    public function get(string $url, array $headers = []): EgressResponse
    {
        return $this->request('GET', $url, $headers);
    }

    /**
     * @param  array<string, string>  $headers
     *
     * @throws EgressRefused
     */
    public function head(string $url, array $headers = []): EgressResponse
    {
        return $this->request('HEAD', $url, $headers);
    }

    /**
     * A POST with an explicit body.
     *
     * 🛑 For ACME, and deliberately here rather than in a
     * second client. RFC 8555 is POST-only — even its reads are "POST-as-GET"
     * with an empty payload — so an installation that had to speak to a
     * certificate authority through a GET-only client would have grown a
     * second outbound path, which §8.3.9 says is "not a duplication bug but
     * an **unvalidated** one".
     *
     * Everything before the wire is unchanged: the same scheme allowlist, the
     * same resolve-then-pin, the same redirect refusal, the same byte cap. A
     * POST is a method, not an exemption.
     *
     * @param  array<string, string>  $headers
     *
     * @throws EgressRefused
     */
    public function post(string $url, string $body, array $headers = []): EgressResponse
    {
        return $this->request('POST', $url, $headers, $body);
    }

    /**
     * @param  array<string, string>  $headers
     *
     * @throws EgressRefused
     */
    public function request(string $method, string $url, array $headers = [], ?string $body = null): EgressResponse
    {
        $parts = $this->parse($url);

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = (string) ($parts['host'] ?? '');

        /*
         * 🛑 Before the scheme check, because a URL carrying a credential is a
         * finding whatever its scheme is, and reporting "bad scheme" for
         * `ftp://user:token@host` would tell the operator to fix the wrong
         * half of a line that has just leaked a token into their clipboard.
         */
        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new EgressRefused(EgressRejection::CredentialsInUrl, $host === '' ? null : $host);
        }

        /*
         * 🛑 Before the empty-host check, and the ordering is the same lesson
         * `RepositoryUrl::parse()` records. `file:///etc/passwd` parses to a
         * scheme and a path with **no host**, so a host check placed first
         * reports `malformed_url` — which refuses the input and loses the
         * finding. The operator is then told to fix a typo rather than that
         * something asked the application to read the local disk.
         */
        if (! $this->options->permitsScheme($scheme)) {
            throw new EgressRefused(
                EgressRejection::SchemeNotAllowed,
                $host === '' ? null : $host,
                ['scheme' => $scheme],
            );
        }

        if ($host === '') {
            throw new EgressRefused(EgressRejection::MalformedUrl);
        }

        $port = isset($parts['port']) ? (int) $parts['port'] : $this->defaultPort($scheme);

        if (! $this->options->permitsPort($port)) {
            throw new EgressRefused(EgressRejection::PortNotAllowed, $host, ['port' => $port]);
        }

        // 🛑 One deadline for the lookups and the transfer (§8.3.9, RM-791 B15-9).
        $started = hrtime(true);

        $inspection = $this->guard->inspect(
            $host,
            $this->options->enforceAddressPolicy,
            /*
             * 🛑 §8.10.14. The operator named this exact hostname
             * in `egress.internal_destinations`, so its private addresses
             * are theirs; loopback, link-local and metadata stay refused.
             * Empty by default, so for every installation that has not
             * declared anything this argument is false and §8.3.9 is
             * unchanged.
             */
            $this->options->permitsPrivateAddress($host),
        );

        if ($inspection->rejection !== null) {
            throw new EgressRefused($inspection->rejection, $host, $inspection->context());
        }

        /*
         * 🛑 The transfer gets what the guard's lookups left of the limit.
         * curl's timeout began only after the guard, which resolves up to
         * three times and twice when the first answer is public, so a name
         * server that never answered held a web thread for many times the
         * limit, and a few at once held the server every tenant shares
         * (RM-791, B15-9). Under a second left is refused without connecting.
         */
        $remaining = $this->options->timeoutSeconds - intdiv(hrtime(true) - $started, 1_000_000_000);

        if ($remaining < 1) {
            throw new EgressRefused(EgressRejection::Timeout, $host, ['stage' => 'resolve']);
        }

        $response = $this->transport->send(
            $method,
            $url,
            $this->hostForPin($host),
            $port,
            (string) $inspection->pinnedAddress,
            $headers,
            $remaining === $this->options->timeoutSeconds ? $this->options : $this->options->withTimeout($remaining),
            $body,
        );

        if ($response->status >= 300 && $response->status < 400 && $response->header('location') !== null) {
            /*
             * 🛑 The target is recorded and never fetched. §8.3.9 says
             * redirects are disabled, and the reason it is a refusal rather
             * than "follow it and re-check" is that re-validation after the
             * fact is the shape of every SSRF bypass: the second request is
             * made by a layer that has forgotten the first one's constraints.
             *
             * `location` is recorded as the host only. The full Location is
             * attacker-controlled and heads for a log.
             */
            throw new EgressRefused(EgressRejection::RedirectRefused, $host, [
                'status' => $response->status,
                'location_host' => $this->hostOf((string) $response->header('location')),
            ]);
        }

        return $response;
    }

    /**
     * @return array<string, int|string>
     *
     * @throws EgressRefused
     */
    private function parse(string $url): array
    {
        /*
         * A control character or whitespace anywhere in the URL is refused
         * before parsing. `parse_url` tolerates several of them and PHP's own
         * HTTP stack has historically disagreed with it about where the host
         * ends — which is request smuggling, with the attacker choosing the
         * host.
         */
        if (preg_match('/[\x00-\x20\x7f]/', $url) === 1) {
            throw new EgressRefused(EgressRejection::MalformedUrl);
        }

        $parts = parse_url($url);

        if ($parts === false || ! isset($parts['scheme'])) {
            throw new EgressRefused(EgressRejection::MalformedUrl);
        }

        /*
         * 🛑 A host is letters, digits, dots and hyphens, or a bracketed IPv6
         * literal, and nothing else (RM-579). libcurl percent-decodes a host
         * and turns a non-ASCII one into punycode before it looks in its DNS
         * cache, so `a%2eb.attacker.example` was pinned under one name and
         * looked up under another: the pin never matched, and curl resolved
         * the decoded name itself, to any address. An internationalised name
         * is written in its ASCII (`xn--`) form.
         */
        if (isset($parts['host']) && ! self::isPlainHost($parts['host'])) {
            throw new EgressRefused(EgressRejection::MalformedUrl, null, ['host' => 'not_plain']);
        }

        return $parts;
    }

    /** Whether a URL's host is one libcurl will use exactly as it is written. */
    public static function isPlainHost(string $host): bool
    {
        // Underscores too: not a hostname's, but some internal names have them, and curl takes them as they are.
        return preg_match('/^(?:[A-Za-z0-9_](?:[A-Za-z0-9_-]*[A-Za-z0-9_])?)(?:\.[A-Za-z0-9_](?:[A-Za-z0-9_-]*[A-Za-z0-9_])?)*\.?$/', $host) === 1
            || preg_match('/^\[[0-9A-Fa-f:.]+\]$/', $host) === 1;
    }

    private function defaultPort(string $scheme): int
    {
        return $scheme === 'http' ? 80 : 443;
    }

    /** `CURLOPT_RESOLVE` wants the IPv6 host bracketed, exactly as the URL has it. */
    private function hostForPin(string $host): string
    {
        return str_contains($host, ':') && ! str_starts_with($host, '[') ? '['.$host.']' : $host;
    }

    /** The host of an untrusted `Location`, or null when it has none. */
    private function hostOf(string $location): ?string
    {
        $host = parse_url($location, PHP_URL_HOST);

        return is_string($host) ? $host : null;
    }
}
