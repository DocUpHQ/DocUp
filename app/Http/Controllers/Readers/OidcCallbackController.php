<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Readers;

use App\Auth\OrganisationContext;
use App\Auth\Providers\Bindings;
use App\Auth\Providers\Federation\ProvisioningMode;
use App\Auth\Providers\Federation\ProvisioningRefused;
use App\Auth\Providers\Federation\ProvisioningRejection;
use App\Auth\Providers\Federation\ReaderProvisioning;
use App\Auth\Providers\Oidc\AuthorisationRequest;
use App\Auth\Providers\Oidc\Discovery;
use App\Auth\Providers\Oidc\IdTokenVerifier;
use App\Auth\Providers\Oidc\OidcAudit;
use App\Auth\Providers\Oidc\OidcExchange;
use App\Auth\Providers\Oidc\OidcRefused;
use App\Auth\Providers\Oidc\OidcRejection;
use App\Auth\Providers\Oidc\OidcTestLogin;
use App\Auth\Providers\Oidc\ProviderMetadata;
use App\Auth\Providers\Oidc\TokenEndpoint;
use App\Models\Domain;
use App\Readers\ReaderInput;
use App\Readers\ReaderRejection;
use App\Readers\ReaderSso;
use App\Support\LocalPath;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * §8.12.18's callback: where everything is checked.
 *
 * 🛑 **The binding's one fixed `redirect_uri`** (ADR 0008), on the dashboard origin,
 * unauthenticated for the reason {@see OidcStartController} is.
 *
 * ## The order of operations is the security property
 *
 * 1. **`state` is consumed first**, atomically, before anything else happens.
 *    That is §8.12.18's single-use, and doing it first means a replayed
 *    callback costs one indexed read and no outbound request — so a replay is
 *    not a way to make DocUp talk to an identity provider.
 * 2. **The binding and domain come from the stored row**, never from the
 *    callback's query. §8.12.10's rule about return URLs applies with full
 *    force here: the only things the reader brings are `code` and `state`, and
 *    `state` is an index.
 * 3. **The answer came from that binding's provider**, by the address it arrived
 *    at or the issuer it names. Otherwise the next step would hand one
 *    provider's code to another (RFC 9700 §4.4, RM-439).
 * 4. **The code is exchanged** on DocUp's back channel, with the stored PKCE
 *    verifier.
 * 5. **The id_token is verified** by {@see IdTokenVerifier}, which has no
 *    options.
 * 6. **Only then** is a reader identity provisioned and a handoff code minted.
 *
 * 🛑 **An implicit-flow response is refused before step 1.** §8.12.18 says "no
 * implicit flow", and a callback carrying `id_token` or `access_token` in the
 * query is one — DocUp never asks for it, so its arrival is a provider
 * configured against the specification or a forged redirect. Refusing it
 * without consuming the `state` is deliberate: the reader's real exchange, if
 * they have one in flight, should still work.
 */
