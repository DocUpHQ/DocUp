<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Middleware\DashboardMaintenance;
use App\Metrics\Exposition;
use Illuminate\Http\Response;

/**
 * §15.1's Prometheus endpoint, at §20.2's path.
 *
 * > "`/metrics` is served at the application root on the dashboard origin
 * > only, never on a documentation host."
 *
 * 🛑 Both halves of that sentence are structural rather than checked here. The
 * path is at the root and **not** under `/_/`, because §7.3 makes `/_/`
 * unmountable on documentation hosts and this endpoint is not a documentation
 * concern at all. It never appears on a documentation host because
 * `routes/docs.php` declares domain-scoped groups, and Laravel matches a route
 * with a domain ahead of one without — so `/metrics` on a documentation host is
 * the documentation catch-all, resolved by the §7.3 grammar like any other
 * path, and this controller is unreachable there. `MetricsEndpointTest` asserts
 * it rather than trusting the explanation.
 *
 * 🛑 Exempt from maintenance mode, by route name. {@see DashboardMaintenance}
 * holds the list and the reason: losing the graphs for the duration of a
 * maintenance window loses them for precisely the period an operator will later
 * want to inspect, and an alert on the scrape target being down would page
 * somebody about a planned event.
 */
final class MetricsController extends Controller
{
    /** @param  Exposition  $exposition  the Prometheus text format (§15.1) */
    public function __construct(private readonly Exposition $exposition) {}

    /** The Prometheus metrics, on the dashboard origin only (§15.1). */
    public function __invoke(): Response
    {
        return new Response($this->exposition->render(), 200, [
            /*
             * The 0.0.4 content type, with the version parameter. Prometheus
             * accepts a bare `text/plain`, but the parameter is what tells a
             * scraper which format it is reading rather than having it sniff —
             * and OpenMetrics negotiation depends on it being explicit.
             */
            'Content-Type' => 'text/plain; version=0.0.4; charset=utf-8',
            /*
             * 🛑 §9.3.2: never a public cache directive on non-public content.
             * A cached exposition is also worse than useless to the scraper —
             * `rate()` over two identical samples is zero, so a cached scrape
             * reports an idle installation.
             */
            'Cache-Control' => 'no-store, private',
            'X-Robots-Tag' => 'noindex, nofollow',
        ]);
    }
}
