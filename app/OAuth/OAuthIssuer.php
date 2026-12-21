<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\OAuth;

use App\Mcp\AgentAccess;
use App\Models\Organisation;
use App\Support\Origins;
use Illuminate\Http\Request;

/**
 * §8.24.10's issuer and resources: the dashboard's origin, and one MCP
 * endpoint per organisation under it.
 *
 * 🛑 The issuer is the configured dashboard origin over https whenever one
 * is configured, never the request's own `Host`. RFC 9207's `iss` exists so
 * a client can tell which server answered; an issuer that echoed the Host
 * header would let anyone who can route a request choose it. Only an
 * installation with no dashboard origin (a test or a local checkout, which
 * {@see Origins} refuses in production) falls back to the
 * request, and the doctor reports an issuer that is not https.
 */
final readonly class OAuthIssuer
{
    /** @param  AgentAccess  $access  which endpoints exist and are switched on */
    public function __construct(private AgentAccess $access) {}

    /** The issuer identifier, with no trailing slash. */
    public function issuer(Request $request): string
    {
        $configured = config('docup.origins.app');

        if (is_string($configured) && trim($configured) !== '') {
            return 'https://'.strtolower(trim($configured));
        }

        return rtrim($request->getSchemeAndHttpHost(), '/');
    }

    /** An organisation's MCP endpoint: the RFC 8707 resource its tokens are bound to. */
    public function resourceFor(Request $request, Organisation $organisation): string
    {
        return $this->issuer($request).'/mcp/'.rawurlencode((string) $organisation->slug);
    }

    /**
     * The organisation whose enabled endpoint a `resource` names, or null.
     *
     * 🛑 Compared as a whole string against the one URL each endpoint has.
     * Nothing is normalised and no prefix matches, so `…/mcp/acme/../other`
     * or `…/mcp/acme?x` is simply not a resource. A disabled endpoint
     * answers as an unknown one, as §8.24.2 requires.
     */
    public function organisationFor(Request $request, string $resource): ?Organisation
    {
        $prefix = $this->issuer($request).'/mcp/';

        if (! str_starts_with($resource, $prefix)) {
            return null;
        }

        $slug = rawurldecode(substr($resource, strlen($prefix)));

        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/', $slug) !== 1) {
            return null;
        }

        $organisation = $this->access->endpointOrganisation($slug);

        return $organisation !== null && hash_equals($this->resourceFor($request, $organisation), $resource) ? $organisation : null;
    }
}
