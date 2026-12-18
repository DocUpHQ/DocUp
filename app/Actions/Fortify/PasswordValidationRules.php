<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Actions\Fortify;

use App\Auth\PasswordPolicy;
use App\Models\User;
use Illuminate\Validation\Rules\Password;

trait PasswordValidationRules
{
    /**
     * Get the validation rules used to validate passwords.
     *
     * 🛑 Delegated to `PasswordPolicy` rather than stated here, and the reason
     * is worth the indirection: this trait used to return
     * `Password::default()`, which - with no `Password::defaults()` configured
     * anywhere in the application - is Laravel's bare eight-character minimum
     * and nothing else: no character-type rule and no stated maximum.
     *
     * The policy now lives in one class that the operator documentation and a
     * test both read, so it cannot drift from what is published about it.
     *
     * @param  User|null  $user  the account whose password is being set, when
     *                           the caller knows it
     * @return list<Password|string>
     */
    protected function passwordRules(?User $user = null): array
    {
        return PasswordPolicy::rules($user);
    }
}
