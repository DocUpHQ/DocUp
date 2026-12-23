<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\OAuth;

use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * §8.24.8's sign-in step: hold the validated request for this browser and
 * send the reader to choose how to sign in.
 *
 * The request is held server-side and named by the dashboard session
 * ({@see PendingAuthorizations}), so a refresh of the choice page or a
 * sign-in that leaves for an identity provider needs nothing from the URL.
 * Consent follows sign-in ({@see AgentConsent}); a code is issued only there.
 */
final readonly class SignInPrompt implements AuthorizationPrompt
{
    /** @param  PendingAuthorizations  $pending  holds the request for this browser */
    public function __construct(private PendingAuthorizations $pending) {}

    public function respond(Request $request, AuthorizationRequest $authorization): Response
    {
        $this->pending->open($request, $authorization);

        return SignInPages::redirect(route('oauth.sign_in', absolute: false));
    }
}
