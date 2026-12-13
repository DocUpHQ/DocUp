<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Auth\RoleResolver;
use App\Auth\SessionStamps;
use App\Listeners\StampAuthenticatedSession;
use App\Models\User;
use App\Support\Invalidation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * §8.13.3's other half: "identifier regenerated on authentication **and on
 * privilege change**, with a permission epoch compared on every request"
 * (Phase 40, RM-79).
 *
 * Authentication was always covered: {@see StampAuthenticatedSession}
 * regenerates on the `Login` event. A privilege change is not an event this
 * request saw. It happened in somebody else's request, often to somebody
 * else's session. So the change bumps the person's `users.permission_epoch`
 * ({@see Invalidation::bumpPermission()}), every session is stamped with the
 * epoch its identifier was issued under, and this compares the two on every
 * request.
 *
 * 🛑 **What regeneration does and does not do.** It retires the identifier the
 * privilege was granted or removed under: the first request after the change
 * is issued a new identifier and the old record is destroyed. So at most one
 * holder of a copied identifier keeps the session across an elevation, and if
 * that is not the person, the person is signed out rather than left sharing an
 * elevated session with whoever holds the copy. It does not decide what the
 * person may do: the dashboard resolves roles from `role_assignments` on every
 * request ({@see RoleResolver}), so there is no permission cache for a stale
 * epoch to protect. The comparison costs no query, because the epoch is a
 * column of the user row the session guard has already loaded.
 *
 * 🛑 `regenerate(true)`: the old record is **destroyed**, not left behind. The
 * default keeps it, and a kept record is the old identifier still working,
 * which is the one thing this exists to prevent. The CSRF token is rotated
 * with it, as it is at login.
 */
final class RegenerateSessionOnPrivilegeChange
{
    /**
     * Regenerate the session when its stamp differs from the user's epoch.
     *
     * @param  \Closure(Request): Response  $next
     */
    public function handle(Request $request, \Closure $next): Response
    {
        $user = Auth::user();

        /*
         * No dashboard user, no dashboard session to regenerate. A bearer
         * token has no session at all, and §8.12.1 keeps readers out of
         * `users`, so neither is this middleware's concern.
         */
        if (! $user instanceof User || ! $request->hasSession()) {
            return $next($request);
        }

        $session = $request->session();
        $current = SessionStamps::permissionEpochOf($user);

        /*
         * 🛑 Inequality, not "greater than". A missing stamp — a session
         * issued before this control existed, or by a path that forgot to
         * stamp — is treated as a change, which is the fail-closed reading
         * SessionStamps promises for every stamp it names. So is a stamp
         * above the current epoch, which only a restored backup produces: the
         * identifier predates whatever the restore rewound, and the cheap
         * answer to "which privileges was it issued under" is a new one.
         */
        if ($session->get(SessionStamps::PERMISSION_EPOCH) !== $current) {
            $session->regenerate(true);
            $session->put(SessionStamps::PERMISSION_EPOCH, $current);
        }

        return $next($request);
    }
}
