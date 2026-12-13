<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Api\Presenter;
use App\Auth\ApiTokens;
use App\Auth\Exceptions\TokenRejected;
use App\Http\Controllers\Api\Concerns\ResolvesOwnTokens;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * §8.13.6's overlap rotation, over §8.19.1's API.
 *
 * Its own single-action controller for the reason `WebhookEndpointRotationController`
 * is: the Pest `laravel` preset holds a class under `App\Http\Controllers` to
 * the resource verbs, correctly, and `rotate` is not one of them.
 *
 * 🛑 **Rotation returns a PLAINTEXT, which is what makes it an escalation
 * surface and not a convenience.** A narrow credential permitted to rotate a
 * broader token of its own holder would be handed a working broad credential,
 * and {@see TokenRejected::notYours()} would not refuse it — the holder is the
 * same person. The request names no capabilities at all, so there is nothing in
 * it that looks like a privilege to check, which is precisely why the clamp
 * lives in {@see ApiTokens::rotateOnBehalfOf()} and an architecture test counts
 * it.
 */
final class ApiTokenRotationController
{
    use ResolvesOwnTokens;

    /** @param  ApiTokens  $tokens  the one minter and verifier of API tokens (§8.13.6) */
    public function __construct(private readonly ApiTokens $tokens) {}

    /**
     * @throws TokenRejected
     */
    public function __invoke(Request $request, string $token): JsonResponse
    {
        $validated = $request->validate([
            'expires_at' => ['sometimes', 'nullable', 'date'],
            'overlap_until' => ['sometimes', 'nullable', 'date'],
        ]);

        [$successor, $plaintext] = $this->tokens->rotateOnBehalfOf(
            credential: $this->actingToken($request),
            token: $this->ownToken($request, $token),
            expiresAt: isset($validated['expires_at']) && is_string($validated['expires_at'])
                ? Carbon::parse($validated['expires_at'])
                : null,
            /*
             * 🛑 May only SHORTEN the predecessor's life. The service refuses an
             * extension (`token.overlap_extended`), because rotating in a
             * circle with a longer window each time reaches past §8.13.6's
             * 365-day cap one window at a time.
             */
            overlapUntil: isset($validated['overlap_until']) && is_string($validated['overlap_until'])
                ? Carbon::parse($validated['overlap_until'])
                : null,
        );

        return new JsonResponse([
            'data' => Presenter::apiToken($successor),
            /* The one field in the API that is a secret. See `ApiTokenController`. */
            'token' => $plaintext,
        ], 201);
    }
}
