<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Notifications;

use App\Models\User;
use Illuminate\Mail\Events\MessageSending;

/**
 * RFC 8058's `List-Unsubscribe` headers, added in one place (§8.18.4).
 *
 * 🛑 **A listener and not a line in each mailable.** Six notification classes
 * exist and more will; a header added in `toMail()` is a header five of them
 * forget, and the one that forgets is the one a mail provider decides is bulk
 * mail. The header is a property of *how* a notification is sent, not of what
 * it says, so it belongs where the sending happens.
 *
 * 🛑 **Scoped to {@see Notifications}' own sends by a static set around the
 * call**, rather than added to every outgoing message. A password reset and an
 * invitation are transactional: advertising an unsubscribe on them would offer
 * to stop mail that this subsystem does not send and cannot stop, and a
 * header that lies about what a link does is worse than no header.
 *
 * 🛑 **Safe only because these notifications are synchronous.** None of
 * `App\Notifications`' classes implements `ShouldQueue`, so the send happens
 * inside {@see self::during()}; a queued one would run in another process with
 * the static unset and silently lose its header.
 * `UnsubscribeTest::test_no_notification_in_the_subsystem_is_queued()`
 * asserts the premise rather than leaving it as a comment.
 */
final class AttachUnsubscribeHeader
{
    private static ?User $user = null;

    private static ?NotificationEvent $event = null;

    /**
     * Run a send with the headers attached to whatever mail it produces.
     *
     * @template TReturn
     *
     * @param  \Closure(): TReturn  $send
     * @return TReturn
     */
    public static function during(User $user, NotificationEvent $event, \Closure $send): mixed
    {
        $previousUser = self::$user;
        $previousEvent = self::$event;

        self::$user = $user;
        self::$event = $event;

        try {
            return $send();
        } finally {
            self::$user = $previousUser;
            self::$event = $previousEvent;
        }
    }

    /** Whether a send is in progress; read by the tests and by nothing else. */
    public static function active(): bool
    {
        return self::$user instanceof User;
    }

    /** Add RFC 8058's unsubscribe headers to a notification mail, unless it has its own. */
    public function handle(MessageSending $event): void
    {
        $user = self::$user;

        if (! $user instanceof User) {
            return;
        }

        $headers = $event->message->getHeaders();

        if ($headers->has('List-Unsubscribe')) {
            return;     // the notification said it itself; do not say it twice
        }

        $headers->addTextHeader('List-Unsubscribe', '<'.UnsubscribeLinks::for($user, self::$event).'>');

        /*
         * RFC 8058's one-click. The value is the literal string the RFC
         * specifies, not a URL — a client posts it as the body to the URL
         * above, which is why {@see \App\Http\Controllers\UnsubscribeController}
         * accepts POST and why the route carries no CSRF token: the poster is
         * a mail provider, not a browser with a session.
         */
        $headers->addTextHeader('List-Unsubscribe-Post', 'List-Unsubscribe=One-Click');
    }
}
