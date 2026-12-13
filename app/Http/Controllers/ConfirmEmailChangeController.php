<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Auth\EmailChanges;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Follows the link {@see EmailChanges::request()} sent to a new address.
 *
 * Signed in, as the person who asked: the code alone is not enough, so a
 * forwarded or intercepted link changes nothing for whoever holds it.
 */
final class ConfirmEmailChangeController
{
    /** @param  EmailChanges  $changes  an address change, confirmed by the new address first */
    public function __construct(private readonly EmailChanges $changes) {}

    /**
     * Confirm the new address the code was sent to, for the signed-in person who asked for the
     * change.
     */
    public function __invoke(Request $request, string $code): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 404);

        // One answer for every way a link can be wrong: unknown, expired,
        // someone else's, stale, or an address taken since.
        $status = $this->changes->confirm($code, $user)
            ? __('auth.email_change.done')
            : __('auth.email_change.invalid');

        return redirect()->route('dashboard')->with('status', (string) $status);
    }
}
