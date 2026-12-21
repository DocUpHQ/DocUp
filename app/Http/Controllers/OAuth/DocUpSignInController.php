<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\OAuth;

use App\Models\User;
use App\OAuth\AgentSignIn;
use App\OAuth\AuthorizingReader;
use App\OAuth\PendingAuthorizations;
use App\OAuth\SignInPages;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * §8.24.8's `portal_session` leg: a DocUp user, signed in to the dashboard.
 *
 * Behind `auth`, so a reader who is not signed in goes through the
 * dashboard's own sign-in, with its second factor, and returns here. 🛑 The
 * `web` group's `RequireMfaEnrolment` holds a user whose role obliges MFA
 * (§8.13.4) here as on every dashboard page, so an agent cannot be connected
 * by an account that has not enrolled.
 *
 * The user is recorded as the reader, never their roles (§19/60): what the
 * agent may read is decided per project, at each request, as for the user on
 * a documentation origin.
 */
final readonly class DocUpSignInController
{
    /** @param  PendingAuthorizations  $pending  the requests waiting for their readers */
    public function __construct(private PendingAuthorizations $pending) {}

    /** Record the signed-in user on this browser's pending request. */
    public function __invoke(Request $request): Response
    {
        $user = $request->user();
        $pending = $this->pending->forBrowser($request);

        if (! $user instanceof User || $pending === null) {
            return SignInPages::expired();
        }

        $claim = $this->pending->signIn($pending->id, AuthorizingReader::user($user->id));

        return $claim === null ? SignInPages::expired() : SignInPages::redirect(AgentSignIn::continueUrl($claim));
    }
}
