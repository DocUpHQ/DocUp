<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Branding\CredentialPageBranding;
use App\Models\User;
use App\Notifications\NotificationEvent;
use App\Notifications\SuppressionReason;
use App\Notifications\Suppressions;
use App\Notifications\UnsubscribeLinks;
use App\Support\Uuid;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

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
 * 🛑 **Only POST acts** (RM-630, RFC 8058). A mail gateway fetches every URL
 * in a message, headers included, before delivery, and a GET that acted let it
 * unsubscribe the person for good. So a GET shows a page naming the
 * notification, with a button that posts to the same signed address, and the
 * one-click `List-Unsubscribe-Post` a mailbox provider makes is the POST. An
 * earlier note here argued that a prefetch would "consume" a confirmation
 * page; a page with a button is not consumed by being fetched.
 */
final class UnsubscribeController extends Controller
{
    /** @param  Suppressions  $suppressions  the addresses that must not be mailed (§8.18.4) */
    public function __construct(private readonly Suppressions $suppressions) {}

    /**
     * Unsubscribe from a mail's link, with no session: the link's signature is the whole
     * authorisation (§8.18.4).
     */
    public function __invoke(Request $request, string $user, ?string $event = null): JsonResponse|Response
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
        if ($request->isMethod('GET')) {
            return $this->page($request, $narrowed, done: false);
        }

        $this->suppressions->record(
            address: $address,
            reason: SuppressionReason::Unsubscribed,
            event: $narrowed,
            detail: 'unsubscribe link',
        );

        // A person who pressed the page's button sees the page again; a mailbox provider's one-click POST gets JSON.
        if (! $request->expectsJson() && $request->input('List-Unsubscribe') !== 'One-Click') {
            return $this->page($request, $narrowed, done: true);
        }

        return new JsonResponse([
            'unsubscribed' => true,
            'event' => $narrowed?->value,
            'scope' => $narrowed === null ? 'all_notifications' : 'one_event',
            'message' => $narrowed === null
                ? 'You will not receive notification email from this installation.'
                : 'You will not receive email about '.$narrowed->value.' from this installation.',
        ]);
    }

    /** The page a link opens, or the one shown after its button was pressed (RM-630). */
    private function page(Request $request, ?NotificationEvent $event, bool $done): Response
    {
        $key = ($done ? 'auth.unsubscribe.done_' : 'auth.unsubscribe.intro_').($event === null ? 'all' : 'one');

        return Inertia::render('Auth/Unsubscribe', [
            'installationName' => config('app.name', 'DocUp'),
            'branding' => CredentialPageBranding::resolve()->toProps(),
            'action' => $done ? '' : $request->fullUrl(),
            'intro' => (string) __($key, ['event' => $event->value ?? '']),
            'done' => $done,
            't' => __('auth.unsubscribe'),
        ]);
    }
}
