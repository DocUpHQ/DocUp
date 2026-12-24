<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Api\Presenter;
use App\Auth\ApiTokens;
use App\Auth\Capability;
use App\Auth\Exceptions\TokenRejected;
use App\Auth\Scope;
use App\Http\Controllers\Api\Concerns\ResolvesOwnTokens;
use App\Models\ApiToken;
use App\Models\Collection;
use App\Models\Project;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * §8.19.2's bearer tokens (§8.19.1, §8.13.6).
 *
 * 🛑 **This is the endpoint that would have created an escalation, and the
 * reason it is worth saying so is that the control it needed already existed
 * and was the wrong one.** {@see ApiTokens::mint()} refuses to mint beyond
 * the minter's capabilities, resolved against the **user**. That
 * is right in the dashboard, where the actor is a person. Here the actor is a
 * credential, and an operator's whole reason for issuing a narrow one is that
 * it is narrower than they are — so a mint clamped to the holder would have let
 * a CI token carrying `token.mint` issue a token holding everything its human
 * holds. {@see ApiTokens::mintOnBehalfOf()} is the clamp, and the architecture
 * test is what stops a later controller reaching past it.
 *
 * 🛑 **Everything here is scoped to the credential's own holder**, and that is
 * narrower than the capability would allow. `token.mint` and `token.revoke` are
 * organisation-scoped, so a capability check alone would let one person's
 * credential list, rotate and revoke everybody else's. Rotation is already
 * refused by {@see TokenRejected::notYours()} because it returns a plaintext;
 * an endpoint that listed and revoked an organisation's whole credential
 * inventory while refusing to rotate it would be three different scopes wearing
 * one resource name. Administrative revocation across an organisation is a
 * §8.13.5 step-up action in the dashboard, not a thing a long-lived token does.
 *
 * 🛑 **The plaintext is returned once, by `store` here and by
 * {@see ApiTokenRotationController} — nowhere else**, from the value the
 * service hands back, which is the only moment it exists in this process.
 * {@see Presenter::apiToken()} has no branch that could publish it, and no
 * field derived from it.
 */
final class ApiTokenController
{
    use ResolvesOwnTokens;

    /** @param  ApiTokens  $tokens  the one minter and verifier of API tokens (§8.13.6) */
    public function __construct(private readonly ApiTokens $tokens) {}

    /**
     * The credential holder's tokens, with the vocabulary and the limits.
     *
     * 🛑 `mintable` publishes the clamp. §8.10.22's `permitted_names` lesson:
     * a client that cannot ask what it may request discovers the answer one 422
     * at a time, and here the answer is not a property of the installation but
     * of the credential in hand — which nothing else would tell them.
     */
    public function index(Request $request): JsonResponse
    {
        $credential = $this->actingToken($request);

        /** @var list<ApiToken> $tokens */
        $tokens = array_values(
            ApiToken::query()
                ->where('user_id', $credential->user_id)
                ->orderByDesc('created_at')
                ->get()
                ->all(),
        );

        return new JsonResponse([
            'data' => array_map(static fn (ApiToken $t): array => Presenter::apiToken($t), $tokens),
            /*
             * Asked of the enum, and filtered by the enum's own predicate, so
             * §8.13.6's prohibition is published from the same answer that
             * enforces it. A hand-written list here would be a second reader
             * that disagrees the first time a capability is added.
             */
            'capabilities' => array_values(array_map(
                static fn (Capability $c): string => $c->value,
                array_filter(
                    Capability::cases(),
                    static fn (Capability $c): bool => ! $c->isInstallationAdministrative(),
                ),
            )),
            'mintable' => $credential->capabilities,
            'scopes' => array_map(static fn (Scope $s): string => $s->value, Scope::cases()),
            'limits' => [
                'default_lifetime_days' => ApiTokens::DEFAULT_LIFETIME_DAYS,
                'maximum_lifetime_days' => ApiTokens::MAXIMUM_LIFETIME_DAYS,
                'max_cidr_entries' => ApiTokens::MAX_CIDR_ENTRIES,
            ],
        ]);
    }

