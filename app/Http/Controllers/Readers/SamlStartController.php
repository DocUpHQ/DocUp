<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Readers;

use App\Auth\Providers\Saml\AuthnRequest;
use App\Auth\Providers\Saml\SamlAudit;
use App\Auth\Providers\Saml\SamlExchange;
use App\Auth\Providers\Saml\SamlRefused;
use App\Models\Domain;
use App\Readers\ReaderRejection;
use App\Readers\ReaderSso;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * §8.12.18's `<AuthnRequest>`: the dashboard half of a SAML login.
 *
 * 🛑 **Unauthenticated**, for the reason {@see OidcStartController} is: §8.12.1
 * keeps `users` and `reader_identities` "physically disjoint", so a reader whose
 * identity provider vouches for them never holds a dashboard session and a
 * route behind `auth` could not serve them. What stands in for `auth` is a
 * **verified domain** and an **active binding**, both resolved server-side from
 * the project rather than from a parameter.
 *
 * 🛑 **On the dashboard origin**, because ADR 0013 measured for SAML what
 * ADR 0008 measured for OIDC: one fixed `AssertionConsumerServiceURL` served
 * readers arriving from two different custom domains, and an unregistered one
 * was refused with HTTP 400 and no redirect. The control is what makes that
 * mean something — a provider that merely ignored the parameter would also have
 * passed the two success cases.
 *
 * ## What travels, and what does not
 *
 * The reader brings a `domain`, a `challenge` and a `return`, none trusted as
 * given — the same three {@see OidcStartController} takes, checked by the same
 * {@see ReaderSso::start()}. Everything else DocUp generates: the request `ID`
 * and the `RelayState`.
 *
 * 🛑 **And the originating domain does not travel in `RelayState`.** It would
 * fit, the SAML profile would return it unmodified, and ADR 0013 confirmed as
 * much — which is exactly the trap. `RelayState` comes back through the
 * browser, so a domain read out of it would be a reader-chosen return address.
 * The domain is stored in the exchange row and read from there; `RelayState` is
 * only ever an index.
 */
final readonly class SamlStartController
{
    /**
     * @param  ReaderSso  $sso  the half of a reader's SSO sign-in every protocol shares
     * @param  SamlExchange  $exchange  the SAML request a response must answer
     */
    public function __construct(
        private ReaderSso $sso,
        private SamlExchange $exchange,
    ) {}

    /** Send a reader to the SAML identity provider with an `<AuthnRequest>` (§8.12.18). */
    public function __invoke(Request $request): Response
    {
        $start = $this->sso->start($request, 'saml');

        if ($start === null) {
            return ReaderRejection::notFound();
        }

        $binding = $start->binding;

        $sso = $binding->string('sso_url');

        if ($sso === null) {
            return ReaderRejection::notFound();
        }

        try {
            $built = AuthnRequest::build(
                destination: $sso,
                issuer: AuthnRequest::entityId(),
                acs: AuthnRequest::acsUrl(),
            );

            $relayState = $this->exchange->open(
                organisationId: $start->organisationId,
                bindingId: $binding->id,
                domainId: $start->domainId,
                projectId: $start->projectId,
                requestId: $built['id'],
                handoffChallenge: $start->challenge,
                returnPath: $start->returnPath,
            );

            $url = AuthnRequest::redirectUrl($sso, $built['xml'], $relayState);
        } catch (SamlRefused $refused) {
            /*
             * 🛑 §8.22's chain gets the reason and the reader gets §8.12.23's
             * default. A dashboard origin that is not configured is an
             * operator's problem, and the reader learning which part of it
             * failed tells them about the installation's internals.
             */
            SamlAudit::refused($refused, $binding, $start->organisationId);

            return ReaderRejection::notFound();
        }

        return ReaderSso::redirect($url);
    }
}
