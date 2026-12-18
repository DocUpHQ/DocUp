<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\TrustedProxies;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * 🛑 §8.10.18's HTTPS redirect, for the one request the edge hands on instead of redirecting:
 * plaintext that carries `X-Forwarded-Proto` (RM-311).
 *
 * ## Why the edge hands these on
 *
 * The Caddy edge redirects every plaintext request on a configured hostname to
 * HTTPS before PHP runs (`deploy/Caddyfile`, `@insecure`). Behind a TLS
 * terminator, such as a load balancer, an ingress or a tunnel, that sends plain
 * HTTP to port 80, the redirect sent the reader back through the terminator,
 * which sent plain HTTP again: a loop, on every page. `docs/operator/docs/tls.md`
 * offered that shape and it could not work.
 *
 * Caddy cannot tell a terminator from a client that sets the header itself: the
 * trusted-proxy list is the application's setting (`DOCUP_TRUSTED_PROXIES`),
 * and `EdgeTlsPolicyTest` forbids reading configuration inside the redirect's
 * matcher, so that the redirect has no off switch. So the edge passes a request
 * carrying the header to PHP, and this decides it with the application's own
 * list.
 *
 * ## 🛑 What keeps the redirect from being switched off by a header
 *
 * The request is served only when its direct peer is in the trusted-proxy list
 * **and** the forwarded protocol is HTTPS. A client on the internet that sends
 * `X-Forwarded-Proto: https` over plaintext is not a trusted peer, so it is
 * redirected exactly as the edge would have redirected it (abuse corpus
 * `header-010`).
 *
 * This reads the list itself rather than `$request->isSecure()`, because it is
 * global and runs before {@see TrustEdgeProxies}, which only some route groups
 * carry. The asset host's routes carry none, and they are served too.
 *
 * The exemptions are the edge's, for the edge's reasons: `.localhost` and the
 * loopback names are never public, an ACME http-01 validation reaches a name
 * that has no certificate yet, and a health check that followed a redirect into
 * TLS would report a working installation as down.
 */
final class RedirectForwardedPlaintext
{
    /** Values Symfony reads as HTTPS in the first `X-Forwarded-Proto` entry. */
    private const array SECURE = ['https', 'on', 'ssl', '1'];

    /** Hostnames the edge never redirects, for the reasons in the class comment. */
    private const array LOOPBACK = ['localhost', '127.0.0.1', '::1', '[::1]'];

    /** Paths that answer on plaintext whatever the host, as at the edge. */
    private const array EXEMPT_PREFIXES = ['/.well-known/acme-challenge/', '/_/edge/'];

    /**
     * Redirect a forwarded plaintext request to HTTPS unless a trusted proxy says the reader used HTTPS.
     *
     * @param  \Closure(Request): Response  $next
     *
     * @throws \InvalidArgumentException when `DOCUP_TRUSTED_PROXIES` holds an entry
     *                                   boot would also have refused
     */
    public function handle(Request $request, \Closure $next): Response
    {
        // Without the header the edge has already redirected anything that needed it.
        if (! $request->headers->has('X-Forwarded-Proto') || self::exempt($request)) {
            return $next($request);
        }

        if (self::fromTrustedTerminator($request)) {
            return $next($request);
        }

        // 308, as at the edge: it keeps the method and the body.
        return new RedirectResponse('https://'.$request->getHost().$request->getRequestUri(), 308);
    }

    /** Whether the direct peer is a trusted proxy that says the reader used HTTPS. */
    private static function fromTrustedTerminator(Request $request): bool
    {
        // A request that arrived on the TLS listener is HTTPS whatever it says.
        if ($request->server->get('HTTPS') === 'on') {
            return true;
        }

        $proxies = TrustedProxies::configured();
        $peer = $request->server->get('REMOTE_ADDR');

        if ($proxies === [] || ! is_string($peer) || ! IpUtils::checkIp($peer, $proxies)) {
            return false;
        }

        $first = explode(',', (string) $request->headers->get('X-Forwarded-Proto'))[0];

        return in_array(strtolower(trim($first)), self::SECURE, true);
    }

    /** The edge's own exemptions: never-public hosts, ACME validation, the edge's endpoints and the health check. */
    private static function exempt(Request $request): bool
    {
        $host = strtolower($request->getHost());

        if (str_ends_with($host, '.localhost') || in_array($host, self::LOOPBACK, true)) {
            return true;
        }

        $path = $request->getPathInfo();

        if ($path === '/_/health') {
            return true;
        }

        foreach (self::EXEMPT_PREFIXES as $prefix) {
            if (str_starts_with($path, $prefix)) {
                return true;
            }
        }

        return false;
    }
}
