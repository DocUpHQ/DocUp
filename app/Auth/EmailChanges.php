<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Auth;

use App\Audit\ActorType;
use App\Audit\Audit;
use App\Models\User;
use App\Notifications\ConfirmNewEmailAddress;
use App\Notifications\EmailAddressChanged;
use App\Notifications\Notifications;
use App\Support\SecretToken;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

/**
 * A dashboard account's e-mail address changes only once the new address has
 * answered.
 *
 * 🛑 RM-66 (S1-04). The address is the account's recovery channel: "forgot
 * password" sends the reset link there. A change that took effect at once let
 * a typo, or an address the person does not hold, become the channel that can
 * take the account. So a change is a request: a single-use link goes to the
 * NEW address, and only following it, signed in as the same person, makes the
 * change. The old address is told when it happens.
 *
 * The pending change lives in the cache under the link code's SHA-256 hash
 * (§9.1.4: CSPRNG, stored hashed), for an hour, rather than in a column: an
 * unanswered request then expires by itself, and no schema carries a second,
 * unverified address for every account.
 */
final readonly class EmailChanges
{
    /**
     * @param  Notifications  $notifications  the account-security channel: the
     *                                        confirmation to the new address, and
     *                                        the notice to the old one
     */
    public function __construct(private Notifications $notifications) {}

    /** How long the confirmation link lives. */
    public const MINUTES = 60;

    /** Address changes an account may ask for in fifteen minutes. */
    public const REQUESTS_PER_QUARTER_HOUR = 3;

    /**
     * Ask the new address to confirm, and return nothing the caller could leak.
     *
     * @throws ThrottleRequestsException past REQUESTS_PER_QUARTER_HOUR
     */
    public function request(User $user, string $newAddress): void
    {
        /*
         * 🛑 A few a quarter-hour per account. Past the password check, the
         * form sent a confirmation message to any address, as many times as it
         * was asked (RM-787, B04-14).
         */
        $limit = 'email-change:'.bin2hex($user->id);

        if (RateLimiter::tooManyAttempts($limit, self::REQUESTS_PER_QUARTER_HOUR)) {
            throw new ThrottleRequestsException(
                'Too many address changes asked for. Try again later.',
                headers: ['Retry-After' => (string) RateLimiter::availableIn($limit)],
            );
        }

        RateLimiter::increment($limit, 15 * 60);

        $code = SecretToken::generate('docup_eml');

        Cache::put(self::key($code), [
            'user' => bin2hex($user->id),
            'email' => mb_strtolower(trim($newAddress)),
            // So a link dies if the address changes some other way first.
            'from' => hash('sha256', mb_strtolower((string) $user->email)),
        ], now()->addMinutes(self::MINUTES));

        Audit::record(
            action: 'user.email.change_requested',
            actorType: ActorType::User,
            actorId: $user->id,
            subjectType: 'user',
            subjectId: $user->id,
        );

        $this->notifications->accountSecurity($newAddress, new ConfirmNewEmailAddress(
            route('user.email.confirm', ['code' => $code]),
        ));
    }

    /**
     * Make the change a link asks for, if it is the signed-in person's own and
     * still current.
     *
     * @return bool whether the address changed
     */
    public function confirm(string $code, User $user): bool
    {
        /** @var array{user?: string, email?: string, from?: string}|null $pending */
        $pending = Cache::pull(self::key($code));

        $newAddress = is_array($pending) ? (string) ($pending['email'] ?? '') : '';

        if (! is_array($pending)
            || $newAddress === ''
            || ! hash_equals((string) ($pending['user'] ?? ''), bin2hex($user->id))
            || ! hash_equals((string) ($pending['from'] ?? ''), hash('sha256', mb_strtolower((string) $user->email)))
            || User::query()->where('email', $newAddress)->exists()) {
            return false;
        }

        $previous = (string) $user->email;

        DB::transaction(function () use ($user, $newAddress): void {
            $user->forceFill([
                'email' => $newAddress,
                'email_verified_at' => now(),
            ])->save();

            // §8.22.5: no address in the payload; it is personal data, and a
            // hashed payload can never be erased.
            Audit::record(
                action: 'user.email.changed',
                actorType: ActorType::User,
                actorId: $user->id,
                subjectType: 'user',
                subjectId: $user->id,
            );
        });

        $this->notifications->accountSecurity($previous, new EmailAddressChanged($newAddress));

        return true;
    }

    private static function key(string $code): string
    {
        return 'email-change:'.SecretToken::hash($code);
    }
}
