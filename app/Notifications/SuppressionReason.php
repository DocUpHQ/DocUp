<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Notifications;

/**
 * Why an address is suppressed (§8.18.4).
 *
 * Four cases and not a boolean, because the operator-facing answer to "why did
 * this not arrive" differs in each, and so does whether it expires.
 */
enum SuppressionReason: string
{
    /**
     * The subject's own choice, through an unsubscribe link.
     *
     * 🛑 The strongest and never expiring. An unsubscribe that a later bounce
     * sweep could clear would be a preference the system forgets, which is the
     * one thing an unsubscribe link must never do (§8.18.4).
     */
    case Unsubscribed = 'unsubscribed';

    /** The transport said the address does not exist. Permanent. */
    case HardBounce = 'hard_bounce';

    /** Full, throttled or temporarily unreachable. Expires. */
    case SoftBounce = 'soft_bounce';

    /** Reported as spam. Permanent, and more serious than a hard bounce. */
    case Complaint = 'complaint';

    /**
     * Whether this reason ever stops applying by itself.
     *
     * 🛑 Only a soft bounce does. A permanent reason cleared by a timer is a
     * dead address the installation keeps writing to, which is how a sender
     * reputation is lost — and the mail that then stops arriving is everyone's,
     * not just that address's.
     */
    public function expires(): bool
    {
        return $this === self::SoftBounce;
    }

    /** How long a soft bounce holds, in hours. Zero for the permanent reasons. */
    public function hours(): int
    {
        return $this === self::SoftBounce ? 48 : 0;
    }

    /** Operator-facing, and the sentence a preference centre shows the subject. */
    public function describe(): string
    {
        return match ($this) {
            self::Unsubscribed => 'unsubscribed at their own request',
            self::HardBounce => 'the address was rejected as non-existent',
            self::SoftBounce => 'the address was temporarily unreachable',
            self::Complaint => 'the recipient reported the mail as spam',
        };
    }

    /** @return list<string> */
    public static function identifiers(): array
    {
        return array_map(static fn (self $reason): string => $reason->value, self::cases());
    }
}
