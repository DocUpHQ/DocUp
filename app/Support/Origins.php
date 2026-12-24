<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Support;

/**
 * The origin separation invariant (SPEC 8.1.4, 8.1.5).
 *
 * 🛑 Built documentation is attacker-controlled HTML and JavaScript by design:
 * Sphinx evaluates conf.py as Python and build.commands is a shell. On a shared
 * registrable domain that JavaScript can toss cookies at the dashboard,
 * Clear-Site-Data spans every tenant on the domain, and Laravel's TrustHosts
 * default trusts subdomains of APP_URL. There is no safe configuration in that
 * shape, so the application refuses to boot rather than pretend.
 *
 * The sole exception is DOCUP_UNSAFE_SINGLE_ORIGIN (SPEC 8.1.5), which trades
 * the invariant for a mechanically degraded mode: every project forced public,
 * private sharing and tenant CSS disabled, and an audited acknowledgement.
 * A hard refusal with no escape hatch loses the evaluator and invites operators
 * to patch the check out of the source, which is strictly worse.
 */
final class Origins
{
    /**
     * Multi-label public suffixes that a naive "last two labels" rule gets wrong.
     *
     * This is a deliberately small list, not a Public Suffix List implementation.
     * Getting it wrong is safe in one direction only: treating two genuinely
     * different registrable domains as the same would refuse a valid boot
     * (annoying, visible, reported), whereas treating one domain as two would
     * silently permit the shared-origin shape this class exists to prevent. The
     * list therefore errs toward finding MORE separation-relevant labels.
     *
     * 🛑 A wrong refusal is not "reported" by anything else: it happens at boot,
     * before `docup:doctor` can run (RM-669). So the refusal itself says when
     * the shared value looks like a country's public suffix this list lacks,
     * and names `DOCUP_PUBLIC_SUFFIXES`, which adds one ({@see self::DECLARABLE_SUFFIX}).
     *
     * @var list<string>
     */
    private const MULTI_LABEL_SUFFIXES = [
        'co.uk', 'org.uk', 'me.uk', 'ac.uk', 'gov.uk', 'net.uk', 'sch.uk',
        'com.au', 'net.au', 'org.au', 'edu.au', 'gov.au',
        'co.nz', 'net.nz', 'org.nz', 'govt.nz',
        'co.za', 'org.za', 'net.za',
        'com.br', 'com.mx', 'com.ar', 'com.sg', 'com.hk', 'com.tr', 'com.cn',
        'co.jp', 'or.jp', 'ne.jp', 'go.jp',
        'co.in', 'net.in', 'org.in', 'gov.in',
        'github.io', 'gitlab.io', 'pages.dev', 'workers.dev', 'netlify.app',
        'vercel.app', 'readthedocs.io', 'readthedocs.build',
    ];

    /**
     * 🛑 The only shape of `DOCUP_PUBLIC_SUFFIXES` entry the origin check
     * honours: a generic second label under a two-letter country code,
     * `com.pl`, `co.kr`. Honouring any entry would make the setting a quieter
     * DOCUP_UNSAFE_SINGLE_ORIGIN: declaring `acme.com` would make
     * `app.acme.com` and `docs.acme.com` two registrable domains here while
     * every browser still shares cookies between them.
     */
    public const string DECLARABLE_SUFFIX = '/^(ac|biz|co|com|edu|firm|gen|go|gob|gov|ind|info|ltd|mil|ne|net|nom|or|org|plc|web)\.[a-z]{2}$/';

    /**
     * The multi-label suffixes in force: the list above, and those of the
     * operator's `DOCUP_PUBLIC_SUFFIXES` (config/tls.php, shared with the
     * issuance budget) that have {@see self::DECLARABLE_SUFFIX}'s shape. Any
     * other entry is left to the budget and ignored here, so it cannot split
     * one registrable domain in two.
     *
     * @return list<string>
     */
    public static function suffixes(): array
    {
        $declared = config('tls.public_suffixes');
        $countries = [];

        foreach (is_array($declared) ? $declared : [] as $suffix) {
            $suffix = is_string($suffix) ? strtolower(trim($suffix)) : '';

            if (preg_match(self::DECLARABLE_SUFFIX, $suffix) === 1) {
                $countries[] = $suffix;
            }
        }

        return [...self::MULTI_LABEL_SUFFIXES, ...$countries];
    }

