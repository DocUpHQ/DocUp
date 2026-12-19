<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Responses;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Laravel\Fortify\Contracts\LogoutResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * What signing out does: back to the sign-in page, which says it worked.
 *
 * 🛑 RM-330. Fortify's own response redirects to `/`, which for a person who
 * is no longer signed in is the installation's public index: a plain page,
 * not an Inertia one. The account menu signs out with an Inertia request, and
 * Inertia shows any response that is not one of its pages in a full-screen
 * overlay, so the person was left looking at the index inside a frame over
 * the dashboard they had just left.
 */
final class SignedOutResponse implements LogoutResponse
{
    /**
     * @param  Request  $request
     */
    public function toResponse($request): Response
    {
        if ($request->wantsJson()) {
            return new JsonResponse('', 204);
        }

        return SignedOut::toSignIn($request, SignedOut::BY_CHOICE);
    }
}
