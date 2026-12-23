<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\OAuth;

use App\Exceptions\OAuthError;
use App\OAuth\AuthorizationPrompt;
use App\OAuth\AuthorizationRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * `/oauth/authorize` (§8.24.10): validate, then hand the reader to sign-in
 * and consent. A code is issued only from there.
 */
final readonly class AuthorizeController
{
    /**
     * @param  AuthorizationRequests  $requests  the checks, in their safe order
     * @param  AuthorizationPrompt  $prompt  sign-in and consent
     */
    public function __construct(
        private AuthorizationRequests $requests,
        private AuthorizationPrompt $prompt,
    ) {}

    /** Answer an authorization request. */
    public function __invoke(Request $request): Response
    {
        try {
            $authorization = $this->requests->validate($request);
        } catch (OAuthError $error) {
            return $this->refuse($error);
        }

        return $this->prompt->respond($request, $authorization);
    }

    /**
     * 🛑 An error goes to the client's redirect only once that redirect is
     * proven, and only to the one the server built from the client's
     * registration; before that it is shown here, with no link onward.
     */
    private function refuse(OAuthError $error): Response
    {
        if ($error->location !== null) {
            return new RedirectResponse($error->location);
        }

        return new Response(
            'This sign-in link is not valid ('.$error->error.'). Return to the application and try again.',
            400,
            ['Content-Type' => 'text/plain; charset=utf-8', 'Cache-Control' => 'no-store'],
        );
    }
}
