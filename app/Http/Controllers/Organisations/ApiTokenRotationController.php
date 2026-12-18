<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Organisations;

use App\Auth\ApiTokens;
use App\Auth\Exceptions\TokenRejected;
use App\Http\Controllers\Organisations\Concerns\ManagesOwnTokens;
use App\Projects\RefusalWording;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Replace one of the person's own tokens with a new secret (§8.13.6; RM-320).
 *
 * The same {@see ApiTokens::rotate()} the API's `POST /api/v3/tokens/{token}/rotate`
 * calls: once per token, only by its holder, and the old secret keeps working
 * for the overlap so a pipeline can be moved across without an outage. Its own
 * single-action controller because the Pest `laravel` preset holds a
 * controller to the resource verbs, and rotation is not one.
 */
final class ApiTokenRotationController
{
    use ManagesOwnTokens;

    /** @param  ApiTokens  $tokens  rotates (§8.13.6) */
    public function __construct(private readonly ApiTokens $tokens) {}

    /**
     * Rotate, and show the new secret once.
     *
     * @throws NotFoundHttpException when the person may not create tokens here, or the token is not theirs
     */
    public function __invoke(Request $request, string $organisationSlug, string $token): RedirectResponse
    {
        [$user] = $this->holder($request);

        try {
            [$successor, $plaintext] = $this->tokens->rotate($this->ownToken($user, $token), $user);
        } catch (TokenRejected $refused) {
            return back()->withErrors(['token' => RefusalWording::token($refused->identifier())]);
        }

        return $this->issued($successor, $plaintext);
    }
}
