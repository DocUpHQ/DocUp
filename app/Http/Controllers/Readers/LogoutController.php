<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Readers;

use App\Readers\ReaderCookies;
use App\Readers\ReaderHandoff;
use App\Readers\ReaderInput;
use App\Readers\ReaderRejection;
use App\Readers\ReaderSessions;
use App\Serving\RoutingSnapshotLoader;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Ending a reader session on **this** origin.
 *
 * 🛑 §17's exit criterion, and the whole point of §8.12.10's per-origin design:
 * "Logging out of project A leaves project B signed in." There is no global
 * reader logout and there cannot be one, because there is no cookie that spans
 * the origins — which is the same fact that made the handoff necessary in the
 * first place.
 *
 * 🛑 **POST only.** A `GET` logout is triggerable by any `<img>` on any site,
 * which turns signing readers out into a one-line attack. The documentation
 * origin has no CSRF token — `routes/docs.php` admits no `web` group — so the
 * method is the whole of the protection, and it is enough: the worst a forged
 * POST achieves is a reader who has to sign in again, and the session is
 * revoked server-side either way.
 *
 * 🛑 And `Clear-Site-Data` is **not** sent, under any circumstances. §8.14.17:
 * "`Clear-Site-Data: "cookies"` MUST NEVER be sent on a documentation host —
 * its scope spans the whole registrable domain and would log out every tenant
 * on it." One `Set-Cookie` expiry per row of §12.4 does the job with no blast
 * radius.
 */
final readonly class LogoutController
{
    /**
     * @param  RoutingSnapshotLoader  $snapshots  the host's routing snapshot, the serving path's
     *                                            one database read (§8.9.1)
     * @param  ReaderSessions  $sessions  the server-side reader sessions (§12.4)
     */
    public function __construct(
        private RoutingSnapshotLoader $snapshots,
        private ReaderSessions $sessions,
    ) {}

    /** End the reader's session on this origin, and on no other (§8.12.10). */
    public function __invoke(Request $request): Response
    {
        $snapshot = $this->snapshots->load((string) $request->getHost());

        if (! $snapshot->servable || $snapshot->domainId === null) {
            return ReaderRejection::notFound();
        }

        // §8.12.23: a `return` given as a list is read as none, never cast.
        $returnPath = ReaderHandoff::safeReturnPath(ReaderInput::string($request->input('return')) ?? '/');
        $handle = $request->cookies->get(ReaderCookies::SESSION);

        if (is_string($handle) && $handle !== '') {
            $match = $snapshot->matchFor($returnPath);

            /*
             * 🛑 Resolved against the mount, so a handle can only end a session
             * on the project and domain it belongs to. Without the project in
             * the lookup, a reader holding a session on project A could post a
             * logout naming project B's path and the handle would simply not
             * match — which is the behaviour wanted, but by accident rather
             * than by construction.
             */
            if ($match !== null) {
                $session = $this->sessions->resolve(
                    $handle,
                    $match->mount->project->id,
                    $snapshot->domainId,
                );

                if ($session !== null) {
                    /*
                     * 🛑 Bumps `identity_epoch` for this project only, which is
                     * what makes the outstanding grant in the reader's own
                     * cookie stop verifying on the next request — §8.12.15's
                     * "takes effect on the next request", with no purge.
                     */
                    $this->sessions->revoke($session, 'reader_logout');
                }
            }
        }

        $response = new RedirectResponse($returnPath, 302, [
            'Cache-Control' => 'private, no-store',
            'Vary' => 'Cookie',
            'X-Robots-Tag' => 'noindex, nofollow',
        ]);

        /*
         * 🛑 Every one of §12.4's documentation-origin cookies, read from the
         * table rather than listed here, because a list here is how the share
         * cookie came to be left out (C-09).
         *
         * The state cookie: a logout that left a stale verifier behind would
         * make the next sign-in start at attempt two, and the loop breaker
         * would refuse the reader's first honest try.
         *
         * The share cookie: signing out is the reader telling this browser to
         * stop reading as them, and a share link left behind would let the
         * next person at a shared machine keep reading whatever the link
         * covers until it expires, which may be weeks away. Dropping it costs
         * a reader who still holds the link nothing: a link is counted on
         * every request it authorises, so opening it again costs the use the
         * next page would have cost anyway.
         */
        foreach (ReaderCookies::documentationOrigin() as $name) {
            $response->headers->setCookie(ReaderCookies::forget($name));
        }

        return $response;
    }
}
