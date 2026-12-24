<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Serving;

use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 🛑 §8.10.19's per-domain HSTS, on every response a documentation host
 * gives (RM-205 P38-F2).
 *
 * A policy can be validated, stored and reported by `doctor` as working while
 * no response carries it. One class for every documentation answer, so a
 * page, a 404, a redirect, a download, a search and a 429 from one host
 * cannot disagree: a browser that met the policy only on 200s would still
 * make its first request for a missing page over plain HTTP. The document
 * groups' `ApplyTransportSecurity` middleware sets it on
 * whatever answer a request ends in (RM-807, B22-11).
 */
final class TransportSecurity
{
    public const string HEADER = 'Strict-Transport-Security';

    /**
     * The request attribute holding the host's policy as a controller found
     * it, `''` for none, so the `ApplyTransportSecurity` middleware
     * need not load the snapshot again.
     */
    public const string POLICY = 'docup.transport_security';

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
        self::remember($request, $snapshot);

        if ($snapshot->transportSecurity !== null && $request->isSecure()) {
            $response->headers->set(self::HEADER, $snapshot->transportSecurity);
        }

        return $response;
    }

    /**
     * Note the host's policy on the request, for the document group's
     * middleware to set on whatever answer the request ends in.
     */
    public static function remember(Request $request, RoutingSnapshot $snapshot): void
    {
        $request->attributes->set(self::POLICY, $snapshot->transportSecurity ?? '');
    }
}
