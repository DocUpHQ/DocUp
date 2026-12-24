<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Responses;

use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * Every way a dashboard session ends sends the person to the sign-in page,
 * which tells them why (RM-330, RM-344).
 *
 * 🛑 An Inertia request is answered with Inertia's "go to this address"
 * (409 and `X-Inertia-Location`), never with a redirect or a 401. Inertia
 * follows a redirect inside its request and shows whatever arrives that is
 * not one of its pages in a full-screen overlay: the public index after
 * signing out (RM-330), or a bare 401 after the idle limit (RM-344). A full
 * page load of the sign-in page is the only answer that leaves the person
 * somewhere they can act.
 *
 * No `intended` address is kept for an Inertia request. It is a click made
 * after the session ended, not a link the person followed to get here, and
 * signing in again lands on their organisation (RM-329).
 */
final class SignedOut
{
    /** The session key the sign-in page reads its notice from. */
    public const string REASON = 'docup.signed_out';

    /** They used the account menu. */
    public const string BY_CHOICE = 'choice';

    /** §8.13.3's idle limit passed. */
    public const string IDLE = 'idle';

    /** §8.13.3's absolute limit passed. */
    public const string ABSOLUTE = 'absolute';

    /** The session had already ended, here or in another tab. */
    public const string ENDED = 'ended';

    /**
     * Flash the reason and send the person to the sign-in page.
     *
     * @param  self::BY_CHOICE|self::IDLE|self::ABSOLUTE|self::ENDED  $reason
     */
    public static function toSignIn(Request $request, string $reason): Response
    {
        $request->session()->flash(self::REASON, $reason);

        // §8.13.6 (RM-694): the history this session's pages left is unreadable once it ends.
        Inertia::clearHistory();

        if ($request->headers->has('X-Inertia')) {
            return Inertia::location(route('login'));
        }

        return $reason === self::BY_CHOICE
            ? redirect()->route('login')
            : redirect()->guest(route('login'));
    }

    /**
     * The reason flashed for this request, if it is one this class set.
     *
     * @return self::BY_CHOICE|self::IDLE|self::ABSOLUTE|self::ENDED|null
     */
    public static function reason(Request $request): ?string
    {
        $reason = $request->session()->get(self::REASON);

        return in_array($reason, [self::BY_CHOICE, self::IDLE, self::ABSOLUTE, self::ENDED], true)
            ? $reason
            : null;
    }
}
