<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\OAuth;

use App\Auth\Providers\BindingContext;
use App\Auth\Providers\Federation\ProvisioningMode;
use App\Auth\Providers\Federation\ProvisioningRefused;
use App\Auth\Providers\Federation\ProvisioningRejection;
use App\Auth\Providers\Federation\ReaderProvisioning;
use App\Auth\Providers\Oidc\Discovery;
use App\Auth\Providers\Oidc\IdentityAssertionVerifier;
use App\Auth\Providers\Oidc\OidcAudit;
use App\Auth\Providers\Oidc\OidcRefused;
use App\Auth\Providers\Oidc\OidcRejection;
use App\Exceptions\OAuthError;
use App\Models\Organisation;

/**
 * 🛑 §8.24.12: an identity provider's assertion, exchanged for an access token
 * with nobody asked.
 *
 * The provider answers "may this person use this application here". It does
 * not answer what they may read: the token reads as the reader identity its
 * `sub` names, and each project's rules are asked as for any other (§8.24.7).
 */
final readonly class IdentityAssertions
{
    /** RFC 7523's grant, which the assertion is presented under. */
    public const string GRANT_TYPE = 'urn:ietf:params:oauth:grant-type:jwt-bearer';

    /** How the server's metadata says it accepts an ID-JAG (draft-04 §7.2). */
    public const string PROFILE = 'urn:ietf:params:oauth:grant-profile:id-jag';

    /**
     * @param  EnterpriseAuthorization  $settings  whether this organisation allows it, and through which binding
     * @param  Discovery  $discovery  the provider's keys and algorithms
     * @param  IdentityAssertionVerifier  $verifier  what the assertion must say
     * @param  AssertionReplays  $replays  that it says it once
     * @param  ReaderProvisioning  $provisioning  the reader identity it names
     * @param  ClientDirectory  $clients  whether the client may connect here (§8.24.11)
     * @param  ClientApprovals  $approvals  asks the administrators about one that may not yet
     * @param  Grants  $grants  the token
     */
    public function __construct(
        private EnterpriseAuthorization $settings,
        private Discovery $discovery,
        private IdentityAssertionVerifier $verifier,
        private AssertionReplays $replays,
        private ReaderProvisioning $provisioning,
        private ClientDirectory $clients,
        private ClientApprovals $approvals,
        private Grants $grants,
    ) {}

    /** Whether the organisation has an identity provider in force for this. */
    public function allowedIn(Organisation $organisation): bool
    {
        return $this->settings->binding($organisation) !== null;
    }

    /**
     * Exchange an assertion for an access token.
     *
     * @param  OAuthClient  $client  authenticated; whether it is approved is checked here
     * @param  string  $issuer  DocUp's own issuer
     * @param  string  $resource  the organisation's endpoint
     *
     * @throws OAuthError `invalid_grant` for every assertion that is not good
     *                    here, with the reason in the organisation's audit
     *                    log; `unauthorized_client` for one nobody has
     *                    approved; `temporarily_unavailable` when the provider's
     *                    keys cannot be had
     */
    public function exchange(#[\SensitiveParameter] string $assertion, OAuthClient $client, Organisation $organisation, string $issuer, string $resource): TokenPair
    {
        $binding = $this->settings->binding($organisation);

        if ($binding === null) {
            // Not audited: it says nothing went wrong, only that this is off.
            throw OAuthError::invalidGrant();
        }

        try {
            return $this->accept($assertion, $client, $organisation, $binding, $issuer, $resource);
        } catch (OidcRefused $refused) {
            OidcAudit::refused($refused, $binding, $organisation->id, [
                'flow' => 'id_jag',
                'client_id_hash' => hash('sha256', $client->id),
            ]);

            // The provider is down, which says nothing about the assertion: the client should keep it and try again.
            throw in_array($refused->rejection, [OidcRejection::DiscoveryFailed, OidcRejection::JwksFailed], true)
                ? OAuthError::providerUnavailable()
                : OAuthError::invalidGrant();
        }
    }

    /**
     * @throws OidcRefused
     * @throws OAuthError `unauthorized_client`
     */
    private function accept(string $assertion, OAuthClient $client, Organisation $organisation, BindingContext $binding, string $issuer, string $resource): TokenPair
    {
        $provider = $binding->string('issuer');

        if ($provider === null) {
            throw OidcRefused::of(OidcRejection::ConfigInvalid, 'the binding has no issuer');
        }

        $verified = $this->verifier->claimsFor(
            assertion: $assertion,
            bindingId: $binding->id,
            metadata: $this->discovery->metadataFor($binding->id, $provider),
            audience: $issuer,
            clientId: $client->id,
            resource: $resource,
            scope: AuthorizationRequests::SCOPE,
        );

        /*
         * 🛑 §8.24.11's client policy still applies: the provider vouches for
         * the person, not for where the application sends what it reads. The
         * administrators are asked here because with no consent screen there
         * is nowhere else to ask from, and only once the provider has signed,
         * so a stranger cannot fill their list.
         */
        if (! $this->clients->isAllowed($client->id, $organisation)) {
            $this->approvals->request($organisation, $client);

            throw OAuthError::unapprovedClient();
        }

        // 🛑 Last of the checks, so an assertion refused for another reason is not used up by it.
        if (! $this->replays->spend($verified['issuer'], $verified['jti'], $verified['expires'])) {
            throw OidcRefused::of(OidcRejection::AssertionReplayed, 'the assertion was used already');
        }

        $groupsClaim = $binding->string('groups_claim') ?? 'groups';
        $groupsVouched = array_key_exists($groupsClaim, $verified['claims']);

        try {
            $identity = $this->provisioning->provision(
                binding: $binding,
                mode: ProvisioningMode::fromConfig($binding->string('provisioning')),
                claims: $verified['claims'],
                groupsClaim: $groupsClaim,
                groupsAsserted: $groupsVouched,
            );
        } catch (ProvisioningRefused $refused) {
            throw OidcRefused::of($refused->rejection === ProvisioningRejection::SubjectMissing ? OidcRejection::SubjectMissing : OidcRejection::ProvisioningDisabled, $refused->getMessage());
        }

        return $this->grants->grantFromAssertion($identity, $client->id, $resource, $groupsVouched, $organisation);
    }
}
