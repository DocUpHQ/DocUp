<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Auth;

use App\Models\User;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rules\Password;

/**
 * The dashboard password policy: the one place the rules come from.
 *
 * 🛑 **A class rather than a line in a Fortify action, because the policy has
 * to be readable from three places that must not drift**: the validation rules
 * applied on registration, reset and change; the operator documentation that
 * ASVS 5.0.0 V6.1.1 and V6.1.2 require to exist; and the test that checks the
 * documentation against the code. A policy stated in two places is a policy
 * that is wrong in one of them.
 *
 * What it does, and the requirement each part answers:
 *
 * - **A 10-character minimum** (V6.2.1). The standard's floor is 8 and its
 *   recommendation is 15. Ten is the maintainer's decision of 2026-12-18:
 *   fifteen was refused in use as too long for a dashboard people sign in to
 *   every day, and ten keeps two characters above the standard's floor.
 * - **No composition rules at all** (V6.2.5). No upper case, no digit, no
 *   symbol requirement - those reduce the search space an attacker must cover
 *   and they are why `Password1!` is the most common corporate password.
 * - **At least 64 characters accepted** (V6.2.9); the ceiling is 256, which
 *   exists so a megabyte POST cannot turn one Argon2id hash into a denial of
 *   service, not to constrain anybody's passphrase.
 * - 🛑 **No context-word denylist** (V6.1.2, V6.2.11 are recorded as gaps).
 *   Removed by the maintainer's decision of 2026-12-18: refusing every
 *   password that contained the product's, the host's or an organisation's
 *   name was refused in use as more annoying than protective. The ASVS matrix
 *   says so rather than claiming the control.
 * - **A common-password check** (V6.2.4, V6.2.12) against a list shipped with
 *   the product, so it works on an installation with no egress at all.
 *
 * 🛑 **What it deliberately does NOT do: call a third party by default.**
 * Laravel's `uncompromised()` rule queries the Pwned Passwords range API. It
 * is a good control and it is off unless an operator turns it on, for two
 * reasons stated here rather than discovered later. A self-hosted
 * documentation portal is routinely installed somewhere with no outbound
 * internet, where the rule would fail every password change; and Laravel's
 * implementation fails **open** on a network error, so an installation that
 * believed it had the control would silently not have it. An operator who
 * wants it sets `DOCUP_PASSWORD_BREACH_CHECK=true` and gets both the control
 * and the dependency, knowingly.
 */
final class PasswordPolicy
{
    /**
     * 🛑 10: above the standard's floor of 8, below its recommended 15.
     *
     * The maintainer's decision of 2026-12-18 (see the class docblock). At
     * ten characters more of a published top-3000 list is reachable than at
     * fifteen, so `NotACommonPassword` carries more of V6.2.4 than it did;
     * the ASVS matrix records that.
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
     * @return list<Password|ValidationRule|array<mixed>|string>
     */
    public static function rules(?User $user = null): array
    {
        $password = Password::min(self::MINIMUM_LENGTH)
            ->max(self::MAXIMUM_LENGTH);

        /*
         * 🛑 Opt-in, and the reason is in the class docblock: the rule is an
         * outbound request that fails open.
         */
        if ((bool) config('docup.auth.password.breach_check', false) === true) {
            $password = $password->uncompromised();
        }

        return [
            'required',
            'string',
            $password,
            new NotACommonPassword,
            'confirmed',
        ];
    }
}
