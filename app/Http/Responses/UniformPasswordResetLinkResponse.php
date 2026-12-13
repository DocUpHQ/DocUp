<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Responses;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Laravel\Fortify\Contracts\FailedPasswordResetLinkRequestResponse;
use Laravel\Fortify\Contracts\SuccessfulPasswordResetLinkRequestResponse;

/**
 * One answer to "send me a reset link", whether or not the address has an
 * account.
 *
 * 🛑 RM-67 (S1-05). Fortify answered a known address with "we have emailed
 * your reset link" and an unknown one with the broker's "we can't find a user
 * with that email address", so the endpoint told anyone which addresses hold
 * dashboard accounts, administrators first. Bound to BOTH of Fortify's
 * contracts, so the two outcomes cannot drift apart: the same status, the same
 * redirect and the same words. The broker's per-address throttle ("please
 * wait before retrying") is folded in too, because it also says the address
 * exists. Fortify passes the broker's status to the constructor; there is
 * none, so the container drops it, which is the point.
 */
final class UniformPasswordResetLinkResponse implements FailedPasswordResetLinkRequestResponse, SuccessfulPasswordResetLinkRequestResponse
{
    /**
     * @param  Request  $request
     */
    public function toResponse($request): JsonResponse|RedirectResponse
    {
        $message = (string) __('auth.forgot.sent');

        return $request->wantsJson()
            ? new JsonResponse(['message' => $message], 200)
            : back()->with('status', $message);
    }
}
