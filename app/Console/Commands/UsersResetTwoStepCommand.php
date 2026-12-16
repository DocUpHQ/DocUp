<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Commands;

use App\Console\Concerns\ResolvesCliSubjects;
use App\Models\User;
use App\Operations\OperatorAudit;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * `docup:users:reset-two-step` — remove an account's two-step sign-in, so its
 * owner can sign in with a password and set it up again (§8.13.4; RM-291).
 *
 * For somebody who has lost both their authenticator and their recovery
 * codes, and for the day a lost `APP_KEY` leaves every secret unopenable.
 *
 * 🛑 It removes a protection, so it runs only on the host and only with
 * `--confirm`. The password still stands, and where two-step sign-in is
 * required the account can do nothing until it is set up again.
 */
final class UsersResetTwoStepCommand extends Command
{
    use ResolvesCliSubjects;

    protected $signature = 'docup:users:reset-two-step
        {email : Whose two-step sign-in is removed}
        {--confirm : Actually remove it; without this the command reports what would change}';

    protected $description = 'Remove an account\'s two-step sign-in so its owner can set it up again (SPEC 8.13.4)';

    /** Remove an account's two-step sign-in so its owner can set it up again (§8.13.4). */
    public function handle(): int
    {
        $user = $this->resolveUser((string) $this->argument('email'));

        if (! $user instanceof User) {
            return self::FAILURE;
        }

        if ($user->two_factor_secret === null) {
            $this->components->info('That account has no two-step sign-in, so there is nothing to reset.');

            return self::SUCCESS;
        }

        if ($this->option('confirm') !== true) {
            $this->components->warn('This removes the account\'s two-step sign-in. Make sure the request came from its owner, then run it again with --confirm.');

            return self::SUCCESS;
        }

        // §8.22.4: the change and its audit event commit together, or neither does.
        DB::transaction(static function () use ($user): void {
            $user->forceFill([
                'two_factor_secret' => null,
                'two_factor_recovery_codes' => null,
                'two_factor_confirmed_at' => null,
            ])->save();

            OperatorAudit::record('user.two_factor.reset', 'user', subjectId: $user->id);
        });

        $this->components->info('Two-step sign-in is removed. Tell the owner to sign in with their password and set it up again.');

        return self::SUCCESS;
    }
}