final readonly class OidcCallbackController
{
    /**
     * @param  Bindings  $bindings  the project's authentication bindings
     * @param  Discovery  $discovery  the OIDC provider's discovery document
     * @param  OidcExchange  $exchange  the OIDC `state` and `nonce` that survive the round trip
     * @param  TokenEndpoint  $tokens  the back-channel code exchange
     * @param  IdTokenVerifier  $verifier  an ID token's validation (§8.12.18)
     * @param  ReaderProvisioning  $provisioning  the reader a sign-in vouches for, provisioned as
     *                                            its binding says (§8.13.7)
     * @param  ReaderSso  $sso  the half of a reader's SSO sign-in every protocol shares
     * @param  OrganisationContext  $context  reads across organisations
     * @param  OidcTestLogin  $testLogins  the human test login for an OIDC binding (§8.12.19)
     */
    public function __construct(
        private Bindings $bindings,
        private Discovery $discovery,
        private OidcExchange $exchange,
        private TokenEndpoint $tokens,
        private IdTokenVerifier $verifier,
        private ReaderProvisioning $provisioning,
        private ReaderSso $sso,
        private OrganisationContext $context,
        private OidcTestLogin $testLogins,
    ) {}

    /**
     * Check the provider's answer to an OIDC sign-in, and sign the reader in when every check
     * passes (§8.12.18).
     */
    public function __invoke(Request $request, ?string $answeredAt = null): Response
    {
        /*
         * 🛑 §8.12.18's "no implicit flow", checked before the state is spent.
         */
        if ($request->query('id_token') !== null || $request->query('access_token') !== null) {
            OidcAudit::refused(
                OidcRefused::of(OidcRejection::ImplicitFlowRefused, 'a token arrived in the callback query'),
                null,
                null,
            );

            return ReaderRejection::notFound();
        }

        /* 🛑 §8.12.23: each read as a string or as nothing; see ReaderInput. */
        $state = ReaderInput::string($request->query('state'));
        $code = ReaderInput::string($request->query('code'));
        $issuer = ReaderInput::string($request->query('iss'));
        // Compared, never looked up. Lower case, as DocUp writes it.
        $answeredAt = $answeredAt === null ? null : strtolower($answeredAt);

        if ($state === null || $code === null) {
            /*
             * 🛑 A provider that refused — the reader cancelled, or consent was
             * declined — arrives here with `error` and no `code`. That is not a
             * DocUp failure and the audit chain should not call it one, so it
             * is a plain 404 with no event: an operator reading a burst of
             * `oidc.*.refused` events needs them to mean something went wrong.
             */
            return ReaderRejection::notFound();
        }

        /*
         * 🛑 §8.12.19's operator test login shares these addresses (ADR 0008)
         * and is told apart by which table holds the state. Asked before
         * the reader exchange is consumed, so a reader's state never reaches
         * the branch below and a test login's never reaches the reader path:
         * it ends in a recorded verification, never in a reader session.
         */
        if ($this->context->acrossAllOrganisations(fn (): bool => $this->testLogins->owns($state))) {
            return $this->completeTestLogin($state, $code, $answeredAt, $issuer);
        }

        try {
            /* 1. Consume the state. Nothing before this, nothing twice. */
            $exchange = $this->exchange->consume($state);
        } catch (OidcRefused $refused) {
            /*
             * 🛑 Not recorded when it names nothing DocUp opened (RM-511):
             * anyone can send a made-up value, and each one wrote a permanent,
             * hash-chained audit row and took its chain's lock. A refusal that
             * names a real exchange is still recorded, and the address is held
             * to `reader_sign_in`'s limit.
             */
            if ($refused->rejection !== OidcRejection::StateUnknown) {
                OidcAudit::refused($refused, null, null);
            }

            return ReaderRejection::notFound();
        }

        $binding = $this->context->acrossAllOrganisations(
            fn () => $this->bindings->byId($exchange['binding_id']),
        );

        if ($binding === null || ! $binding->isUsable()) {
            /*
             * The binding was active when the flow started and is not now —
             * degraded by a failed probe, or disabled by an operator. §8.12.19
             * is clear that a non-active binding denies, and a login completed
             * against one would be a reader admitted by a provider the
             * installation has stopped trusting.
             */
            OidcAudit::refused(
                OidcRefused::of(OidcRejection::ConfigInvalid, 'the binding is no longer active'),
                $binding,
                $exchange['organisation_id'],
            );

            return ReaderRejection::notFound();
        }

        $configured = $binding->string('issuer');
        $clientId = $binding->string('client_id');

        if ($configured === null || $clientId === null) {
            OidcAudit::refused(
                OidcRefused::of(OidcRejection::ConfigInvalid, 'the binding has no issuer or client id'),
                $binding,
                $exchange['organisation_id'],
            );

            return ReaderRejection::notFound();
        }

        try {
            $metadata = $this->discovery->metadataFor($binding->id, $configured);

            // 🛑 Before the code is sent anywhere (RM-439). See the method.
            AuthorisationRequest::assertAnsweredBy($binding, $metadata, $answeredAt, $issuer);

            /* 3. The back-channel exchange, with the stored verifier. */
            $tokens = $this->tokens->exchange(
                metadata: $metadata,
                clientId: $clientId,
                clientSecret: $binding->secret('client_secret'),
                redirectUri: AuthorisationRequest::callbackFor($binding, $metadata),
                code: $code,
                verifier: $exchange['code_verifier'],
            );

            /*
             * 4. 🛑 Verification, and the nonce is supplied from the stored
             * **hash** comparison rather than from a plaintext DocUp kept. The
             * verifier needs the plaintext to compare against the claim, so it
             * is taken from the token and checked against the hash here — which
             * is why `nonceMatches()` exists and why the verifier is given the
             * claim's own value only after it has matched.
             */
            $claims = $this->verifyWithStoredNonce($tokens, $exchange, $metadata, $binding->id, $clientId);

            /*
             * 5. Provision, reconcile, and mint.
             *
             * 🛑 Wrapped in its own try, because §8.13.7's provisioning is
             * shared with SAML and therefore speaks `ProvisioningRefused`
             * rather than this protocol's vocabulary. The translation is
             * {@see self::asOidc()} and it keeps the OIDC audit actions
             * byte-identical — an operator's saved
             * `oidc.provisioning_disabled.refused` query still matches.
             */
            $identity = $this->provisioning->provision(
                binding: $binding,
                mode: ProvisioningMode::fromConfig($binding->string('provisioning')),
                claims: $claims,
                groupsClaim: $binding->string('groups_claim') ?? 'groups',
            );
        } catch (ProvisioningRefused $refused) {
            OidcAudit::refused($this->asOidc($refused), $binding, $exchange['organisation_id']);

            return ReaderRejection::notFound();
        } catch (OidcRefused $refused) {
            /*
             * 🛑 The row stays consumed. A failed exchange must not be
             * retriable with the same `state` — the code is spent at the
             * provider too, and a retry that reached step 3 again would be
             * DocUp replaying somebody's authorisation code.
             */
            OidcAudit::refused($refused, $binding, $exchange['organisation_id']);

            return ReaderRejection::notFound();
        }

        $url = $this->sso->finish($identity, $exchange);

        if ($url === null) {
            return ReaderRejection::notFound();
        }

        OidcAudit::succeeded($binding, $identity->id);

        return ReaderSso::redirect($url);
    }

    /**
     * The test-login branch: the operator lands back on the dashboard, with
     * the outcome and nothing else. A refusal is audited by its own reason and
     * shown as a failure, never as a reader-style 404 — the person reading it
     * is the operator debugging their provider, and "not found" would tell
     * them nothing.
     */
    private function completeTestLogin(string $state, string $code, ?string $answeredAt, ?string $issuer): Response
    {
        // RM-705: read first, so a failure lands back where the operator was.
        $back = LocalPath::of($this->context->acrossAllOrganisations(fn (): ?string => $this->testLogins->returnPathOf($state)));

        try {
            $completed = $this->context->acrossAllOrganisations(fn (): array => $this->testLogins->complete($state, $code, $answeredAt, $issuer));
            // 🛑 Held to a same-origin path here, at the redirect, as well as
            // where OidcTestLogin stores and reads it: the sink does not trust
            // that every way a path reaches it went through those two.
            $back = LocalPath::of($completed['return_path']);
            $status = 'binding-test-login-passed';
        } catch (OidcRefused $refused) {
            OidcAudit::refused($refused, null, null);
            $status = 'binding-test-login-failed';
        }

        return (new RedirectResponse(LocalPath::withQuery($back ?? route('dashboard', absolute: false), ['status' => $status])))->withHeaders([
            'Cache-Control' => 'private, no-store',
            'Referrer-Policy' => 'no-referrer',
        ]);
    }

    /**
     * Verify the id_token against the nonce this exchange opened.
     *
     * 🛑 The nonce is stored hashed (§9.1.4), so there is no plaintext to hand
     * the verifier. The token's own claim is read, compared against the stored
     * digest, and only then passed in as the expected value — so the verifier's
     * `hash_equals` is comparing a value that has already been proven to be
     * this exchange's.
     *
     * That looks circular and is not: the comparison that *decides* is
     * {@see OidcExchange::nonceMatches()}, against a digest DocUp wrote before
     * the reader left. The verifier's own check then guarantees the claim it
     * validated is the same one — which matters because the two run over
     * different copies of the token in a future where one is refactored.
     *
     * @param  array{id_token: string, access_token: ?string}  $tokens
     * @param  array{nonce_hash: string, ...}  $exchange
     * @return array<string, mixed>
     *
     * @throws OidcRefused
     */
    private function verifyWithStoredNonce(
        array $tokens,
        array $exchange,
        ProviderMetadata $metadata,
        string $bindingId,
        string $clientId,
    ): array {
        $claimed = OidcExchange::presentedNonce($tokens['id_token']);

        if ($claimed === null || ! $this->exchange->nonceMatches($exchange['nonce_hash'], $claimed)) {
            throw OidcRefused::of(
                OidcRejection::NonceMismatch,
                'the token does not answer this authorisation request',
            );
        }

        return $this->verifier->claimsFor(
            token: $tokens['id_token'],
            bindingId: $bindingId,
            metadata: $metadata,
            clientId: $clientId,
            expectedNonce: $claimed,
            accessToken: $tokens['access_token'],
        );
    }

    /**
     * 🛑 Provisioning's protocol-free refusal, in this protocol's words.
     *
     * §17 requires each failure to raise a distinct audit event, and an
     * operator triaging an OIDC problem filters for `oidc.*` — so a shared
     * `federation.*` action reaching the chain would be a refusal they never
     * see. The mapping is total by construction: every case
     * `ProvisioningRejection` can *throw* is named, and the compiler is the
     * thing that notices when a fourth is added.
     *
     * `DashboardRoleNotPermitted` is absent on purpose — it is audited inside
     * the reconciliation and never thrown, because §8.12.5's fourth
     * enforcement skips the mapping rather than refusing the reader.
     */
    private function asOidc(ProvisioningRefused $refused): OidcRefused
    {
        $rejection = match ($refused->rejection) {
            ProvisioningRejection::SubjectMissing => OidcRejection::SubjectMissing,
            ProvisioningRejection::ProvisioningDisabled,
            ProvisioningRejection::DashboardRoleNotPermitted => OidcRejection::ProvisioningDisabled,
        };

        return OidcRefused::of($rejection, $refused->getMessage());
    }
}
