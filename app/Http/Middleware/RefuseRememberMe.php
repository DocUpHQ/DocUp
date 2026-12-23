<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Listeners\StampAuthenticatedSession;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 🛑 No dashboard sign-in is remembered (RM-623, §8.13.3).
 *
 * The sign-in form has no "remember me" box, but Fortify still read
 * `remember=1` from the request and issued Laravel's long-lived
 * `remember_web_*` cookie. Each time the session cookie was dropped, the
 * framework signed the holder in again from it, and the session it made was
 * stamped as freshly authenticated: §8.13.3's twelve-hour limit and §8.13.5's
 * password window both restarted, for as long as the cookie lived.
 *
 * Removed here, by route name in the `web` group so that `route:cache` cannot
 * drop it, before Fortify's pipeline reads it. The two-step challenge reads
 * the choice from the session the first step wrote, so the first step is the
 * one place it has to go. {@see StampAuthenticatedSession}
 * refuses a session restored from an older cookie.
 */
final class RefuseRememberMe
{
    /** @param  \Closure(Request): Response  $next */
    public function handle(Request $request, \Closure $next): Response
    {
        if ($request->isMethod('POST') && $request->routeIs('login.store')) {
            $request->request->remove('remember');
            $request->query->remove('remember');

            if ($request->isJson()) {
                $request->json()->remove('remember');
            }
        }

        return $next($request);
    }
}
