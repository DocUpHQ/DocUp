<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\OAuth;

use App\Auth\OrganisationContext;
use App\Auth\Providers\BindingContext;
use App\Auth\Providers\Bindings;
use App\Models\ReaderIdentity;
use App\Readers\ReaderInput;
use App\Readers\ReaderSso;
use App\Support\Uuid;
use Illuminate\Http\Request;

/**
 * 🛑 The half of an agent's sign-in (§8.24.8) that is the same for every leg.
 *
 * Each reader sign-in leg (OIDC, SAML, the password page) ends today in
 * §8.12.10's handoff to a documentation origin. For an agent it ends instead
 * in the browser's pending authorization, and this class is that second
 * destination: what a leg is starting for, and where it sends the reader
 * once the binding vouched for them. One copy, for {@see ReaderSso}'s
 * reason: a check added to one leg and not another would leave one protocol
 * conducting a sign-in the others refuse.
 */
final readonly class AgentSignIn
{
    /** The query parameter that names the binding an agent's reader chose. */
    public const string PARAMETER = 'agent';

    /**
     * @param  OrganisationContext  $context  crossed deliberately: the reader arrives with
     *                                        no tenant context, and the pending
     *                                        authorization names the organisation
     */
    public function __construct(
        private PendingAuthorizations $pending,
        private Bindings $bindings,
        private OrganisationContext $context,
    ) {}

    /** Whether a leg's request is an agent's sign-in rather than a documentation origin's. */
    public static function requested(Request $request): bool
    {
        return $request->query->has(self::PARAMETER);
    }

    /**
     * What an agent's sign-in leg is for, or null when anything about it is
     * wrong.
     *
     * 🛑 The binding is the reader's choice, but only from
     * {@see Bindings::forAgents()}'s list for the pending request's
     * organisation: an identifier outside it is refused, so a reader cannot
     * point DocUp at another organisation's provider or at a project's own.
     *
     * @param  string  $type  the leg's driver: `oidc`, `saml` or `password`
     */
    public function start(Request $request, string $type): ?AgentSignInStart
    {
        $pending = $this->pending->forBrowser($request);
        $named = ReaderInput::string($request->query(self::PARAMETER));
        $bindingId = $named === null ? null : Uuid::tryToBytes($named);

        if ($pending === null || $bindingId === null) {
            return null;
        }

        $binding = $this->offered($pending->organisationId, $bindingId);

        return $binding === null || $binding->type !== $type ? null : new AgentSignInStart($pending, $binding);
    }

    /**
     * The binding named, if the organisation offers it to agents.
     *
     * @param  string  $organisationId  raw 16 bytes
     * @param  string  $bindingId  raw 16 bytes
     */
    private function offered(string $organisationId, string $bindingId): ?BindingContext
    {
        $offered = $this->context->acrossAllOrganisations(fn (): array => $this->bindings->forAgents($organisationId));

        foreach ($offered as $binding) {
            if (hash_equals($binding->id, $bindingId)) {
                return $binding;
            }
        }

        return null;
    }

    /**
     * A binding vouched for the reader: record them on the pending request
     * and return where the browser goes to claim it, or null when the request
     * is gone, spent or already signed in to.
     *
     * @param  string  $pendingId  raw 16 bytes, from the leg's own exchange row,
     *                             never from the request
     */
    public function complete(string $pendingId, ReaderIdentity $identity): ?string
    {
        $claim = $this->pending->signIn($pendingId, AuthorizingReader::identity($identity));

        return $claim === null ? null : self::continueUrl($claim);
    }

    /**
     * The path that takes a claim back to the browser that began the request.
     * A path on the dashboard host, where every leg runs.
     */
    public static function continueUrl(string $claim): string
    {
        return route('oauth.continue', ['claim' => $claim], absolute: false);
    }
}
