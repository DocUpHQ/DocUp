<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Auth\Capability;
use App\Auth\SessionStamps;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Step-up re-authentication (§8.13.5).
 *
 * §8.13.5: within **5 minutes** for mutations to authentication providers,
 * domains, visibility, share grants, token minting and audit export; **15
 * minutes** otherwise.
 *
 * 🛑 Why two windows rather than one. A single long window makes the control
 * theatre — a session stolen an hour in still holds it. A single short window
 * makes every ordinary edit re-prompt, and a product that asks for a password
 * ten times an hour trains people to type it without reading the page, which
 * is how phishing works. The split puts the friction where the damage is.
 *
 * Used as `stepup:5` or `stepup:<capability>`, so a route declares which
 * sensitivity applies rather than this class holding a list of route names that
 * drifts from the routes.
 */
final class RequireRecentAuthentication
{
    public const SENSITIVE_MINUTES = SessionStamps::SENSITIVE_MINUTES;

    public const ROUTINE_MINUTES = 15;

    /**
     * 🛑 The §8.13.5 list, as capabilities rather than route names.
     *
     * Expressed this way so the window follows the *power being exercised*. A
     * list of route names has to be updated whenever a route is added, and the
     * failure of forgetting is silent: the new route gets the lenient window
     * and nobody notices.
     *
     * @var list<string>
     */
    /**
     * 🛑 §8.13.5's six areas, complete. One entry per area, and the comment
     * names the area so a reader can check the list against the requirement
     * rather than against the code.
     *
     * This list was four entries until Phase 37, carrying a note that domains
     * and share grants would "join this list when they exist, in Phases 10 and
     * 21". Both phases shipped; nobody came back. Phase 37's ASVS matrix found
     * it while mapping V7.5.1, because that requirement asks the question from
     * outside - "is full re-authentication required before modifying sensitive
     * attributes" - and answering it meant reading §8.13.5's list rather than
     * this one.
     *
     * The two added entries are latent today: no dashboard route mutates a
     * domain or a share grant yet, and the API is token-authenticated, where
     * re-authentication is not a thing a caller can do. They are here anyway,
     * because the day that route lands the window is already right - and
     * `SessionSecurityTest` now enumerates the six AREAS, so a fifth area
     * added to §8.13.5 fails a test instead of being noticed two phases later.
     */
    private const SENSITIVE = [
        'installation.idp.manage',      // authentication providers
        'organisation.domain.manage',   // domains
        'project.visibility.update',    // visibility
        'organisation.component.manage', // share grants (component grants are the surface today)
        'token.mint',                   // token minting
        'installation.audit.export',    // audit export
    ];

    /**
     * Ask for re-authentication when the last one is older than the window
     * (§8.13.5).
     *
     * @param  \Closure(Request): Response  $next
     * @param  string|null  $for  the window: minutes, a capability, or null for
     *                            the routine one; an unrecognised value gets the
     *                            short window
     */
    public function handle(Request $request, \Closure $next, ?string $for = null): Response
    {
        if (! Auth::check()) {
            return $next($request);
        }

        $window = $this->windowFor($for);
        $fresh = SessionStamps::confirmedWithin($request->session(), $window);

        if (! $fresh) {
            if ($request->expectsJson()) {
                /*
                 * 403 with a machine-readable reason, not 401: the credentials
                 * are valid and the session is live, so 401 would send an API
                 * client into a re-login loop it cannot complete. What is
                 * missing is a recent interactive confirmation, which only a
                 * human at a browser can give — and saying so is the difference
                 * between a client that surfaces the problem and one that
                 * retries for ever.
                 */
                return response()->json([
                    'message' => 'Re-authentication required.',
                    'reason' => 'step_up_required',
                    'window_minutes' => $window,
                ], 403);
            }

            // RM-68: where to come back to after confirming, in the session key
            // `redirect()->intended()` reads. It was flashed as `intended`,
            // which nothing read, so a confirmation landed on the dashboard
            // home. Only a GET can be replayed by a redirect; anything else
            // returns to the page the form was on.
            redirect()->setIntendedUrl($request->isMethod('GET') ? $request->fullUrl() : url()->previous());

            return redirect()->route('password.confirm');
        }

        return $next($request);
    }

    /**
     * Minutes allowed for the given sensitivity.
     *
     * Accepts an explicit integer, a capability string, or nothing. An
     * unrecognised value gets the **short** window: a typo in a route
     * declaration must not silently widen the control.
     */
    private function windowFor(?string $for): int
    {
        if ($for === null) {
            return self::ROUTINE_MINUTES;
        }

        if (ctype_digit($for)) {
            return max(1, min((int) $for, self::ROUTINE_MINUTES));
        }

        if (in_array($for, self::SENSITIVE, true)) {
            return self::SENSITIVE_MINUTES;
        }

        // A known capability that is not on the sensitive list is routine.
        if (Capability::tryFrom($for) instanceof Capability) {
            return self::ROUTINE_MINUTES;
        }

        return self::SENSITIVE_MINUTES;
    }

    /** Whether a capability is on the §8.13.5 sensitive list. */
    public static function isSensitive(Capability $capability): bool
    {
        return in_array($capability->value, self::SENSITIVE, true);
    }
}
