<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Auth\Providers\Drivers\IpAllowlistDriver;
use App\Readers\ReaderResolver;
use App\Serving\IgnoredForwarding;
use App\Support\TrustedProxies;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 🛑 Which addresses in front of the application are DocUp's own, so that
 * `$request->ip()` is the **reader's** address rather than the edge's.
 *
 * ## 🛑 What an unconfigured proxy list costs
 *
 * With no trusted proxies, `$request->ip()` returns `REMOTE_ADDR` — the edge
 * container — while {@see IpAllowlistDriver} and
 * {@see OnlyFromLoopback} both read it believing it to be the client's, as
 * {@see ReaderResolver} says in as many words: "this is the
 * `TrustProxies`-resolved address".
 *
 * So §8.12.17's `ip_allowlist` gate would compare the **edge's** address
 * against the operator's allowlist. Two outcomes, and the second is the
 * dangerous one:
 *
 * 1. The allowlist holds real reader ranges, matches nothing, and the gate
 *    never satisfies. Visible, annoying, safe.
 * 2. The operator debugs it, reads the address out of their logs, allowlists
 *    *that* — and the gate is now satisfied for every reader on the internet.
 *    §8.12.7 keeps a requirement from resting on a gate alone, so the blast
 *    radius is a narrowing that does not narrow rather than public access.
 *    Silently, which is worse.
 *
 * ## 🛑 Why this is a middleware and not `trustProxies()`
 *
 * Laravel's `Middleware::trustProxies(at:)` takes `array|string|null` and not a
 * closure, so the value has to exist while `bootstrap/app.php` is still being
 * assembled — before `.env` is read. An installation that configured this in
 * `.env` rather than in its real environment would have found the setting
 * silently ignored, which is the class of bug this file exists to fix. Reading
 * `config()` per request costs nothing measurable and cannot be wrong.
 *
 * ## 🛑 The header that is NOT trusted is the point
 *
 * `X-Forwarded-Host` is **excluded**, and excluding it is a requirement rather
 * than a preference. §8.9.4:
 *
 * > "The project MUST be resolved **solely** from the TLS server name or `Host`
 * > header plus the path. No request header MUST act as a project, version or
 * > tenant selector, in any environment. This is the GHSA-mp38-vprc-7hf5
 * > class."
 *
 * The project is resolved from `$request->getHost()`. Trusting
 * `X-Forwarded-Host` would let that header select the project — exactly the
 * vulnerability class the requirement names. 🛑 Laravel's and Symfony's default
 * header sets **include** it, so the set here is written out in full rather
 * than defaulted: the safe thing is not the framework's default, and a future
 * `HEADER_X_FORWARDED_ALL` would silently reintroduce it.
 *
 * An architecture test asserts `HEADER_X_FORWARDED_HOST` appears nowhere.
 */
final class TrustEdgeProxies
{
    /**
     * 🛑 The three headers trusted, and no others.
     *
     * `FOR` is what this exists for. `PROTO` is needed because the edge
     * terminates TLS, so without it every generated URL would be `http://` and
     * §9.3.4's cookie `secure` attribute would be dropped. `PORT` travels with
     * `PROTO` and is meaningless without it.
     */
    private const int TRUSTED_HEADERS = Request::HEADER_X_FORWARDED_FOR
        | Request::HEADER_X_FORWARDED_PORT
        | Request::HEADER_X_FORWARDED_PROTO;

    /**
     * Trust forwarding headers from DocUp's own proxies only, so the client address is the reader's.
     *
     * @param  \Closure(Request): Response  $next
     */
    public function handle(Request $request, \Closure $next): Response
    {
        $proxies = self::configured();

        /*
         * 🛑 An empty list is set **explicitly** rather than skipped, and it
         * matters: `setTrustedProxies([])` with a header set still records that
         * nothing is trusted, so a stale value from an earlier request in a
         * worker process cannot survive. Returning early would leave whatever
         * the last request configured — which under FrankenPHP worker mode is a
         * cross-request leak of trust.
         */
        Request::setTrustedProxies($proxies, self::TRUSTED_HEADERS);

        // RM-172: with nothing trusted, notice a proxy whose forwarding is
        // being ignored, so `docup:doctor` can say so.
        if ($proxies === []) {
            IgnoredForwarding::notice($request);
        }

        return $next($request);
    }

    /**
     * The configured proxies: explicit addresses and CIDRs only (§8.9.5).
     *
     * 🛑 `*` and `private` are refused at boot (RM-107, S2-13), and read as
     * "trust nothing" if they appear after boot, by {@see TrustedProxies}.
     * They used to be mapped to the direct peer and to Symfony's private
     * ranges. In the shipped Caddy topology the application is the edge and
     * its ports are published, so `*` trusted the client itself, and any
     * client could set its own address.
     *
     * @return list<string>
     */
    private static function configured(): array
    {
        return TrustedProxies::configured();
    }
}
