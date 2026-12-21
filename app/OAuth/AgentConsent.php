<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\OAuth;

use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The consent step (§8.24.11, RM-362), reached once the reader signed in and
 * this browser claimed the sign-in (§8.24.8).
 *
 * 🛑 "Consent is never skipped." An implementation issues a code, through
 * {@see PendingAuthorizations::issue()}, only after the reader agreed on a
 * screen that names the client, the host of its identifier URL, the
 * organisation, what the client may read and for how long, and that what it
 * reads is sent to the client's own service.
 */
interface AgentConsent
{
    /**
     * Ask the reader, and answer the browser.
     *
     * @param  PendingAuthorization  $pending  claimed: its reader is set
     * @param  AuthorizationRequest  $authorization  re-checked by {@see AuthorizationRequests::resume()}
     */
    public function ask(Request $request, PendingAuthorization $pending, AuthorizationRequest $authorization): Response;
}
