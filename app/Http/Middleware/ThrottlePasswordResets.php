<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\LimiterAddress;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * A per-address limit on asking for, and using, password-reset links.
 *
 * 🛑 RM-67 (S1-05). Fortify's `password.email` and `password.update` routes
 * had no limiter: the broker's own throttle is per ACCOUNT, so one source
 * could try any number of addresses. Applied by route name in the `web` group
 * rather than by decorating Fortify's routes after they load, because a route
 * edited at runtime keeps nothing once `route:cache` has compiled the table,
 * and a control that vanishes in production is worse than none.
 */
final class ThrottlePasswordResets
{
    /** Attempts per minute from one client address. */
    public const PER_MINUTE = 5;

    /**
     * @param  \Closure(Request): Response  $next
     *
     * @throws ValidationException when the address has used its attempts
     */
    public function handle(Request $request, \Closure $next): Response
    {
        if (! $request->isMethod('POST') || ! $request->routeIs('password.email', 'password.update')) {
            return $next($request);
        }

        $key = 'password-reset|'.LimiterAddress::of($request->ip());

        if (RateLimiter::tooManyAttempts($key, self::PER_MINUTE)) {
            throw ValidationException::withMessages([
                'email' => [(string) __('auth.throttle', ['seconds' => RateLimiter::availableIn($key)])],
            ])->status(429);
        }

        RateLimiter::increment($key, 60);

        return $next($request);
    }
}
