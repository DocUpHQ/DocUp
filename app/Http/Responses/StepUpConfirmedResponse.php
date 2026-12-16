<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Responses;

use App\Auth\SessionStamps;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Laravel\Fortify\Contracts\PasswordConfirmedResponse;
use Laravel\Fortify\Fortify;
use Symfony\Component\HttpFoundation\Response;

/**
 * What a confirmed password does: restart §8.13.5's step-up clock.
 *
 * 🛑 RM-68 (S1-07). The step-up window reads `docup.password_confirmed_at`,
 * and only the sign-in listener wrote it, so confirming a password on
 * Fortify's page restarted nothing: once five minutes had passed since sign-in,
 * a `stepup` route sent the person to the confirmation page and back
 * forever. Fortify stamps its own `auth.password_confirmed_at` here as well;
 * with `auth.password_timeout` at 300 seconds the two now run one clock.
 */
final class StepUpConfirmedResponse implements PasswordConfirmedResponse
{
    /**
     * @param  Request  $request
     */
    public function toResponse($request): Response
    {
        $request->session()->put(SessionStamps::CONFIRMED_AT, now()->getTimestamp());

        if ($request->wantsJson()) {
            return new JsonResponse('', 201);
        }

        // A full page load. The page posts with Inertia, and where the person
        // was going may be a file, such as an audit export, which Inertia
        // would try to read as a page.
        return Inertia::location(redirect()->intended(Fortify::redirects('password-confirmation')));
    }
}
