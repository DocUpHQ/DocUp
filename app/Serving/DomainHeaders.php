<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Serving;

use App\Domains\HeaderAllowlist;
use App\Support\HeaderValue;
use Symfony\Component\HttpFoundation\Response;

/**
 * §8.10.22's per-domain response headers, put on a documentation response
 * (RM-816).
 *
 * The headers ride the response the application hands to the edge. Caddy
 * passes an application header through the handoff as it is. nginx replaces
 * the header set on an internal redirect, so `deploy/nginx.conf` re-emits
 * each allowlisted name in a block `HeaderAllowlistTest` holds equal to
 * {@see HeaderAllowlist::NAMES}.
 *
 * 🛑 **An operator's header narrows; it never overrides a decision.** §12.3's
 * rule for per-domain overrides is that they only narrow, and this is that
 * rule for headers:
 *
 * - A `Content-Security-Policy` (or its report-only twin) is **added** to the
 *   one DocUp already sent, as a second policy in the same field. A browser
 *   enforces every policy in the list, so the operator's can tighten DocUp's
 *   `frame-ancestors` and can never widen it.
 * - Any other allowlisted header DocUp already set on this response is left
 *   as DocUp set it.
 *
 * Nothing the operator wrote is trusted as it reaches the wire: every name is
 * checked against the allowlist again here, and every value goes through
 * {@see HeaderValue}, which refuses CR, LF and NUL.
 */
final class DomainHeaders
{
    /** The two fields a second policy is added to rather than refused. */
    private const array COMBINED = ['content-security-policy', 'content-security-policy-report-only'];

    /**
     * Add the snapshot's domain headers to a response.
     *
     * @param  RoutingSnapshot  $snapshot  the host's snapshot, whose answering domain's policies these are
     * @param  Response  $response  the documentation response, a handoff or a page DocUp wrote
     * @return Response the same response
     */
    public static function apply(RoutingSnapshot $snapshot, Response $response): Response
    {
        foreach ($snapshot->responseHeaders as [$name, $value]) {
            if (! HeaderAllowlist::permits($name)) {
                continue;
            }

            try {
                $value = HeaderValue::of($value);
            } catch (\InvalidArgumentException) {
                // The writer refuses a control byte, so only a hand-written row
                // reaches here; the page is served without it rather than not at all.
                continue;
            }

            $existing = $response->headers->get($name);

            if ($existing === null || $existing === '') {
                $response->headers->set($name, $value);
            } elseif (in_array($name, self::COMBINED, true)) {
                // RFC 9110's list syntax: two policies in one field, each enforced.
                $response->headers->set($name, HeaderValue::of($existing.', '.$value));
            }
        }

        return $response;
    }
}
