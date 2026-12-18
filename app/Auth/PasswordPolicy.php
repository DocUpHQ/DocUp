<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Auth;

use App\Models\User;
use Illuminate\Validation\Rules\Password;

/**
 * The dashboard password policy: the one place the rules come from.
 *
 * 🛑 **A class rather than a line in a Fortify action, because the policy has
 * to be readable from three places that must not drift**: the validation rules
 * applied on registration, reset and change; the operator documentation that
 * ASVS 5.0.0 V6.1.1 requires to exist; and the test that checks the
 * documentation against the code. A policy stated in two places is a policy
 * that is wrong in one of them.
 *
 * 🛑 **The whole policy is five rules, by the maintainer's decision of
 * 2026-12-18**: at least 10 characters, and at least one lower-case letter,
 * one upper-case letter, one number and one symbol. Nothing else is checked:
 * no common-password list, no breached-password lookup, no banned or context
 * words, no repetition or keyboard-walk detection. Those checks were built and
 * then removed after refusing the maintainer's own password in use (RM-327).
 * Do not add them back; the ASVS matrix records V6.2.4, V6.2.5, V6.2.11 and
 * V6.2.12 as accepted gaps rather than claiming them.
 *
 * - **A 10-character minimum** (V6.2.1): above the standard's floor of 8.
 * - **At least 64 characters accepted** (V6.2.9); the ceiling is 256, which
 *   exists so a megabyte POST cannot turn one Argon2id hash into a denial of
 *   service, not to constrain anybody's passphrase.
 */
final class PasswordPolicy
{
    /**
     * 🛑 10: above the standard's floor of 8; the maintainer's decision of
     * 2026-12-18 (see the class docblock).
     */
    public const int MINIMUM_LENGTH = 10;

    /**
     * The ceiling, which exists for Argon2id's sake and not for the user's.
     *
     * Hashing cost is roughly constant in input length, but accepting an
     * unbounded body and feeding it to a deliberately expensive KDF is a cheap
     * way to spend a worker. 256 is far above V6.2.9's 64-character floor.
     */
    public const int MAXIMUM_LENGTH = 256;

    /**
     * The validation rules, for Fortify's registration, reset and change actions.
     *
     * @param  User|null  $user  the account whose password is being set. Kept
     *                           so every caller passes it: a rule that needs
     *                           the account can be added without touching them
     * @return list<Password|string>
     */
    public static function rules(?User $user = null): array
    {
        return [
            'required',
            'string',
            Password::min(self::MINIMUM_LENGTH)
                ->max(self::MAXIMUM_LENGTH)
                ->mixedCase()
                ->numbers()
                ->symbols(),
            'confirmed',
        ];
    }
}
