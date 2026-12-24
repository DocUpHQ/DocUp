<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Branding\ThemeAssets;
use App\Logging\BrowserErrorReporting;
use App\Serving\DocumentationPolicy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\Response;

/**
 * 🛑 §8.14.16's dashboard Content-Security-Policy, anti-framing and HSTS
 * (D1-02 and S2-21).
 *
 * > "Dashboard CSP MUST be nonce-based with no `unsafe-inline`, and
 * > `frame-ancestors 'none'`."
 *
 * Without them the dashboard's admin actions could be framed
 * (clickjacking), and nothing would limit what an injected script could
 * load. `SameSite=Lax` does not help against a frame
 * on the same site, and on §8.1.5's single-origin installation the
 * documentation, which is attacker-authored, is the same site.
 *
 * On the `web` group and the API group only. The documentation has its own
 * policy ({@see DocumentationPolicy}), and a dashboard policy
 * on a documentation response would break every page a project publishes.
 *
 * 🛑 **Nonce-based, no `unsafe-inline`, for scripts and styles alike.** Vite
 * stamps the nonce on every tag it renders. The dashboard has no inline
 * script and no `style="..."` markup; its one bound style (`Analytics.vue`) is
 * applied through the CSSOM, which a CSP does not govern. Its one `<style>`
 * element, the signed-out front page's, carries the nonce (RM-625). A Blade
 * view that adds inline markup without it will be refused by the browser,
 * which is the point.
 *
 * 🛑 `X-Frame-Options: DENY` beside `frame-ancestors 'none'`: an older browser
 * that ignores the CSP directive still honours the header.
 *
 * 🛑 No `form-action`. It does not fall back to `default-src`, and browsers
 * apply it to the redirect after a submission, so `'self'` would refuse the
 * hop from the dashboard's sign-in form to an identity provider.
 *
 * 🛑 HSTS (S2-21): a year, **without** `includeSubDomains` or `preload`. Those
 * would bind hostnames under the dashboard origin that this installation does
 * not own; §8.10.19 refuses them on any shared apex for the same reason. Only
 * on a secure request: a browser ignores the header over plain HTTP, and
 * sending it there would only mislead whoever reads the response.
 */
final class DashboardSecurityHeaders
{
    /** One year, the common floor for HSTS and the preload list's minimum. */
    public const int HSTS_MAX_AGE = 31_536_000;

    /**
     * Mint the request's nonce, then set the headers on the response.
     *
     * @param  \Closure(Request): Response  $next
     */
    public function handle(Request $request, \Closure $next): Response
    {
        // Before the view renders: @vite reads the nonce while it writes tags.
        Vite::useCspNonce();

        $response = $next($request);

        $response->headers->set('Content-Security-Policy', self::policy((string) Vite::cspNonce()));
        $response->headers->set('X-Frame-Options', 'DENY');

        /*
         * RM-717 (ASVS V3.4.5): a dashboard URL can name an organisation, a
         * project and a search, so another site is told the origin and no
         * more. A response that carries a token has set `no-referrer` itself,
         * and that stricter choice is kept.
         */
        if (! $response->headers->has('Referrer-Policy')) {
            $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        }

        /*
         * 🛑 §8.13.6 (RM-694): a signed-in page is never kept by the browser.
         * Without it, Back after signing out could restore a page, with a
         * secret it showed once, from the back/forward cache.
         */
        if ($request->user() !== null) {
            $response->headers->set('Cache-Control', 'no-store, private');
        }

        if ($request->isSecure()) {
            $response->headers->set('Strict-Transport-Security', 'max-age='.self::HSTS_MAX_AGE);
        }

        return $response;
    }

    /**
     * The policy for one response.
     *
     * The theme asset origin is named in `img-src`, `font-src` and `style-src`
     * because the dashboard renders the installation's own theme and its logo
     * from there (§8.14.11). With no dedicated asset host it is this origin,
     * which `'self'` already covers. A running Vite dev server is named for the
     * same reason: in development the scripts and styles come from it.
     */
    public static function policy(string $nonce): string
    {
        $assets = ThemeAssets::hasDedicatedHost() ? ' '.ThemeAssets::assetOrigin() : '';
        $dev = self::devServer();
        $devSource = $dev === null ? '' : ' '.$dev;
        $devSocket = $dev === null ? '' : ' '.preg_replace('#^http#', 'ws', $dev);

        /*
         * SPEC 15.1, RM-376: Sentry's host, and only while a browser DSN is
         * set. `connect-src` alone: the dashboard sends events there, and
         * loads no script, style or image from it.
         */
        $errors = BrowserErrorReporting::origin();
        $reporting = $errors === null ? '' : ' '.$errors;

        return implode('; ', [
            "default-src 'self'",
            "script-src 'self' 'nonce-{$nonce}'".$devSource,
            "style-src 'self' 'nonce-{$nonce}'".$assets.$devSource,
            "img-src 'self' data: blob:".$assets,
            "font-src 'self' data:".$assets,
            "connect-src 'self'".$reporting.$devSource.$devSocket,
            "object-src 'none'",
            "base-uri 'self'",
            "frame-ancestors 'none'",
        ]);
    }

    /** The Vite dev server's origin while it is running, or null. */
    private static function devServer(): ?string
    {
        if (! Vite::isRunningHot()) {
            return null;
        }

        $file = public_path('hot');
        $hot = is_file($file) ? trim((string) file_get_contents($file)) : '';

        return $hot === '' ? null : rtrim($hot, '/');
    }
}
