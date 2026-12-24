<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\Origins;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * 🛑 §8.9.5: the dashboard and the API answer on the dashboard's own origin and
 * on no other host.
 *
 * > "`TrustHosts` MUST be an explicit literal list (its default trusts
 * > subdomains of `APP_URL`)."
 *
 * Not Laravel's `TrustHosts`, configured globally with the
 * dashboard origin and the default `subdomains: true` (S2-02). Two defects
 * would follow from that one line:
 *
 * 1. Symfony compiles each trusted host as an **unanchored** regular
 *    expression whose dots match any character, and Laravel adds every
 *    subdomain of `APP_URL`. So `docs-admin.example.com.evil.net` and
 *    `anything.docs-admin.example.com` were trusted.
 * 2. Being global, it judged the documentation hosts too, and none of them was
 *    on the list. Outside `local` and the test suite, routing reads the host,
 *    the untrusted host throws, and every documentation request 404ed.
 *
 * So the check is now this middleware, on the `web` group and the API group
 * only, and the host is compared as a **literal**, never as a pattern. The
 * documentation routes are outside both groups by design (§8.1.4). They
 * resolve their host through the routing snapshot, where an unknown host is
 * §8.9.3's hard 404, so they need no list.
 *
 * 🛑 It does not call `Request::setTrustedHosts()`. That list is static, and
 * under a worker server one dashboard request would leave it set for the next
 * documentation request handled by the same worker.
 *
 * 🛑 **404, not 400 or 421.** A refused host learns nothing about which hosts
 * this installation answers on.
 *
 * 🛑 §8.1.10's health endpoints are exempt, by route NAME as in
 * {@see DashboardMaintenance}. They live in `routes/probes.php`, which
 * bootstrap/app.php gives this middleware by name, and an orchestrator probes
 * them on whatever address it has: the
 * compose healthcheck asks `http://localhost/_/health`. Refusing that host
 * would mark a healthy container unhealthy and have it restarted. They answer
 * with liveness and nothing else, which is what makes the exemption safe.
 * `/metrics` is NOT exempt: §20.2 serves it "on the dashboard origin only".
 */
final class RequireDashboardHost
{
    /** The route-name prefix of the probes that answer on any host. */
    private const string PROBES = 'health.';

    /**
     * @param  bool|null  $enforce  null decides from the environment, as
     *                              Laravel's `TrustHosts` did: not in `local`,
     *                              and not under the test suite, whose requests
     *                              carry `APP_URL`'s host. A test passes true.
     */
    public function __construct(private readonly ?bool $enforce = null) {}

    /**
     * Refuse a request whose host is not the dashboard origin.
     *
     * @param  \Closure(Request): Response  $next
     *
     * @throws NotFoundHttpException for any
     *                               other host
     */
    public function handle(Request $request, \Closure $next): Response
    {
        if ($this->enforced() && ! self::isProbe($request) && ! self::isDashboardHost($request->getHost())) {
            abort(404);
        }

        return $next($request);
    }

    /**
     * Whether a host is the configured dashboard origin, compared as a literal.
     *
     * An installation with no dashboard origin configured enforces nothing: it
     * has nothing to compare with, and {@see Origins::assert()} refuses to boot
     * without one outside §8.1.5's single-origin mode.
     */
    public static function isDashboardHost(string $host): bool
    {
        $origin = config('docup.origins.app');

        if (! is_string($origin) || trim($origin) === '') {
            return true;
        }

        return Origins::normalise($origin) === strtolower($host);
    }

    /** Whether the request is for one of §8.1.10's health endpoints. */
    private static function isProbe(Request $request): bool
    {
        return str_starts_with((string) $request->route()?->getName(), self::PROBES);
    }

    private function enforced(): bool
    {
        return $this->enforce ?? (! app()->environment('local') && ! app()->runningUnitTests());
    }
}
