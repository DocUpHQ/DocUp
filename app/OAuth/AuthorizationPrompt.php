<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\OAuth;

use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * What happens to a valid authorization request: the reader signs in
 * (RM-361) and consents (RM-362), and only then does
 * {@see AuthorizationCodes::issue()} run.
 *
 * 🛑 "Consent is never skipped" (§8.24.11). No implementation may issue a
 * code without the reader having agreed on a screen that names the client,
 * the organisation, what it may read, for how long, and where it goes.
 */
interface AuthorizationPrompt
{
    /** Ask the reader, and answer the browser. */
    public function respond(Request $request, AuthorizationRequest $authorization): Response;
}
