<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Actions\Fortify;

use App\Audit\ActorType;
use App\Audit\Audit;
use App\Auth\EmailChanges;
use App\Auth\PasswordGuesses;
use App\Auth\SessionStamps;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\UpdatesUserProfileInformation;

final class UpdateUserProfileInformation implements UpdatesUserProfileInformation
{
    /**
     * Injected rather than fetched with `app()`: Larastan resolves an `app()`
     * call at analysis time to type it, and resolving this service builds the
     * notifier's graph, which needs an application key CI's analysis job does
     * not have (the baseline gate's "No application encryption key").
     *
     * 🛑 And the session is the REQUEST's, never `session()`. Larastan types a
     * call forwarded through a manager by building the manager's default
     * driver at analysis time — `session()->flash()` built an encrypted
     * database store, which needs the key CI's analysis has no `.env` for.
     * That, not the injection above, was the baseline gate's failure;
     * reproduced with APP_KEY empty and the session defaults
     * (SESSION_DRIVER=database, SESSION_ENCRYPT=true).
     *
     * @param  EmailChanges  $changes  an address change, confirmed by the new address first
     */
    public function __construct(private readonly EmailChanges $changes) {}

    /**
     * Validate and update the given user's profile information.
     *
     * @param  array<string, string>  $input
     *
     * @throws ValidationException
     */
    public function update(User $user, array $input): void
    {
        $changingEmail = Str::lower((string) ($input['email'] ?? '')) !== Str::lower((string) $user->email);

        // 🛑 Within PasswordGuesses' limit: a wrong current password counts (RM-787, B04-14).
        PasswordGuesses::within($user, static fn (): array => Validator::make($input, [
            // 🛑 RM-66 (S1-04): the e-mail address is the account's recovery
            // channel, so changing it asks for the current password.
            'current_password' => $changingEmail ? ['required', 'string', 'current_password:web'] : ['nullable'],
            'name' => ['required', 'string', 'max:255'],

            'email' => [
                'required',
                'string',
                'email',
                'max:255',
                /*
                 * 🛑 The account's own row is excluded by a bound condition, never
                 * by `->ignore($user->id)` (RM-269). `ignore()` writes the id into
                 * a string rule that the validator parses back: a `[...]` in it
                 * reads as a field reference, and `stripslashes` eats a `\`. A
                 * binary UUIDv7 key (§9.1) carries those bytes about once in 375
                 * accounts, and those accounts were told their own address was
                 * taken. A binding carries the 16 bytes as they are.
                 */
                Rule::unique('users')->where(static fn (Builder $query): Builder => $query->where('id', '!=', $user->id)),
            ],
        ])->validateWithBag('updateProfileInformation'));

        /*
         * 🛑 The published stub branched on `$user instanceof MustVerifyEmail`
         * and called updateVerifiedUser(). DocUp's User does NOT implement that
         * contract, because email verification is deliberately disabled in
         * config/fortify.php — DocUp sends no verification mail (§8.18), and
         * enabling verification would hold every invited member at an
         * unsendable email.
         *
         * PHPStan reported the condition as always false. The branch is removed
         * rather than suppressed: dead code in an identity path is code someone
         * will later read as a safeguard that is running.
         */
        /*
         * 🛑 RM-66 (S1-04): and inside §8.13.5's five-minute sensitive window.
         * Checked here rather than as route middleware on Fortify's route,
         * because a vendor route edited at runtime loses the edit once
         * `route:cache` compiles the table. A stolen or unattended session
         * could otherwise point the reset channel at its own address and take
         * the account through "forgot password".
         */
        if ($changingEmail && ! SessionStamps::confirmedWithin(request()->session(), SessionStamps::SENSITIVE_MINUTES)) {
            throw ValidationException::withMessages([
                'email' => [(string) __('auth.profile.email_needs_step_up')],
            ])->errorBag('updateProfileInformation');
        }

        /*
         * 🛑 RM-66: the name changes now; the address only once the new one
         * answers ({@see EmailChanges}). Until then the old address stays the
         * account's recovery channel.
         */
        $renamed = (string) $user->name !== (string) $input['name'];

        /*
         * §8.22.4: a new name and its audit event commit together. The name
         * stays out of the payload: §8.22.5 keeps personal data out of a
         * hashed payload, which could never be erased.
         */
        DB::transaction(static function () use ($user, $input, $renamed): void {
            $user->forceFill(['name' => $input['name']])->save();

            if ($renamed) {
                Audit::record(
                    action: 'user.name.changed',
                    actorType: ActorType::User,
                    actorId: $user->id,
                    subjectType: 'user',
                    subjectId: $user->id,
                );
            }
        });

        if ($changingEmail) {
            $this->changes->request($user, (string) $input['email']);
            request()->session()->flash('status', (string) __('auth.email_change.requested'));
        }
    }

    // 🛑 updateVerifiedUser() removed. It was only reachable from the
    // MustVerifyEmail branch above, which can never be true here, and it called
    // sendEmailVerificationNotification() — a notification DocUp has no
    // template for (§8.18). Left in place it would have been read as "changing
    // your email re-verifies it", which is not what this installation does.
}
