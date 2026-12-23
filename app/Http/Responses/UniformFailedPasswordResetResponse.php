<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Responses;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\FailedPasswordResetResponse;

/**
 * 🛑 One answer to a failed password reset, whatever the broker found
 * (RM-690, §9.5.2).
 *
 * Fortify answers with the broker's own status: "We can't find a user with
 * that email address" for an address with no account and "This password
 * reset token is invalid" for one with an account. A signed-out caller
 * posting a guessed address with a made-up token learned which addresses
 * hold dashboard accounts, the oracle RM-67 had closed on the link request.
 * Every failure is now the invalid-token answer, which is true of every
 * failed reset: no valid token was presented for that address.
 */
final class UniformFailedPasswordResetResponse implements FailedPasswordResetResponse
{
    // No constructor: Fortify passes the broker's status, and this answer deliberately does not read it.

    /**
     * @param  Request  $request
     *
     * @throws ValidationException for a JSON request
     */
    public function toResponse($request): RedirectResponse
    {
        $message = (string) __('passwords.token');

        if ($request->wantsJson()) {
            throw ValidationException::withMessages(['email' => [$message]]);
        }

        return back()->withInput($request->only('email'))->withErrors(['email' => $message]);
    }
}
