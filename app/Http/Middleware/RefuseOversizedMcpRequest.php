<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Mcp\Protocol;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * §8.24.3: "A request body is at most 64 KiB." Refused on its declared
 * length before anything reads it.
 *
 * Global and early for {@see RefuseOversizedWebhook}'s reason: the global
 * TrimStrings and ConvertEmptyStringsToNull decode a JSON body to walk its
 * strings, which reads all of it, and the MCP endpoint takes requests from
 * clients nobody has authenticated yet. A body sent without a length is
 * bounded again by the controller, which measures what it read.
 */
final class RefuseOversizedMcpRequest
{
    /** The MCP endpoint's path, without the leading slash, for Request::is(). */
    public const PATH = 'mcp/*';

    /**
     * @param  \Closure(Request): Response  $next
     */
    public function handle(Request $request, \Closure $next): Response
    {
        if (! $request->is(self::PATH)) {
            return $next($request);
        }

        $declared = $request->headers->get('Content-Length');

        if (is_string($declared) && ctype_digit($declared) && (strlen($declared) > 18 || (int) $declared > Protocol::MAX_BODY_BYTES)) {
            return new JsonResponse(['error' => 'mcp.body_too_large'], 413, ['Cache-Control' => 'no-store, private']);
        }

        return $next($request);
    }
}
