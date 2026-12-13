<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Access\BreakGlassRefused;
use App\Access\BreakGlassRejection;
use App\Access\SimulationRefused;
use App\Artifacts\Exceptions\ArtifactWriteRefused;
use App\Auth\Exceptions\InheritanceChangeRefused;
use App\Auth\Exceptions\RoleGrantRefused;
use App\Auth\Providers\Federation\ProvisioningRefused;
use App\Auth\Providers\Federation\ProvisioningRejection;
use App\Auth\Providers\Ldap\LdapRefused;
use App\Auth\Providers\Ldap\LdapRejection;
use App\Auth\Providers\Mtls\MtlsRefused;
use App\Auth\Providers\Mtls\MtlsRejection;
use App\Auth\Providers\Oidc\OidcRefused;
use App\Auth\Providers\Oidc\OidcRejection;
use App\Auth\Providers\Saml\SamlRefused;
use App\Auth\Providers\Saml\SamlRejection;
use App\Auth\Role;
use App\Builds\Exceptions\RunSpecificationRefused;
use App\Notifications\SubscriptionRefused;
use App\Previews\PreviewRefused;
use App\Readers\HandoffRefused;
use App\Readers\HandoffRejection;
use App\Support\Refusal;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * 🛑 §8.19.1: the identifiers the fourteen refusals RM-168 brought under
 * `Refusal` publish.
 *
 * An identifier is a contract a caller branches on, and "Renaming one is a
 * breaking change to a published interface, not a tidy-up" (`Refusal`). So
 * each is pinned here by value: a later rename fails this test rather than a
 * client. That every `*Refused` declares the interface at all is the
 * architecture test's `every refused throwable declares the refusal
 * interface`.
 */
final class RefusalIdentifierTest extends TestCase
{
    #[DataProvider('refusals')]
    public function test_a_refusal_publishes_its_stable_identifier(Refusal $refusal, string $identifier): void
    {
        $this->assertSame($identifier, $refusal->identifier());
    }

    /**
     * The two the API already answers with keep their codes exactly, bare
     * or not, because `PolicySimulationController` and
     * `NotificationSubscriptionController` publish them today.
     */
    public function test_an_identifier_already_published_is_unchanged(): void
    {
        $this->assertSame('identity_deprovisioned', SimulationRefused::deprovisioned()->identifier());
        $this->assertSame('identity_deprovisioned', SimulationRefused::deprovisioned()->reasonCode);
        $this->assertSame('subscription.project_not_ours', (new SubscriptionRefused('subscription.project_not_ours'))->identifier());
    }

    /** @return iterable<string, array{Refusal, string}> */
    public static function refusals(): iterable
    {
        yield 'break glass' => [BreakGlassRefused::of(BreakGlassRejection::MfaNotEnrolled), 'break_glass.mfa_not_enrolled'];
        yield 'simulation' => [SimulationRefused::noSuchIdentity(), 'no_such_identity'];
        yield 'artifact write' => [ArtifactWriteRefused::keyExists('builds/x/html.tar'), 'artifact.key_exists'];
        yield 'inheritance, not authorised' => [InheritanceChangeRefused::notAuthorised(), 'inheritance.not_authorised'];
        yield 'inheritance, organisation' => [
            InheritanceChangeRefused::notAuthorisedForOrganisation(),
            'inheritance.not_authorised_for_organisation',
        ];
        yield 'inheritance, own request' => [InheritanceChangeRefused::ownRequest(), 'inheritance.own_request'];
        yield 'inheritance, not pending' => [InheritanceChangeRefused::notPending(), 'inheritance.not_pending'];
        yield 'role, may not grant' => [RoleGrantRefused::mayNotGrant(Role::InstallationOwner), 'role.may_not_grant'];
        yield 'role, needs scope' => [RoleGrantRefused::needsScope(Role::InstallationOwner), 'role.needs_scope'];
        yield 'role, last owner' => [RoleGrantRefused::lastOwner(), 'role.last_owner'];
        yield 'role, not held' => [RoleGrantRefused::notHeld(Role::InstallationOwner), 'role.not_held'];
        yield 'provisioning' => [
            ProvisioningRefused::of(ProvisioningRejection::SubjectMissing),
            'federation.subject_missing',
        ];
        yield 'ldap' => [LdapRefused::of(LdapRejection::Unreachable), 'ldap.unreachable'];
        yield 'mtls' => [MtlsRefused::of(MtlsRejection::TerminatorNotPinned), 'mtls.terminator_not_pinned'];
        yield 'oidc' => [OidcRefused::of(OidcRejection::PkceMissing), 'oidc.pkce_missing'];
        yield 'saml' => [SamlRefused::of(SamlRejection::SignatureWrapped), 'saml.signature_wrapped'];
        yield 'run specification, privilege' => [
            RunSpecificationRefused::privilegeSought('mounts'),
            'rejected.runtime_socket_requested',
        ];
        yield 'run specification, unknown field' => [
            RunSpecificationRefused::unknownField('colour'),
            'rejected.run_specification_refused',
        ];
        yield 'preview' => [PreviewRefused::hostTaken('pr-41.docs.example.org'), 'preview.host_taken'];
        yield 'handoff' => [HandoffRefused::of(HandoffRejection::Expired), 'handoff.expired'];
    }
}
