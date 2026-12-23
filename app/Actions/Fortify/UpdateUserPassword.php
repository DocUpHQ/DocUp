<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Actions\Fortify;

use App\Audit\ActorType;
use App\Audit\Audit;
use App\Auth\PasswordGuesses;
use App\Models\User;
use App\Readers\ReaderSessions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\UpdatesUserPasswords;

final class UpdateUserPassword implements UpdatesUserPasswords
{
    use PasswordValidationRules;

    /**
     * Validate and update the user's password.
     *
     * @param  array<string, string>  $input
     *
     * @throws ValidationException
     */
    public function update(User $user, array $input): void
    {
        // 🛑 Within PasswordGuesses' limit: a wrong current password counts (RM-787, B04-14).
        PasswordGuesses::within($user, fn (): array => Validator::make($input, [
            'current_password' => ['required', 'string', 'current_password:web'],
            'password' => $this->passwordRules($user),
        ], [
            'current_password.current_password' => __('The provided password does not match your current password.'),
        ])->validateWithBag('updatePassword'));

        // §8.22.4: the new password and its audit event commit together, or neither does.
        DB::transaction(static function () use ($user, $input): void {
            $user->forceFill([
                'password' => Hash::make($input['password']),
            ])->save();

            Audit::record(
                action: 'user.password.changed',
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
