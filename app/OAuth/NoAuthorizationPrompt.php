<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\OAuth;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The prompt before readers can sign in and consent here: it refuses.
 *
 * Fails closed with RFC 6749's `access_denied`, sent to the client's
 * verified redirect, until the principals and clients tickets (RM-361,
 * RM-362) bind a prompt that can ask a reader.
 */
final readonly class NoAuthorizationPrompt implements AuthorizationPrompt
{
    public function respond(Request $request, AuthorizationRequest $authorization): Response
    {
        return new RedirectResponse($authorization->redirect([
            'error' => 'access_denied',
            'error_description' => 'Readers cannot authorise agents on this installation yet.',
        ]));
    }
}