    /**
     * The registrable domain (eTLD+1) for a host.
     *
     * Returns the host unchanged when it has too few labels to reduce, which
     * covers `localhost` and bare container names in development.
     */
    public static function registrable(string $host): string
    {
        $host = self::normalise($host);

        if ($host === '' || filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return $host;
        }

        $labels = explode('.', $host);
        $count = count($labels);

        if ($count < 2) {
            return $host;
        }

        $lastTwo = implode('.', array_slice($labels, -2));

        if (in_array($lastTwo, self::suffixes(), true) && $count >= 3) {
            return implode('.', array_slice($labels, -3));
        }

        return $lastTwo;
    }

    /** Lowercase, strip any scheme, port, path, userinfo and trailing dot. */
    public static function normalise(string $host): string
    {
        $host = trim($host);

        if (str_contains($host, '//')) {
            $host = (string) parse_url($host, PHP_URL_HOST);
        }

        $host = strtolower($host);
        $host = preg_replace('#[/?].*$#', '', $host) ?? $host;
        $host = preg_replace('#^.*@#', '', $host) ?? $host;
        $host = preg_replace('#:\d+$#', '', $host) ?? $host;

        return rtrim($host, '.');
    }

    /**
     * The dashboard's address: `APP_URL`, or the one `DOCUP_APP_HOST` implies.
     *
     * RM-387. An email, a command and a passkey take the dashboard's address
     * from `APP_URL`, and the hostname is already in `DOCUP_APP_HOST`. While
     * the two were separate settings and the first shipped as localhost, a real
     * installation invited people to `https://localhost:8000/…`. So a blank
     * `APP_URL` follows the hostname, and one that is set still wins.
     *
     * A `.localhost` name is a trial, which has no certificate and answers on
     * the port Compose publishes. Every other host is served over HTTPS
     * (§8.10): on 443, or by the proxy in front.
     *
     * @param  mixed  $configured  `APP_URL`, as the environment holds it
     * @param  mixed  $host  `DOCUP_APP_HOST`
     * @param  mixed  $port  `DOCUP_HTTP_PORT`, read for a trial only
     */
    public static function dashboardUrl(mixed $configured, mixed $host, mixed $port = null): string
    {
        if (is_string($configured) && trim($configured) !== '') {
            return rtrim(trim($configured), '/');
        }

        $host = is_string($host) ? self::normalise($host) : '';

        if ($host === '') {
            return 'http://localhost';
        }

        if (! self::isLoopbackName($host)) {
            return 'https://'.$host;
        }

        // Compose also takes `127.0.0.1:8080`, which publishes to one interface.
        $port = is_scalar($port) ? (int) preg_replace('/^.*:/', '', (string) $port) : 0;

        return 'http://'.$host.(in_array($port, [0, 80], true) ? '' : ':'.$port);
    }

    /** Whether two hosts have the same registrable domain (eTLD+1). */
    public static function shareRegistrableDomain(string $a, string $b): bool
    {
        $a = self::registrable($a);
        $b = self::registrable($b);

        return $a !== '' && $a === $b;
    }

    /**
     * Whether a host is a loopback name (S2-03).
     *
     * RFC 6761 reserves `localhost` and every name under it for the loopback,
     * so a page served there reaches only the machine it runs on. That is the
     * one place debug mode's error pages may appear.
     */
    public static function isLoopbackName(string $host): bool
    {
        $host = self::normalise($host);

        return $host === 'localhost' || str_ends_with($host, '.localhost');
    }

