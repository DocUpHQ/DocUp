<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Readers;

use App\Auth\Providers\Oidc\AuthorisationRequest;
use App\Auth\Providers\Oidc\Discovery;
use App\Auth\Providers\Oidc\OidcAudit;
use App\Auth\Providers\Oidc\OidcExchange;
use App\Auth\Providers\Oidc\OidcRefused;
use App\Models\Domain;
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
 * callback serves readers arriving from any number of custom domains: "the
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
    ) {}

    /** Send a reader to the OIDC provider to sign in (§8.12.18). */
    public function __invoke(Request $request): Response
    {
        $start = $this->sso->start($request, 'oidc');

        if ($start === null) {
            return ReaderRejection::notFound();
        }

        $binding = $start->binding;

        $issuer = $binding->string('issuer');
        $clientId = $binding->string('client_id');

        if ($issuer === null || $clientId === null) {
            return ReaderRejection::notFound();
        }

        try {
            $metadata = $this->discovery->metadataFor($binding->id, $issuer);

            $opened = $this->exchange->open(
                organisationId: $start->organisationId,
                bindingId: $binding->id,
                domainId: $start->domainId,
                projectId: $start->projectId,
                handoffChallenge: $start->challenge,
                returnPath: $start->returnPath,
            );

            $url = AuthorisationRequest::url(
                metadata: $metadata,
                clientId: $clientId,
                redirectUri: AuthorisationRequest::callbackUrl(),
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
            OidcAudit::refused($refused, $binding, $start->organisationId);

            return ReaderRejection::notFound();
        }

        return ReaderSso::redirect($url);
    }
}