    /**
     * Mint a token, returning the plaintext **once**.
     *
     * @throws TokenRejected
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'capabilities' => ['required', 'array', 'min:1'],
            'capabilities.*' => ['required', 'string'],
            'expires_at' => ['sometimes', 'nullable', 'date'],
            'scope' => ['sometimes', 'string'],
            // A project or collection token names which; without it, it stored the organisation's id and could do nothing (RM-805, B19-13).
            'scope_id' => ['required_if:scope,project,collection', 'nullable', 'string', 'max:255'],
            'cidr_allowlist' => ['sometimes', 'nullable', 'string', 'max:512'],
        ]);

        $credential = $this->actingToken($request);

        $scope = $this->scope($validated['scope'] ?? null);

        [$token, $plaintext] = $this->tokens->mintOnBehalfOf(
            credential: $credential,
            name: (string) $validated['name'],
            capabilities: $this->capabilities((array) $validated['capabilities']),
            expiresAt: isset($validated['expires_at']) && is_string($validated['expires_at'])
                ? Carbon::parse($validated['expires_at'])
                : null,
            scope: $scope,
            scopeId: $this->scopeId($scope, isset($validated['scope_id']) && is_string($validated['scope_id'])
                ? $validated['scope_id']
                : null),
            cidrAllowlist: isset($validated['cidr_allowlist']) && is_string($validated['cidr_allowlist'])
                ? $validated['cidr_allowlist']
                : null,
        );

        return new JsonResponse([
            'data' => Presenter::apiToken($token),
            /*
             * 🛑 The one field in the API that is a secret, and the only
             * response that carries it. Named `token` rather than nested in
             * `data` so that a client logging `data` does not log the
             * credential, and so that a diff of the two shapes shows which
             * response is the sensitive one.
             */
            'token' => $plaintext,
        ], 201);
    }

    /** One of the tokens held by the acting token's own holder (§8.19.2). */
    public function show(Request $request, string $token): JsonResponse
    {
        return new JsonResponse(['data' => Presenter::apiToken($this->ownToken($request, $token))]);
    }

    /**
     * Revoke a token.
     *
     * 204 rather than the revoked row, because the row is the thing the caller
     * just stopped being able to use and returning it invites a client to read
     * `usable` from a response it did not re-fetch.
     */
    public function destroy(Request $request, string $token): JsonResponse
    {
        $credential = $this->actingToken($request);
        $found = $this->ownToken($request, $token);

        $holder = $credential->user;

        if ($holder === null) {
            abort(401);
        }

        $this->tokens->revoke($found, $holder);

        return new JsonResponse(null, 204);
    }

    /**
     * §8.13.6's capabilities, resolved through the enum.
     *
     * Refused with a stable identifier rather than cast, for
     * {@see RedirectRuleController::store()}'s reason: `Capability::from()` on
     * a typo is a 500, and a 500 is the answer a CI script retries.
     *
     * @param  array<array-key, mixed>  $requested
     * @return list<Capability>
     *
     * @throws TokenRejected
     */
    private function capabilities(array $requested): array
    {
        $resolved = [];

        foreach ($requested as $value) {
            $capability = is_string($value) ? Capability::tryFrom($value) : null;

            if ($capability === null) {
                throw TokenRejected::capabilityUnknown(is_string($value) ? $value : '');
            }

            $resolved[] = $capability;
        }

        return array_values(array_unique($resolved, SORT_REGULAR));
    }

    /**
     * §8.13.6's scope, resolved through the enum.
     *
     * @throws TokenRejected
     */
    private function scope(mixed $requested): Scope
    {
        if ($requested === null) {
            return Scope::Organisation;
        }

        $scope = is_string($requested) ? Scope::tryFrom($requested) : null;

        if ($scope === null) {
            throw TokenRejected::scopeUnknown(is_string($requested) ? $requested : '');
        }

        return $scope;
    }

    /**
     * The raw key the scope names, resolved through the model it belongs to.
     *
     * 🛑 Resolved rather than accepted: the column holds a `BINARY(16)` and the
     * caller sends a slug or a canonical UUID, so a controller that passed the
     * reference straight through would store a value nothing matches — and a
     * token scoped to a value nothing matches is a token bound to nothing,
     * which is the failure the CIDR binding already taught this
     * service. A reference that does not resolve inside the tenant is 404.
     */
    private function scopeId(Scope $scope, ?string $reference): ?string
    {
        if ($reference === null || $reference === '') {
            return null;
        }

        return match ($scope) {
            Scope::Project => $this->locate(Project::class, $reference)->id,
            Scope::Collection => $this->locate(Collection::class, $reference)->id,
            /*
             * Ignored for the two scopes that have no subject to name: the
             * service fills the organisation in from the credential, and
             * §8.9.4 is the reason a caller's value would not be used even if
             * it happened to be right.
             */
            Scope::Organisation, Scope::Installation => null,
        };
    }
}
