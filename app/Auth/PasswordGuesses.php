<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Auth;

use App\Models\User;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

/**
 * 🛑 A limit on guesses at an account's current password, for the forms that
 * ask for it (§8.13.5; RM-787, B04-14).
 *
 * The profile and password forms checked `current_password` with no limit,
 * while the confirm-password form allows six a minute. Somebody with a
 * stolen or unattended session could run a password list against either
 * form at full speed, and then use the password found to pass the step-up.
 * Six wrong guesses a minute per account, the confirm-password figure, and
 * the seventh is refused before it is checked.
 */
final class PasswordGuesses
{
    /** Guesses allowed in a minute, as confirm-password allows. */
    public const int PER_MINUTE = 6;

    /**
     * Run a check of the current password within the limit.
     *
     * @template T
     *
     * @param  callable(): T  $check  the validation that compares `current_password`
     * @return T
     *
     * @throws ThrottleRequestsException when the account has used its guesses
     * @throws ValidationException when the check refuses, which counts as a guess
     *                             if it refused the current password
     */
    public static function within(User $user, callable $check): mixed
    {
        $key = 'current-password:'.bin2hex($user->id);

        if (RateLimiter::tooManyAttempts($key, self::PER_MINUTE)) {
            throw new ThrottleRequestsException(
                'Too many attempts at the current password. Try again in a minute.',
                headers: ['Retry-After' => (string) RateLimiter::availableIn($key)],
            );
        }

        try {
            return $check();
        } catch (ValidationException $refused) {
            if (array_key_exists('current_password', $refused->errors())) {
                RateLimiter::increment($key, 60);
            }

            throw $refused;
        }
    }
}
