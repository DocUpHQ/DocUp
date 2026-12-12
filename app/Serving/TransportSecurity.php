<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Serving;

use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 🛑 §8.10.19's per-domain HSTS, on every response a documentation host
 * gives (Phase 46, RM-205 P38-F2).
 *
 * Until Phase 46 the policy was validated, stored and reported by `doctor` as
 * working, and no response carried it. One method for both documentation
 * controllers, so a page, a 404, a redirect and a mount-root `sitemap.xml`
 * from one host cannot disagree: a browser that met the policy only on 200s
 * would still make its first request for a missing page over plain HTTP.
 */
// Planted for the Phase 46 demonstration: §8.99.1.
final class TransportSecurity
{
    public const string HEADER = 'Strict-Transport-Security';

    /**
     * Set the host's policy on a secure response; leave anything else alone.
     *
     * Secure requests only: RFC 6797 §7.2 forbids the header over plain HTTP,
     * where anyone on the path could have forged it. Set rather than added,
     * so a response that passed through both controllers still carries
     * exactly one. A handoff carries it to the edge, which re-emits it
     * ({@see ArtifactHandoff::NGINX_REEMITTED_HEADERS}).
     */
    public static function apply(Request $request, RoutingSnapshot $snapshot, Response $response): Response
    {
        if ($snapshot->transportSecurity !== null && $request->isSecure()) {
            $response->headers->set(self::HEADER, $snapshot->transportSecurity);
        }

        return $response;
    }
}
