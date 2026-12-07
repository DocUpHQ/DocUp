<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Notifications;

/**
 * §8.18.4's digests, per subscription rather than per user.
 *
 * 🛑 Per subscription is the choice worth defending: an operator wants build
 * failures immediately and the domain-expiry round-up weekly, and a single
 * per-user cadence forces them to pick which of the two is wrong. The cost is
 * one more column; the alternative costs them the notification that matters.
 */
enum DigestCadence: string
{
    /** Sent as it happens. The default, and what §8.18.2 requires of a failure. */
    case Immediate = 'immediate';

    case Daily = 'daily';

    case Weekly = 'weekly';

    /** Whether this cadence queues the fact instead of sending it. */
    public function isDeferred(): bool
    {
        return $this !== self::Immediate;
    }

    /**
     * How long a deferred item waits before its digest is due.
     *
     * Returned in hours rather than as a cron expression, because the worker
     * asks "what is owed now" rather than "is it Monday" — an installation
     * whose worker was down over the weekend still owes the weekly digest.
     */
    public function hours(): int
    {
        return match ($this) {
            self::Immediate => 0,
            self::Daily => 24,
            self::Weekly => 24 * 7,
        };
    }

    /** @return list<string> */
    public static function identifiers(): array
    {
        return array_map(static fn (self $cadence): string => $cadence->value, self::cases());
    }
}
