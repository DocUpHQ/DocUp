<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Auth\Providers;

use App\Support\LimiterAddress;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

/**
 * 🛑 §8.12.16's last sentence: "Share-link password attempts MUST be
 * rate-limited with lockout and timing-safe comparison."
 *
 * One limiter for every reader credential attempt, not just the share link's,
 * because the requirement's reason applies to all of them: a `password` binding
 * and a passworded share link are both a short secret somebody will guess at,
 * and a bearer token is a long one somebody will spray.
 *
 * ## 🛑 Why the key is the credential and not the address
 *
 * Keying on the IP alone is the obvious design and it is wrong in both
 * directions. A corporate NAT puts a thousand legitimate readers behind one
 * address, so an IP limiter locks out a company because one person fat-fingered
 * a password; and an attacker with a /64 of IPv6 has effectively unlimited
 * attempts against one link.
 *
 * So there are **two** limiters and a failure trips both:
 *
 * - per **credential**, which bounds how fast one link's password can be
 *   guessed no matter where from;
 * - per **credential and address**, much tighter, which stops one client
 *   burning the shared budget for everybody else.
 *
 * A reader behind the NAT who types their password correctly is never
 * throttled, because only failures count.
 */
final readonly class ReaderThrottle
{
    /**
     * Failures per credential before the lockout, and for how long.
     *
     * 🛑 Twenty in fifteen minutes. The number is a trade-off stated rather
     * than guessed: a share-link password is typically a word an operator sent
     * in an email, so the realistic attack is a dictionary and the realistic
     * legitimate failure is a typo or a stale link in a bookmark. Twenty
     * tolerates a confused team; fifteen minutes makes a 10,000-word dictionary
     * take fifty hours.
     */
    private const int CREDENTIAL_ATTEMPTS = 20;

    private const int CREDENTIAL_WINDOW = 900;

    /**
     * And per credential **and** address — much tighter, because a single
     * client has no legitimate reason to fail five times.
     */
    private const int CLIENT_ATTEMPTS = 5;

    private const int CLIENT_WINDOW = 900;

    /**
     * §9.3.5 (RM-511): failures from one address against one sign-in method,
     * whatever the username. Both keys above carry the username, so one
     * address could try one common password against every account in a
     * directory, five times each, and lock each real account out under the
     * directory's own policy. Twenty is a lot of mistyping for one office.
     */
    private const int ADDRESS_ATTEMPTS = 20;

    private const int ADDRESS_WINDOW = 900;

    /**
     * How long a client that has opened a credential is exempt from the
     * credential-wide bucket (RM-172). A month: long enough for a weekly
     * reader, short enough that an address that changed hands lapses.
     */
    private const int KNOWN_CLIENT_DAYS = 30;

    /**
     * Whether this attempt is allowed to proceed.
     *
     * 🛑 Checked **before** the comparison, so a locked-out client's guess is
     * never compared at all. Checking afterwards would leak through timing the
     * very thing the lockout exists to protect.
     *
     * @param  string  $credentialKey  an opaque, stable identifier for the
     *                                 credential — 🛑 never the secret itself,
     *                                 which would put it in a cache key
     */
    public function permits(string $credentialKey, ?string $address): bool
    {
        /*
         * 🛑 The attempt is reserved before it is checked: both buckets are
         * counted up first, atomically, and the attempt is refused when the
         * new count is over the limit. Read first and counted after the
         * comparison, as many guesses as there are workers all read the same
         * count and were all compared (RM-788, B06-8). {@see self::succeed()}
         * gives the reservation back; {@see self::fail()} keeps it.
         */
        $credentialCount = RateLimiter::increment($this->credentialKey($credentialKey), self::CREDENTIAL_WINDOW);

        if ($address !== null) {
            // The hard stop: one client has no legitimate reason to fail five times.
            if (RateLimiter::increment($this->clientKey($credentialKey, $address), self::CLIENT_WINDOW) > self::CLIENT_ATTEMPTS) {
                return false;
            }
        }

        if ($credentialCount <= self::CREDENTIAL_ATTEMPTS) {
            return true;
        }

        /*
         * 🛑 RM-172 (S1-14, CWE-645). The credential-wide bucket used to refuse
         * EVERY client once full, before the password was compared, so one
         * stranger sending twenty wrong guesses every fifteen minutes kept a
         * password-protected project closed to all of its readers, correct
         * password or not. It now holds back only clients that have never
         * opened this credential: a distributed guessing run is still capped
         * at twenty guesses a window, and the readers who already use the
         * credential keep using it.
         */
        return $address !== null && Cache::has($this->knownKey($credentialKey, $address));
    }

    /**
     * Keep a failed attempt's reservation against both limiters.
     *
     * 🛑 **Only failures stay counted.** {@see self::permits()} counts every
     * attempt as it is reserved, and {@see self::succeed()} gives a success's
     * back. A limiter that kept successes would throttle a popular share link
     * — which is the one thing a share link is for — and the operator's fix
     * would be to turn the limiter off.
     */
    public function fail(string $credentialKey, ?string $address): void
    {
        // A number as the cache returns it: Redis answers with a string.
        $stored = RateLimiter::attempts($this->credentialKey($credentialKey));
        $failures = is_numeric($stored) ? (int) $stored : 0;

        /*
         * RM-172: the moment the bucket fills is the moment an operator should
         * hear of it, once per window rather than once per guess. Hashed, for
         * the reason {@see self::credentialKey()} gives.
         */
        if ($failures === self::CREDENTIAL_ATTEMPTS) {
            Log::warning('A reader credential is being guessed at: new clients are held back for fifteen minutes (RM-172).', [
                'credential' => hash('sha256', $credentialKey),
            ]);
        }

    }

    /**
     * Give back the reservation {@see self::permits()} made, for an attempt
     * that never reached a comparison.
     *
     * 🛑 For a fault of the service, such as a directory that is down. Kept
     * as a failure, an outage held every reader who tried during it, and a
     * correct password was refused for fifteen minutes after it ended
     * (RM-807, B05-15). Unlike {@see self::succeed()} it clears nothing the
     * reader had already failed, and it does not make the client known.
     */
    public function release(string $credentialKey, ?string $address): void
    {
        RateLimiter::decrement($this->credentialKey($credentialKey), self::CREDENTIAL_WINDOW);

        if ($address !== null) {
            RateLimiter::decrement($this->clientKey($credentialKey, $address), self::CLIENT_WINDOW);
        }
    }

    /**
     * Clear both limiters after a success.
     *
     * 🛑 So a reader who mistyped twice and then succeeded does not carry two
     * failures into their next visit. Without this, a team sharing one link
     * accumulates a lockout over a week of ordinary typos.
     */
    public function succeed(string $credentialKey, ?string $address): void
    {
        RateLimiter::clear($this->credentialKey($credentialKey));

        if ($address !== null) {
            RateLimiter::clear($this->clientKey($credentialKey, $address));

            // RM-172: remembered, so a full credential-wide bucket never holds
            // this client back.
            Cache::put($this->knownKey($credentialKey, $address), true, now()->addDays(self::KNOWN_CLIENT_DAYS));
        }
    }

    /**
     * Whether this address may try another username against this method.
     *
     * A client that has signed in with this credential from this address
     * before is let through, as {@see self::permits()} lets it through a full
     * credential-wide bucket: an office behind one address keeps working for
     * the people who already use it, and the exception names one username, so
     * it opens nothing for the rest of the directory.
     *
     * @param  string  $scope  the sign-in method, usually its binding id
     * @param  string  $credentialKey  the same key given to {@see self::permits()}
     * @param  string|null  $address  the client address; null is never limited here
     */
    public function permitsAddress(string $scope, string $credentialKey, ?string $address): bool
    {
        if ($address === null || ! RateLimiter::tooManyAttempts($this->addressKey($scope, $address), self::ADDRESS_ATTEMPTS)) {
            return true;
        }

        return Cache::has($this->knownKey($credentialKey, $address));
    }

    /**
     * Counts one failure from this address against this method.
     *
     * 🛑 Never cleared by a success: a guesser holding one real account would
     * otherwise sign in with it between guesses and empty the bucket.
     *
     * @param  string  $scope  the sign-in method, usually its binding id
     * @param  string|null  $address  the client address; null is not counted
     */
    public function failAddress(string $scope, ?string $address): void
    {
        if ($address !== null) {
            RateLimiter::increment($this->addressKey($scope, $address), self::ADDRESS_WINDOW);
        }
    }

    /**
     * Seconds until this address may try another username, for the log only.
     *
     * @param  string  $scope  the sign-in method, usually its binding id
     * @param  string|null  $address  the client address
     */
    public function secondsUntilAddressRetry(string $scope, ?string $address): int
    {
        return $address === null ? 0 : max(RateLimiter::availableIn($this->addressKey($scope, $address)), 0);
    }

    /**
     * Seconds until this client may try again, for the operator-facing log.
     *
     * 🛑 **Not for the reader.** §8.12.23 forbids the response varying with
     * what the client sent, and a `Retry-After` that appeared only for a
     * locked-out client would confirm that the credential they are guessing at
     * exists.
     */
    public function secondsUntilRetry(string $credentialKey, ?string $address): int
    {
        $longest = RateLimiter::availableIn($this->credentialKey($credentialKey));

        if ($address !== null) {
            $longest = max($longest, RateLimiter::availableIn($this->clientKey($credentialKey, $address)));
        }

        return max($longest, 0);
    }

    /**
     * 🛑 Hashed, so the cache key cannot be read back into a credential id.
     *
     * The limiter's store is Valkey, which §11 shares with the queue and the
     * cache; a key naming a credential id would put a list of every share link
     * that has ever been guessed at into a store with a different threat model
     * from the database's.
     */
    private function credentialKey(string $credentialKey): string
    {
        return 'reader-credential:'.hash('sha256', $credentialKey);
    }

    private function knownKey(string $credentialKey, string $address): string
    {
        return 'reader-credential-known:'.hash('sha256', $credentialKey.'|'.$address);
    }

    private function clientKey(string $credentialKey, string $address): string
    {
        // An IPv6 /64 is one client (RM-626); the known key above stays exact, as it widens trust.
        return 'reader-credential-client:'.hash('sha256', $credentialKey.'|'.LimiterAddress::of($address));
    }

    private function addressKey(string $scope, string $address): string
    {
        return 'reader-credential-address:'.hash('sha256', $scope.'|'.$address);
    }
}
