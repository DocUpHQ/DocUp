<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\OAuth;

use App\Http\Controllers\OAuth\ConsentController;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * §8.24.11's consent, on a page of its own.
 *
 * 🛑 It issues nothing. It leaves the claim's URL for one that carries no
 * one-use value, so the page can be reloaded, and the code is issued only by
 * that page's form ({@see ConsentController}).
 */
final readonly class ConsentScreen implements AgentConsent
{
    /** Send the reader to the consent page. */
    public function ask(Request $request, PendingAuthorization $pending, AuthorizationRequest $authorization): Response
    {
        return SignInPages::redirect(route('oauth.consent', absolute: false));
    }
}
