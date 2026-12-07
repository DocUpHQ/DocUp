<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Api\Concerns;

use App\Models\ApiToken;
use Illuminate\Http\Request;

/**
 * Resolving a token that belongs to the **credential's own holder** (§8.19.2).
 *
 * 🛑 A trait shared by two controllers rather than a method copied into each,
 * and the reason is the thing being resolved. §8.19.2's token family is split
 * across `ApiTokenController` and `ApiTokenRotationController` because the Pest
 * `laravel` preset holds a controller to the resource verbs and rotation is not
 * one of them — a constraint about naming, which must not become a second
 * ownership check. The copy is where somebody resolves the token by identifier
 * alone, and the identifier is a UUIDv7: guessable by construction, which is
 * exactly why §9.1.4 keeps security tokens out of that scheme.
 *
 * Nests the two traits it depends on, so a controller cannot acquire this
 * method without the resolver and the actor it is built from.
 */
trait ResolvesOwnTokens
{
    use ResolvesApiSubjects;
    use ResolvesTokenActor;

    /**
     * A token of the credential's own holder, or 404.
     *
     * Through {@see ResolvesApiSubjects::locateWithin()}, so another user's
     * token in the same organisation is "no such thing" rather than
     * "forbidden" — §8.2.2's rule applied inside a tenant, where what is being
     * concealed is not another organisation's project but whether a colleague
     * holds a credential by that identifier.
     */
    protected function ownToken(Request $request, string $reference): ApiToken
    {
        /** @var ApiToken $found */
        $found = $this->locateWithin(
            ApiToken::class,
            $reference,
            'user_id',
            $this->actingToken($request)->user_id,
        );

        return $found;
    }
}
