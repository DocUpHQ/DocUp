<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Middleware;

use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 🛑 §8.12.10 and §14.1 (RM-490): `Cross-Origin-Opener-Policy: same-origin`
 * on every step of the reader sign-in handoff.
 *
 * Script on a documentation host is assumed hostile (§14.1). It could open
 * the handoff in a new window with a PKCE challenge of its own choosing, wait
 * for that window to land back on its origin with the code in its address,
 * and read the code through the handle `window.open()` returned. This header
 * makes the browser put each step in a browsing context group of its own, so
 * the opener's handle goes dead at the first one.
 */
final class SeverOpener
{
    /**
     * @param  \Closure(Request): Response  $next
     */
    public function handle(Request $request, \Closure $next): Response
    {
        $response = $next($request);
        $response->headers->set('Cross-Origin-Opener-Policy', 'same-origin');

        return $response;
    }
}
