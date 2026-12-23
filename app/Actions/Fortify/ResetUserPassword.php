<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Actions\Fortify;

use App\Audit\ActorType;
use App\Audit\Audit;
use App\Models\User;
use App\Readers\ReaderSessions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\ResetsUserPasswords;

final class ResetUserPassword implements ResetsUserPasswords
{
    use PasswordValidationRules;

    /**
     * Validate and reset the user's forgotten password.
     *
     * @param  array<string, string>  $input
     *
     * @throws ValidationException
     */
    public function reset(User $user, array $input): void
    {
        Validator::make($input, [
            'password' => $this->passwordRules($user),
        ])->validate();

        /*
         * §8.22.4: the new password and its audit event commit together. The
         * actor is the account itself: whoever holds the e-mailed token acts
         * as it, and the audit log has no other identity to give them.
         */
        DB::transaction(static function () use ($user, $input): void {
            $user->forceFill([
                'password' => Hash::make($input['password']),
            ])->save();

            Audit::record(
                action: 'user.password.reset',
                actorType: ActorType::User,
                actorId: $user->id,
                subjectType: 'user',
                subjectId: $user->id,
            );

            /*
             * 🛑 §8.12.15 (RM-491): and every documentation session the
             * account holds. The dashboard's own sessions end on a password
             * change; these did not, so whoever had the old password kept
             * reading as this person for up to a day.
             */
            app(ReaderSessions::class)->revokeUser($user, 'password_changed', $user->id);
        });
    }
}
