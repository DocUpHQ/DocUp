<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\OAuth;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The consent step before there is a consent screen: it refuses.
 *
 * Fails closed with RFC 6749's `access_denied`, sent to the client's verified
 * redirect, until the clients ticket (RM-362) binds a screen that can ask.
 * The reader has signed in by now, so the request is spent: nothing can
 * resume it once a screen exists.
 */
final readonly class NoAgentConsent implements AgentConsent
{
    /** @param  PendingAuthorizations  $pending  spends the request it refuses */
    public function __construct(private PendingAuthorizations $pending) {}

    public function ask(Request $request, PendingAuthorization $pending, AuthorizationRequest $authorization): Response
    {
        return new RedirectResponse($this->pending->refuse(
            $pending,
            'Readers cannot consent to agents on this installation yet.',
        ));
    }
}
