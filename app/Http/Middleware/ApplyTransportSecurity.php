<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Serving\RoutingSnapshotLoader;
use App\Serving\TransportSecurity;
use App\Support\HeaderValue;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 🛑 §8.10.19's HSTS on every answer a documentation host gives, including
 * the ones no controller wrote (RM-807, B22-11).
 *
 * Only the page and generated-file controllers applied it, so a download,
 * a search, an API reference file, the limiter's 429 and the share-link
 * redirect carried none: a reader whose first request was one of those did
 * not learn the policy, and followed the next plain-HTTP link over HTTP.
 *
 * Every serving controller notes the policy from the snapshot it already
 * loaded ({@see TransportSecurity::remember()}), and this sets it on the
 * answer on the way out. Only an answer made before any controller ran, such
 * as the 429, costs a snapshot load of its own.
 *
 * After {@see TrustEdgeProxies} in the group, so `isSecure()` reads the
 * edge's scheme. Not before {@see RejectNonCanonicalPath}: §8.9.6 refuses a
 * malformed path before anything is looked up, and a host's policy is a
 * lookup, so that 400 carries none.
 */
final class ApplyTransportSecurity
{
    /** @param  RoutingSnapshotLoader  $snapshots  for an answer made before any controller noted the policy */
    public function __construct(private readonly RoutingSnapshotLoader $snapshots) {}

    /**
     * @param  \Closure(Request): Response  $next
     */
    public function handle(Request $request, \Closure $next): Response
    {
        $response = $next($request);

        if (! $request->isSecure()) {
            return $response;
        }

        $policy = $request->attributes->get(TransportSecurity::POLICY);

        if (! is_string($policy)) {
            return TransportSecurity::apply($request, $this->snapshots->load((string) $request->getHost()), $response);
        }

        if ($policy !== '') {
            // Through HeaderValue: a request attribute is request-scoped state, and Psalm reads it as input.
            $response->headers->set(TransportSecurity::HEADER, HeaderValue::of($policy));
        }

        return $response;
    }
}
