<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Notifications;

use App\Models\User;
use Illuminate\Support\Facades\URL;

/**
 * §8.18.4's unsubscribe link, minted in one place.
 *
 * 🛑 **A signed URL and not a stored token.** §9.1.4 would otherwise apply:
 * a bearer credential in a mailbox, stored hashed, with a revocation story
 * and a table of its own. Laravel's signature is an HMAC over the URL with
 * the application key, so there is nothing to store, nothing to leak from the
 * database and nothing to forget to expire. The cost is that rotating
 * `APP_KEY` invalidates every link already in a mailbox, which is the right
 * trade for a link whose only power is to stop mail.
 *
 * 🛑 **No expiry on purpose.** An unsubscribe link that has expired is an
 * unsubscribe that does not work, and the person holding it has already
 * decided. §8.18.4 wants the stop honoured, and the worst a replayed link can
 * do is stop mail that was already stopped.
 *
 * 🛑 **The address is not in the URL.** The user's own identifier is, and the
 * address is read from the row — because a URL carrying an email address ends
 * up in a referrer, a proxy log and an operator's terminal history, and the
 * privacy rule for personal data in a query string is not negotiable.
 */
final class UnsubscribeLinks
{
    /**
     * The link for one person, optionally narrowed to one event.
     *
     * @param  NotificationEvent|null  $event  null stops every notification
     */
    public static function for(User $user, ?NotificationEvent $event = null): string
    {
        return URL::signedRoute('notifications.unsubscribe', array_filter([
            'user' => (string) $user->uuid,
            'event' => $event?->value,
        ], static fn (?string $value): bool => $value !== null));
    }
}
