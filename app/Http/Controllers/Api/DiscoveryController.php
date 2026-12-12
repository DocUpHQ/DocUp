<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Api\Presenter;
use App\Api\RateLimits;
use App\Http\Controllers\Api\Concerns\ResolvesTokenActor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * `GET /api/v3` — what this API is, what it will let you do, and how fast
 * (§8.19.1, §8.19.2).
 *
 * 🛑 **This exists because §8.19.2 says "documented" rate limits.** The limits
 * were four integer literals in a service provider: enforced correctly and
 * readable nowhere, so a CI script discovered its budget by being refused and
 * had no way to tell a 429 from a fault. {@see RateLimits} is now the one
 * declaration, this publishes it, and `RateLimitTest` ties both to the
 * behaviour so a drift fails rather than misleads.
 *
 * 🛑 **It also answers "which credential am I".** A pipeline holding a token
 * from a secret store cannot otherwise tell what it is holding: not its scope,
 * not its capabilities, not when it expires. That turns a credential about to
 * lapse into a failed deploy rather than a warning, and it turns a
 * mis-provisioned narrow token into a 403 somebody debugs as a bug in DocUp.
 * Nothing here is a disclosure — the caller is holding the thing being
 * described — and {@see Presenter::apiToken()} publishes no field derived from
 * the secret.
 *
 * 🛑 **No capability is required, deliberately.** Every other route in the
 * credentialed group names one, and a `token.can:` here would mean a token
 * could be refused a description of itself: an operator debugging why their
 * narrow credential fails would be refused the answer by the same narrowness.
 * The credential is still required — `api.token` rejects a wrong one — so this
 * publishes nothing to an anonymous caller.
 */
final class DiscoveryController
{
    use ResolvesTokenActor;

    /** What this API is, what the token may do with it, and its rate limits (§8.19.1, §8.19.2). */
    public function __invoke(Request $request): JsonResponse
    {
        return new JsonResponse([
            /*
             * v3 and not v1: §8.19.1 names "REST API v3" because an importer
             * or a CI script written against Read the Docs' v3 should find the
             * shape it expects at the path it expects (§3, §20.4).
             */
            'version' => 'v3',
            'rate_limits' => RateLimits::published(),
            'token' => Presenter::apiToken($this->actingToken($request)),
        ]);
    }
}
