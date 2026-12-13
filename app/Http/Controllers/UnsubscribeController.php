<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\User;
use App\Notifications\NotificationEvent;
use App\Notifications\SuppressionReason;
use App\Notifications\Suppressions;
use App\Notifications\UnsubscribeLinks;
use App\Support\Uuid;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * §8.18.4's unsubscribe handling.
 *
 * 🛑 **No session, and that is the requirement rather than a shortcut.** The
 * person clicking this is in a mail client, often on a different device, and
 * frequently because they no longer want anything to do with this
 * installation. An unsubscribe behind a login is an unsubscribe that sends
 * them to a password reset, and the next thing they do is mark the mail as
 * spam — which costs the installation's domain its deliverability for
 * everybody. {@see UnsubscribeLinks} signs the URL; the
 * `signed` middleware is the whole authorisation.
 *
 * 🛑 **GET acts, and the reason is RFC 8058 rather than REST.** A mail client
 * following `List-Unsubscribe` with a `mailto:` is not available here, and the
 * one-click `List-Unsubscribe-Post` header makes a POST — so both verbs reach
 * this and both record the stop. A GET that only showed a confirmation page
 * would be an unsubscribe that silently does nothing for every client that
 * prefetches the link, because the prefetch would consume the confirmation and
 * the person would never see it.
 */
final class UnsubscribeController extends Controller
{
    /** @param  Suppressions  $suppressions  the addresses that must not be mailed (§8.18.4) */
    public function __construct(private readonly Suppressions $suppressions) {}

    /**
     * Unsubscribe from a mail's link, with no session: the link's signature is the whole
     * authorisation (§8.18.4).
     */
    public function __invoke(Request $request, string $user, ?string $event = null): JsonResponse
    {
        $bytes = Uuid::tryToBytes($user);

        /*
         * 🛑 404 and not 400 for a malformed identifier, and the same 404 for
         * a user who no longer exists. §8.2.2's rule: a link in a mailbox is a
         * link an attacker can also hold, and distinguishing "no such user"
         * from "bad identifier" turns a signed URL into an account oracle.
         */
        if ($bytes === null) {
            abort(404);
        }

        $subject = User::query()->whereKey($bytes)->first();

        if (! $subject instanceof User) {
            abort(404);
        }

        $address = $subject->email;

        if ($address === '') {
            abort(404);
        }

        $narrowed = $event === null ? null : NotificationEvent::tryFrom($event);

        /*
         * An unknown event identifier stops everything rather than nothing.
         * The alternative is a link that silently fails after a case is
         * renamed — and §8.18.1's identifiers are a published contract
         * precisely because they appear in places like this that outlive a
         * release.
         */
        $this->suppressions->record(
            address: $address,
            reason: SuppressionReason::Unsubscribed,
            event: $narrowed,
            detail: 'unsubscribe link',
        );

        return new JsonResponse([
            'unsubscribed' => true,
            'event' => $narrowed?->value,
            'scope' => $narrowed === null ? 'all_notifications' : 'one_event',
            'message' => $narrowed === null
                ? 'You will not receive notification email from this installation.'
                : 'You will not receive email about '.$narrowed->value.' from this installation.',
        ]);
    }
}
