<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Metrics\MetricStore;
use App\Metrics\Sli;
use App\Metrics\Stopwatch;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 🛑 The serving plane's §15.1 metrics, written **after** the response.
 *
 * `terminate()` runs once `$response->send()` has handed the bytes to the
 * client — under php-fpm that is after `fastcgi_finish_request()`, so the
 * reader is already served and the work below costs them nothing. Everything
 * here is therefore a cache write that would otherwise have been charged to
 * §9.2's 15 ms resolution budget, by the instrument measuring it.
 *
 * Two SLIs are settled here:
 *
 *  - the latencies {@see Stopwatch} accumulated in memory during the request;
 *  - the 404 count, read from the response status.
 *
 * 🛑 The 404 is counted from the **final status**, not from a particular
 * rejection path. §8.11.8's chain has several ways to reach 404 — an unknown
 * host, a path that matched no mount, a file absent from the manifest, a
 * byte-canonical refusal — and §15.1 asks for the 404 *rate*, which is the
 * reader-visible total. Counting at each rejection site would be one call site
 * per path, a list to keep in step with the chain, and a figure that disagreed
 * with the access log.
 *
 * 🛑 It wraps {@see PenaltyBoxLimiter}, so a request refused while its source
 * is in a penalty is counted as the 429 it was, not as the 404 it would have
 * been. That is the honest reading: the request was not served a 404, it was
 * not served at all. §15.1 asks for both figures separately, and the trip
 * counter is where a flood shows up.
 *
 * 🛑 Registered on the documentation groups of `routes/docs.php` and nowhere
 * else. A 404 on the dashboard is a broken link in an Inertia page and has
 * nothing to do with §8.11.8's flood signal; mixing them would put the
 * installation's own navigation mistakes into the metric an operator alerts on.
 */
final class RecordServingMetrics
{
    /**
     * @param  Stopwatch  $stopwatch  the serving latencies, flushed after the response (§9.2)
     * @param  MetricStore  $store  the counters kept between scrapes (§15.1)
     */
    public function __construct(
        private readonly Stopwatch $stopwatch,
        private readonly MetricStore $store,
    ) {}

    /**
     * Pass the request on; the metrics are written in terminate(), after the reader is served.
     *
     * @param  \Closure(Request): Response  $next
     */
    public function handle(Request $request, \Closure $next): Response
    {
        return $next($request);
    }

    /**
     * Flush what the request measured.
     *
     * @param  Request  $request  unused, and kept because Laravel's terminable
     *                            contract passes it
     */
    public function terminate(Request $request, Response $response): void
    {
        if ($response->getStatusCode() === 404) {
            $this->store->increment(Sli::NotFound);
        }

        if ($this->stopwatch->isEmpty()) {
            return;
        }

        foreach ($this->stopwatch->flush() as $sli => $seconds) {
            $case = Sli::tryFrom($sli);

            if ($case !== null) {
                $this->store->observe($case, $seconds);
            }
        }
    }
}
