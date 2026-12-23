<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\OAuth;

use App\Exceptions\OAuthError;
use App\OAuth\AgentConsent;
use App\OAuth\AuthorizationRequests;
use App\OAuth\PendingAuthorizations;
use App\OAuth\SignInPages;
use App\Readers\ReaderInput;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Where every sign-in leg returns (§8.24.8): the browser claims the sign-in,
 * the request is checked again, and the reader is asked to consent.
 *
 * 🛑 The claim is accepted only by the browser whose dashboard session began
 * the request ({@see PendingAuthorizations::claim()}). A claim arriving
 * anywhere else spends the request, so a provider login completed in a
 * victim's browser from an attacker's link grants nothing to either.
 */
final readonly class ContinueAuthorizationController
{
    /**
     * @param  PendingAuthorizations  $pending  the requests waiting for their readers
     * @param  AuthorizationRequests  $requests  checks the request again after the sign-in
     * @param  AgentConsent  $consent  the consent step (RM-362)
     */
    public function __construct(
        private PendingAuthorizations $pending,
        private AuthorizationRequests $requests,
        private AgentConsent $consent,
    ) {}

    /** Claim the sign-in, then ask for consent. */
    public function __invoke(Request $request): Response
    {
        $claim = ReaderInput::string($request->query('claim'));

        if ($claim === null) {
            return SignInPages::expired();
        }

        $pending = $this->pending->claim($request, $claim);

        if ($pending === null) {
            $this->pending->spendClaim($claim);

            return SignInPages::expired();
        }

        try {
            $authorization = $this->requests->resume($request, $pending);
        } catch (OAuthError) {
            return SignInPages::unavailable();
        }

        if ($authorization === null) {
            // The client went away while the reader signed in: spent, and no redirect to it.
            $this->pending->refuse($pending, 'The client is no longer allowed.');

            return SignInPages::expired();
        }

        return $this->consent->ask($request, $pending, $authorization);
    }
}