    /**
     * 🛑 Refuse debug mode on any origin another machine can reach
     * (S2-03).
     *
     * Laravel's debug exception page renders the stack, the SQL with its
     * bindings and every inbound header, the requester's `Cookie` included, to
     * whoever made the request fail. The shipped `.env.example` had it on, and
     * the documented install copies that file and edits only the hosts, so a
     * public installation inherited it. Refused at boot rather than reported,
     * because the documentation origin answers anyone.
     *
     * @param  list<string|null>  $origins  the configured origins; an unset one
     *                                      is skipped
     *
     * @throws \RuntimeException when debug is on and an origin is not a
     *                           `.localhost` name
     */
    public static function assertDebugIsLocal(bool $debug, array $origins): void
    {
        if (! $debug) {
            return;
        }

        foreach ($origins as $origin) {
            if ($origin === null || trim($origin) === '' || self::isLoopbackName($origin)) {
                continue;
            }

            throw new \RuntimeException(sprintf(
                'APP_DEBUG is true and %s is not a .localhost name. Debug mode shows stack traces, '
                .'SQL and request headers, including the session cookie, to anyone who can make a '
                .'request fail. Set APP_DEBUG=false; debug mode is for a .localhost installation only.',
                self::normalise($origin),
            ));
        }
    }

    /**
     * Assert the invariant, or throw.
     *
     * @throws \RuntimeException when the dashboard and documentation origins share
     *                           a registrable domain and the unsafe flag is unset
     */
    public static function assert(?string $app, ?string $docs, ?string $preview, bool $unsafeSingleOrigin): void
    {
        if ($unsafeSingleOrigin) {
            return;   // SPEC 8.1.5: degraded mode, asserted elsewhere and audited
        }

        if ($app === null || $app === '' || $docs === null || $docs === '') {
            throw new \RuntimeException(
                'DOCUP_APP_HOST and DOCUP_DOCS_APEX must both be set (SPEC 8.1.4). '
                .'Set DOCUP_UNSAFE_SINGLE_ORIGIN=true only if you accept the degraded, '
                .'public-only mode described in SPEC 8.1.5.'
            );
        }

        if (self::shareRegistrableDomain($app, $docs)) {
            $shared = self::registrable($app);

            // RM-669: a value that is itself a country's public suffix is DocUp's gap, not the operator's.
            $unknownSuffix = preg_match(self::DECLARABLE_SUFFIX, $shared) === 1
                ? sprintf(
                    ' "%1$s" looks like a public suffix DocUp does not know. If it is one, so that your two '
                    .'hosts are under different domains you registered, declare it with '
                    .'DOCUP_PUBLIC_SUFFIXES=%1$s.',
                    $shared,
                )
                : '';

            throw new \RuntimeException(sprintf(
                'The dashboard (%s) and documentation (%s) origins share the registrable '
                .'domain "%s". Built documentation is attacker-controlled JavaScript, so a '
                .'shared registrable domain lets it reach the dashboard session (SPEC 8.1.4).%s '
                .'Use two distinct registrable domains, or set '
                .'DOCUP_UNSAFE_SINGLE_ORIGIN=true to accept the degraded public-only mode '
                .'(SPEC 8.1.5).',
                self::normalise($app),
                self::normalise($docs),
                $shared,
                $unknownSuffix,
            ));
        }

        // Previews are optional: SPEC 8.1.4 says they auto-disable rather than
        // fail when unconfigured. But a preview origin that collides is a
        // misconfiguration, not a degradation, so it is still fatal.
        if ($preview !== null && $preview !== '') {
            foreach (['dashboard' => $app, 'documentation' => $docs] as $label => $other) {
                if (self::shareRegistrableDomain($preview, $other)) {
                    throw new \RuntimeException(sprintf(
                        'The pull-request preview origin (%s) shares the registrable domain '
                        .'"%s" with the %s origin. Previews serve untrusted fork output and '
                        .'need their own registrable domain (SPEC 8.1.4, 8.20.1). Unset '
                        .'DOCUP_PREVIEW_APEX to disable previews instead.',
                        self::normalise($preview),
                        self::registrable($preview),
                        $label,
                    ));
                }
            }
        }
    }

    /** True when previews are available: a third distinct registrable domain. */
    public static function previewsEnabled(): bool
    {
        $preview = config('docup.origins.preview');

        return is_string($preview) && $preview !== '';
    }
}
