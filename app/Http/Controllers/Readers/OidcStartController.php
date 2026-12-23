<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Readers;

use App\Auth\Providers\BindingContext;
use App\Auth\Providers\Oidc\AuthorisationRequest;
use App\Auth\Providers\Oidc\Discovery;
use App\Auth\Providers\Oidc\OidcAudit;
use App\Auth\Providers\Oidc\OidcExchange;
use App\Auth\Providers\Oidc\OidcRefused;
use App\OAuth\AgentSignIn;
use App\Readers\ReaderRejection;
use App\Readers\ReaderSso;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * §8.12.18's authorisation request: the dashboard half of an OIDC login.
 *
 * 🛑 **Unauthenticated, and that is the whole point.** The sibling
 * {@see HandoffController} sits behind `auth` because it mints a code for a
 * reader who is already a dashboard user. An OIDC reader is not one and never
 * will be — §8.12.1 keeps the two populations "physically disjoint" — so this
 * route cannot require a session. What it requires instead is a **verified
 * domain** and an **active binding**, both looked up server-side, and neither
 * taken from anything the reader can choose.
 *
 * 🛑 **On the dashboard origin**, because ADR 0008 measured that one fixed
 * callback for a binding serves readers arriving from any number of custom domains: "the
 * identity provider never learns which host began the flow". A per-domain
 * callback would mean every custom domain registered with every provider, and
 * the spike's control confirmed providers enforce the registered list strictly.
 *
 * ## What travels, and what does not
 *
 * The reader brings a `domain`, a `challenge` and a `return`, and
 * {@see ReaderSso::start()} trusts none of the three as given. It is shared
 * with {@see SamlStartController}, so the two protocols cannot drift apart.
 *
 * Everything else — `state`, `nonce`, the PKCE verifier — DocUp generates.
 *
 * ## An agent's reader (§8.24.8)
 *
 * With `agent=<binding>` instead, the reader is signing in for an agent: the
 * browser's pending authorization and a binding its organisation offers,
 * both resolved by {@see AgentSignIn::start()}. Everything from here to the
 * provider and back is the same exchange, so the callback checks an agent's
 * reader exactly as it checks a documentation origin's.
 */
final readonly class OidcStartController
{
    /**
     * @param  ReaderSso  $sso  the half of a reader's SSO sign-in every protocol shares
     * @param  Discovery  $discovery  the OIDC provider's discovery document
     * @param  OidcExchange  $exchange  the OIDC `state` and `nonce` that survive the round trip
     */
    public function __construct(
        private ReaderSso $sso,
        private Discovery $discovery,
        private OidcExchange $exchange,
        private AgentSignIn $agents,
    ) {}

    /** Send a reader to the OIDC provider to sign in (§8.12.18). */
    public function __invoke(Request $request): Response
    {
        if (AgentSignIn::requested($request)) {
            $agent = $this->agents->start($request, 'oidc');

            return $agent === null ? ReaderRejection::notFound() : $this->toProvider(
                $agent->binding,
                $agent->pending->organisationId,
                fn (): array => $this->exchange->openForAgent(
                    organisationId: $agent->pending->organisationId,
                    bindingId: $agent->binding->id,
                    pendingId: $agent->pending->id,
                ),
            );
        }

        $start = $this->sso->start($request, 'oidc');

        if ($start === null) {
            return ReaderRejection::notFound();
        }

        return $this->toProvider(
            $start->binding,
            $start->organisationId,
            fn (): array => $this->exchange->open(
                organisationId: $start->organisationId,
                bindingId: $start->binding->id,
                domainId: $start->domainId,
                projectId: $start->projectId,
                handoffChallenge: $start->challenge,
                returnPath: $start->returnPath,
            ),
        );
    }

    /**
     * The authorisation request for a binding, with the exchange opened by
     * whichever destination the reader came for.
     *
     * @param  string  $organisationId  raw 16 bytes, for the audit
     * @param  \Closure(): array{state: string, nonce: string, verifier: string}  $open
     */
    private function toProvider(BindingContext $binding, string $organisationId, \Closure $open): Response
    {
        $issuer = $binding->string('issuer');
        $clientId = $binding->string('client_id');

        if ($issuer === null || $clientId === null) {
            return ReaderRejection::notFound();
        }

        try {
            $metadata = $this->discovery->metadataFor($binding->id, $issuer);

            $opened = $open();

            $url = AuthorisationRequest::url(
                metadata: $metadata,
                clientId: $clientId,
                redirectUri: AuthorisationRequest::callbackFor($binding, $metadata),
                state: $opened['state'],
                nonce: $opened['nonce'],
                verifier: $opened['verifier'],
                /*
                 * The binding's group scope, or no extra scope. Written as a
                 * conditional rather than a filtered array because the array
                 * form is already a list and the analyser says so.
                 */
                extraScopes: ($scope = $binding->string('groups_scope')) === null ? [] : [$scope],
            );
        } catch (OidcRefused $refused) {
            /*
             * 🛑 §8.22's chain gets the reason and the reader gets §8.12.23's
             * default. A misconfigured issuer is an operator's problem, and the
             * reader learning which part of it failed tells them about the
             * installation's internals.
             */
            OidcAudit::refused($refused, $binding, $organisationId);

            return ReaderRejection::notFound();
        }

        return ReaderSso::redirect($url);
    }
}
