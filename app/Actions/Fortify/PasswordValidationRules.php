<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Actions\Fortify;

use App\Auth\PasswordPolicy;
use App\Models\User;
use Illuminate\Contracts\Validation\Rule;
use Illuminate\Contracts\Validation\ValidationRule;

trait PasswordValidationRules
{
    /**
     * Get the validation rules used to validate passwords.
     *
     * 🛑 Delegated to `PasswordPolicy` rather than stated here, and the reason
     * is worth the indirection: this trait used to return
     * `Password::default()`, which - with no `Password::defaults()` configured
     * anywhere in the application - is Laravel's bare eight-character minimum
     * and nothing else. No context-word list, no common-password check, no
     * stated maximum. Phase 37's ASVS matrix found it while mapping V6.2.4,
     * which is a LEVEL 1 requirement.
     *
     * The policy now lives in one class that the operator documentation and a
     * test both read, so it cannot drift from what is published about it.
     *
     * @param  User|null  $user  the account whose password is being set, when
     *                           the caller knows it; its name and email join
     *                           the denylist
     * @return list<Rule|ValidationRule|array<mixed>|string>
     */
    protected function passwordRules(?User $user = null): array
    {
        return PasswordPolicy::rules($user);
    }
}
