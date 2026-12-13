<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Metrics\MetricsToken;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 🛑 §15.1's `/metrics` is not public, and the scrape carries a bearer token.
 *
 * The exposition names every organisation with work queued and publishes the
 * installation's 404 rate, build failure classes and certificate issuance
 * record. That is operational intelligence about a tenant population, served
 * unauthenticated by most exporters because most exporters sit on a private
 * network. DocUp is self-hosted software whose §11.2 deployment profile is one
 * node and one proxy, and "it is on a private network" is an assumption about
 * somebody else's infrastructure.
 *
 * {@see MetricsToken} holds the rule about what counts as a token and why it is
 * configuration rather than a hashed row. This class is the HTTP half: where
 * the credential is read from, and what an unauthorised caller is told.
 *
 * ## 🛑 404, never 403
 *
 * The same reasoning as {@see OnlyFromLoopback}: a 403 confirms the endpoint
 * exists, and an unauthorised caller learns nothing useful from being told they
 * found the metrics. An unconfigured installation 404s for the same reason it
 * refuses a wrong token — there is no state in which this path answers without
 * one.
 *
 * `doctor` is where an operator discovers the endpoint is unconfigured, because
 * that is the one failure a scrape cannot report: Prometheus shows the target
 * as down, which looks identical to the application being down.
 */
final class RequireMetricsToken
{
    /** @param  MetricsToken  $token  the scrape credential (§15.1) */
    public function __construct(private readonly MetricsToken $token) {}

    /**
     * Answer a bare 404 unless the request carries the metrics token (§15.1).
     *
     * @param  \Closure(Request): Response  $next
     */
    public function handle(Request $request, \Closure $next): Response
    {
        if (! $this->token->matches(self::presented($request))) {
            /*
             * A bare response rather than `abort(404)`: this is a machine
             * endpoint, the caller reads a status code, and rendering Laravel's
             * HTML error page for it would mean building a view on every
             * unauthorised probe.
             */
            return new Response('', 404, ['Cache-Control' => 'no-store']);
        }

        return $next($request);
    }

    /**
     * The bearer token the request carries, or the empty string.
     *
     * The empty string rather than null, so {@see MetricsToken::matches()} does
     * the one comparison on every path — including the no-header path, which a
     * short-circuit here would make measurably faster and therefore
     * distinguishable.
     */
    private static function presented(Request $request): string
    {
        $header = (string) $request->header('Authorization', '');

        return str_starts_with($header, 'Bearer ') ? substr($header, 7) : '';
    }
}
