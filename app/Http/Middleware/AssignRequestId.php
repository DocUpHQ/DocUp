<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Logging\RequestId;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Gives every request §15.1's correlation identifier, and tells the caller
 * what it was.
 *
 * 🛑 Registered **globally** rather than on a group. Every origin logs — the
 * documentation hosts, the dashboard, the API, the ACME challenge path — and
 * an identifier that only some requests carry is one an operator cannot rely
 * on, so they stop quoting it. It is prepended, so it is in place before
 * anything else can log.
 */
final class AssignRequestId
{
    /**
     * The header, in both directions.
     *
     * Inbound it is recorded as the caller's (see {@see RequestId::recordUpstream()}),
     * never adopted. Outbound it is ours, so a reader can quote it in a bug
     * report and an operator can find the lines.
     */
    public const string HEADER = 'X-Request-Id';

    /** @param  RequestId  $id  the identifier that joins a unit of work's log lines (§15.1) */
    public function __construct(private readonly RequestId $id) {}

    /**
     * Give the request §15.1's correlation identifier, and send it back unless the response is public.
     *
     * @param  \Closure(Request): Response  $next
     */
    public function handle(Request $request, \Closure $next): Response
    {
        // Before $next, so the identifier exists for anything downstream that
        // logs - including a middleware that refuses the request outright.
        $ours = $this->id->value();
        $this->id->recordUpstream($request->headers->get(self::HEADER));

        /** @var Response $response */
        $response = $next($request);

        /*
         * 🛑 Not on a publicly cacheable response (§9.3.2's neighbourhood).
         * A shared cache stores headers with the body, so one reader's
         * identifier would be handed to every later reader of that URL — an
         * operator would then chase a request that never happened. The
         * responses this skips are precisely the ones nobody needs to
         * correlate: a 301 to the canonical path, a cacheable 404 chain.
         */
        if ($response->headers->hasCacheControlDirective('public')) {
            return $response;
        }

        $response->headers->set(self::HEADER, $ours);

        return $response;
    }
}
