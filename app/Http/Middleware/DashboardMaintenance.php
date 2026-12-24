<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Operations\MaintenanceMode;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 🛑 §15.3: the dashboard is down, the documentation is not.
 *
 * Registered on the `web` group and on the API group — never globally. That is
 * the whole mechanism: `routes/docs.php`, `routes/edge.php` and
 * `routes/branding.php` are required OUTSIDE those groups (§8.1.4 keeps the
 * origins apart), so documentation, the ACME challenge path and the theme
 * stylesheet are untouched by a middleware that cannot reach them.
 *
 * 🛑 Laravel's own `PreventRequestsDuringMaintenance` is global and would 503
 * all of it. {@see MaintenanceMode} says why this exists instead.
 *
 * 🛑 **`no-store`, always.** A 503 cached by the edge or a browser outlives the
 * maintenance window, so the dashboard would stay "down" for whoever happened
 * to ask during it — a failure that only appears for some users and clears by
 * itself, which is the hardest kind to diagnose. §9.3.2 forbids a public cache
 * directive on private content and a dashboard 503 is both.
 */
final class DashboardMaintenance
{
    /**
     * @param  MaintenanceMode  $maintenance  whether the dashboard is down for maintenance (§15.3)
     */
    public function __construct(private readonly MaintenanceMode $maintenance) {}

    /**
     * The routes that must answer during a maintenance window.
     *
     * A prefix each, matched against the route NAME. `metrics` is exact today
     * and is written as a prefix for the same reason the health group is: the
     * list is about a purpose, not about a URL, and a later phase adding
     * `metrics.openmetrics` beside it should not have to find this constant.
     *
     * @var list<string>
     */
    private const array ANSWERS_DURING_MAINTENANCE = ['health.', 'metrics', 'dashboard.robots', 'dashboard.security_txt'];

    /**
     * Answer 503 while the dashboard is in maintenance, letting probes through (§15.3).
     *
     * @param  \Closure(Request): Response  $next
     */
    public function handle(Request $request, \Closure $next): Response
    {
        $state = $this->maintenance->state();

        if ($state === null || self::isProbe($request)) {
            return $next($request);
        }

        $headers = [
            'Retry-After' => (string) $state['retry_after'],
            'Cache-Control' => 'no-store, private',
            'X-DocUp-Maintenance' => 'dashboard',
        ];

        /*
         * A JSON body for a JSON caller. §8.19.1's clients parse responses,
         * and an HTML error page arriving where an object was expected is a
         * parse error rather than a legible 503.
         */
        if ($request->expectsJson()) {
            return new Response(
                (string) json_encode([
                    'error' => 'maintenance',
                    'message' => $state['reason'],
                    'retry_after' => $state['retry_after'],
                    'started_at' => $state['started_at'],
                    'documentation' => 'documentation hosts are unaffected',
                ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                503,
                $headers + ['Content-Type' => 'application/json'],
            );
        }

        /*
         * Hand-written HTML rather than a Blade view or an Inertia response.
         * The dashboard is a single-page application: an Inertia 503 needs the
         * built assets, a manifest and a working Vite build, and maintenance
         * mode is on precisely when an upgrade may have replaced all three.
         * §15.3's requirement is that the dashboard is DOWN, not that it is
         * down prettily.
         */
        return new Response(
            self::page($state['reason'], $state['retry_after']),
            503,
            $headers + ['Content-Type' => 'text/html; charset=utf-8'],
        );
    }

    /**
     * 🛑 The health group answers even while the dashboard is down.
     *
     * Two reasons, and the first is the one that bites. A liveness probe that
     * gets a 503 makes the orchestrator RESTART the container — in the middle
     * of the migration maintenance mode was turned on to cover. A planned
     * window would become a crash loop, and the operator would read it as the
     * upgrade having failed.
     *
     * The second: `_/health/self-test` is the instrument an operator uses
     * DURING the window to decide whether the upgrade worked. Refusing it would
     * take away the only thing that can answer that question.
     *
     * 🛑 §15.1's `/metrics` is exempt for a third reason, and it is the one
     * that is easiest to get wrong because nothing breaks visibly. A 503 there
     * loses the graphs for exactly the period an operator will later want to
     * inspect — "was the database slow before we started, or did we make it
     * slow?" — and any alert written on the scrape target being up pages
     * somebody about a planned event. Monitoring that goes down with the thing
     * it monitors is not monitoring.
     *
     * 🛑 §8.2.7's `dashboard.robots` is exempt for a fourth reason, and it is
     * the only one that is a SECURITY argument rather than an operational one.
     * The file says `Disallow: /`, and a 503 in its place does not say
     * "Disallow: /" more weakly — a crawler that cannot read `robots.txt` is
     * permitted by the standard to assume nothing is disallowed. So answering
     * 503 here would, for the length of every maintenance window, invite a
     * crawl of the dashboard: the one surface that is entirely credential
     * pages and things behind them. The file is four bytes of constant and
     * depends on nothing an upgrade can break.
     *
     * RM-314's `dashboard.security_txt` is exempt so that whoever found a
     * flaw can still read who to tell during a maintenance window. It is one
     * shipped file and depends on nothing an upgrade can break either.
     *
     * The probes live in `routes/probes.php`, which bootstrap/app.php gives
     * this middleware by name, and the security.txt route in
     * `routes/web.php`; the exemption is by route NAME rather than by path,
     * because a path prefix compared by hand is the kind of check a later
     * route rename slips past.
     */
    private static function isProbe(Request $request): bool
    {
        $name = $request->route() === null ? null : $request->route()->getName();

        if (! is_string($name)) {
            return false;
        }

        foreach (self::ANSWERS_DURING_MAINTENANCE as $prefix) {
            if (str_starts_with($name, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /** The 503 page, with no dependency on anything an upgrade can break. */
    private static function page(string $reason, int $retryAfter): string
    {
        $safeReason = htmlspecialchars($reason, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $minutes = max(1, (int) ceil($retryAfter / 60));

        return '<!doctype html>'
            .'<html lang="en"><head><meta charset="utf-8">'
            .'<meta name="viewport" content="width=device-width,initial-scale=1">'
            .'<meta name="robots" content="noindex">'
            .'<title>Maintenance in progress</title>'
            .'<style>body{font:16px/1.6 system-ui,sans-serif;margin:0;display:grid;'
            .'place-items:center;min-height:100vh;background:#111;color:#eee}'
            .'main{max-width:34rem;padding:2rem}h1{font-size:1.4rem;margin:0 0 1rem}'
            .'p{margin:0 0 .75rem}.q{color:#9ad}</style></head><body><main>'
            .'<h1>Maintenance in progress</h1>'
            .'<p>'.$safeReason.'</p>'
            .'<p>The dashboard is unavailable. Please try again in about '
            .$minutes.' minute'.($minutes === 1 ? '' : 's').'.</p>'
            .'<p class="q">Published documentation is unaffected and is still being served.</p>'
            .'</main></body></html>';
    }
}
