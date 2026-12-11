<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Auth;

use App\Models\User;

/**
 * The session keys the §8.13.3 and §8.13.5 controls read and write.
 *
 * A shared contract with one home, rather than constants on whichever class
 * happened to need them first. The Pest `laravel` preset caught the original
 * arrangement — a listener importing middleware — and it was right to: the
 * listener does not depend on the middleware's behaviour, only on the names of
 * its session keys, and saying so is the difference between a dependency and
 * a coincidence.
 *
 * 🛑 Every consumer treats a missing stamp as expired, unconfirmed or changed,
 * so a code path that forgets to set one fails closed. The alternative —
 * absent meaning "fine" — produces a session that is immortal precisely
 * because of a bug.
 */
final class SessionStamps
{
    /**
     * When authentication happened. The §8.13.3 absolute lifetime is measured
     * from here and renewed by nothing.
     */
    public const AUTHENTICATED_AT = 'docup.authenticated_at';

    /** Last request. Drives the §8.13.3 idle timeout. */
    public const LAST_ACTIVITY_AT = 'docup.last_activity_at';

    /** Last interactive password confirmation. Drives §8.13.5 step-up. */
    public const CONFIRMED_AT = 'docup.password_confirmed_at';

    /**
     * The user's `permission_epoch` when this session identifier was issued.
     * Drives §8.13.3's "identifier regenerated … on privilege change, with a
     * permission epoch compared on every request" (Phase 40, RM-79).
     *
     * 🛑 Not part of {@see self::fresh()}, because it is a fact about the user
     * rather than about the moment. A missing stamp is read as a privilege
     * change, like every other missing stamp here is read as the unsafe
     * answer: the identifier is regenerated and the stamp written.
     */
    public const PERMISSION_EPOCH = 'docup.permission_epoch';

    /**
     * The epoch a session for this user should carry.
     *
     * Read from the loaded model, which the session guard fetches once per
     * request, so the comparison costs no query. A value that is not a number
     * reads as zero. No stored row holds zero, because the column defaults to
     * 1 and only grows, so zero describes only a model built in memory without
     * the column — and the first request from a stored row then differs from
     * it and regenerates.
     */
    public static function permissionEpochOf(User $user): int
    {
        $epoch = $user->getAttribute('permission_epoch');

        return is_numeric($epoch) ? (int) $epoch : 0;
    }

    /**
     * All three, stamped at the current moment.
     *
     * @return array<string, int>
     */
    public static function fresh(): array
    {
        $now = now()->getTimestamp();

        return [
            self::AUTHENTICATED_AT => $now,
            self::LAST_ACTIVITY_AT => $now,
            self::CONFIRMED_AT => $now,
        ];
    }
}
