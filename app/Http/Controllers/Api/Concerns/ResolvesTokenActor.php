<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Api\Concerns;

use App\Auth\Capability;
use App\Auth\RoleResolver;
use App\Http\Middleware\AuthenticateApiToken;
use App\Http\Middleware\RequireTokenCapability;
use App\Models\ApiToken;
use App\Models\Project;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * The audit actor behind a bearer token.
 *
 * 🛑 The **minting user**, not the token. §8.22.5 keeps the audit chain to
 * opaque identifiers, and a token id would be one — but it would answer the
 * wrong question. "Who published this?" has to survive the token being revoked
 * and rotated, and an incident timeline naming a credential rather than a person
 * is a timeline that stops where the investigation starts.
 *
 * A trait rather than a base controller: the three publish endpoints are
 * single-action classes, and giving them a shared parent to inherit one method
 * from would be a hierarchy built for a four-line helper.
 */
trait ResolvesTokenActor
{
    /** @return string|null raw 16 bytes, or null when the system acted */
    protected function actor(Request $request): ?string
    {
        $token = $request->attributes->get(AuthenticateApiToken::ATTRIBUTE);

        return $token instanceof ApiToken ? $token->user_id : null;
    }

    /**
     * 🛑 Whether this request's token may `$capability` across its
     * organisation: the question {@see RequireTokenCapability}
     * asks of a route, asked of a field.
     *
     * All three halves, as there: the token carries the capability, it
     * reaches the organisation, and its holder's live roles still grant it
     * (§8.13.6). A token is a copy of what its holder could do on the day it
     * was minted, so the token alone would let a person since demoted keep
     * reading what their role no longer shows them.
     *
     * @param  Request  $request  the authenticated API request
     * @param  Capability  $capability  what the field needs
     * @param  Project|null  $project  the project it belongs to, for a capability held on one
     * @return bool false without a token, never an exception: a field is
     *              withheld, not the response
     */
    protected function tokenMay(Request $request, Capability $capability, ?Project $project = null): bool
    {
        $token = $request->attributes->get(AuthenticateApiToken::ATTRIBUTE);

        if (! $token instanceof ApiToken
            || ! $token->grants($capability)
            || ! $token->reaches($capability->appliesAtScope(), $project)) {
            return false;
        }

        $holder = $token->user;

        return $holder instanceof User && in_array(
            $capability,
            app(RoleResolver::class)->capabilitiesFor($holder, $project, $token->organisation_id),
            true,
        );
    }

    /**
     * 🛑 The credential that authenticated this request.
     *
     * Needed where an endpoint's authorisation depends on the **token** rather
     * than on its holder. §8.19.1's token endpoint is the case: `ApiTokens`
     * clamps a mint to the capabilities of the minting *user*, which is the
     * right rule in the dashboard where the actor is the user — and through
     * the API the actor is a token whose set may be deliberately narrower than
     * its holder's. A mint that consulted only the holder would let a narrow CI
     * credential issue a broad one, and the narrowing the operator applied
     * would buy nothing.
     *
     * 401 and not 404, for {@see self::organisationFromToken()}'s reason:
     * reaching this without a token means the middleware stack changed.
     */
    protected function actingToken(Request $request): ApiToken
    {
        $token = $request->attributes->get(AuthenticateApiToken::ATTRIBUTE);

        if (! $token instanceof ApiToken) {
            abort(401);
        }

        return $token;
    }

    /**
     * 🛑 The organisation a write lands in, taken from the credential.
     *
     * §8.9.4 forbids any trusted request header or path segment for tenant
     * resolution, so a `store` that creates a root-level row has exactly one
     * honest source for the tenant: the token that authenticated it. Here
     * rather than copied into each controller, because the copy that reads it
     * from the request body instead is the whole requirement's failure.
     *
     * 401 and not 404: the route is behind `api.token`, so reaching this with
     * no token means the middleware stack changed, and a 404 would hide that
     * from whoever changed it.
     *
     * @return string raw 16 bytes
     */
    protected function organisationFromToken(Request $request): string
    {
        $token = $request->attributes->get(AuthenticateApiToken::ATTRIBUTE);

        if (! $token instanceof ApiToken) {
            abort(401);
        }

        return $token->organisation_id;
    }
}
