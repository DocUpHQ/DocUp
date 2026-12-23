<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Auth\Providers\Saml;

use App\Auth\Providers\BindingRefused;
use App\Auth\Providers\BindingRejection;
use App\Auth\Providers\Bindings;
use App\Auth\Providers\BindingState;
use App\Auth\Providers\TestLogins\PendingTestLogins;
use App\Models\User;
use App\Support\LocalPath;
use App\Support\SecretToken;

/**
 * 🛑 §8.12.19's human test login, for a SAML binding (RM-437).
 *
 * The reader's own flow: a request DocUp starts, answered at the one ACS address
 * (ADR 0013), checked by the same {@see ResponseValidator} against the binding's
 * certificate, issuer and the request it answers. It ends in a recorded
 * verification, and makes no reader and no session.
 */
final readonly class SamlTestLogin
{
    /**
     * The same validator a reader's assertion faces, so a test login proves the
     * path readers take.
     */
    public function __construct(
        private Bindings $bindings,
        private ResponseValidator $validator,
        private PendingTestLogins $pending,
    ) {}

    /**
     * Start a test login, and answer the provider URL the operator opens.
     *
     * @param  string  $bindingId  raw 16 bytes
     * @param  string|null  $returnPath  a dashboard path to come back to; the caller's own
     *                                   route, never request input
     * @return array{url: string, expires_at: int}
     *
     * @throws BindingRefused for a binding that is not SAML, has no sign-in address, or is not in `verifying`
     * @throws SamlRefused when the request cannot be built
     */
    public function begin(string $bindingId, User $operator, ?string $returnPath = null): array
    {
        $binding = $this->bindings->byId($bindingId);
        $sso = $binding?->type === 'saml' ? $binding->string('sso_url') : null;

        if ($binding === null || $sso === null) {
            throw BindingRefused::of(BindingRejection::ConfigInvalid, 'a SAML test login needs a SAML binding with an `sso_url`');
        }

        PendingTestLogins::assertWaiting($binding);

        $request = AuthnRequest::build(destination: $sso, issuer: AuthnRequest::entityId(), acs: AuthnRequest::acsUrl());
        $relayState = SecretToken::generate('docup_saml_relay');
        $expiresAt = $this->pending->open($binding, $operator, $relayState, ['in_response_to' => $request['id']], $returnPath);

        return ['url' => AuthnRequest::redirectUrl($sso, $request['xml'], $relayState), 'expires_at' => $expiresAt];
    }

    /** Whether a response's relay state is a test login's rather than a reader's. Nothing is consumed. */
    public function owns(string $relayState): bool
    {
        return $this->pending->find($relayState) !== null;
    }

    /**
     * Where the operator started this test login, read without consuming it,
     * so a failed one lands back where they were (RM-705).
     *
     * @return string|null a same-origin path, or null for an unknown relay state
     */
    public function returnPathOf(string $relayState): ?string
    {
        $row = $this->pending->find($relayState);

        return $row === null ? null : LocalPath::of($row->return_path);
    }

    /**
     * Check the provider's answer as a reader's would be, and record the
     * verification.
     *
     * @param  string  $xml  the decoded response
     * @return string|null where the operator started
     *
     * @throws SamlRefused for an unknown, spent or expired request, a binding no longer
     *                     in `verifying`, or a response that fails any check
     */
    public function complete(string $relayState, string $xml): ?string
    {
        $row = $this->pending->find($relayState);

        if ($row === null) {
            throw SamlRefused::of(SamlRejection::RelayStateUnknown, 'no test login matches this relay state');
        }

        // 🛑 Single use, claimed before the response is read.
        if (! $this->pending->claim((string) $row->id)) {
            throw SamlRefused::of(SamlRejection::RelayStateExpired, 'the test login expired or was already completed');
        }

        $binding = $this->bindings->byId((string) $row->binding_id);
        $certificate = $binding?->string('certificate');
        $issuer = $binding?->string('idp_entity_id');

        if ($binding === null || $binding->type !== 'saml' || $binding->state !== BindingState::Verifying || $certificate === null || $issuer === null) {
            throw SamlRefused::of(SamlRejection::ConfigInvalid, 'the binding is no longer waiting for a test login');
        }

        $this->validator->validate(
            xml: $xml,
            certificate: $certificate,
            issuer: $issuer,
            audience: AuthnRequest::entityId(),
            destination: AuthnRequest::acsUrl(),
            inResponseTo: (string) $row->in_response_to,
        );

        $this->bindings->recordTestLogin($binding->id, (string) $row->operator_id);

        return LocalPath::of($row->return_path);
    }
}
