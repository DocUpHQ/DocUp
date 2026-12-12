<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Unit\Auth;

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
use PHPUnit\Framework\TestCase;

/**
 * What each sign-in refusal says in the log.
 *
 * The case is what a caller branches on and what an audit record keeps
 * (§8.19.1). The message is what an operator reads. A refusal raised
 * without a detail still names its cause, and one raised with a detail
 * keeps it whole. So a log line is never empty, and never loses the detail
 * the code that refused had to give.
 */
final class RefusalMessagesTest extends TestCase
{
    /** OIDC, SAML and provisioning refusals say their detail, or their cause when they have none. */
    public function test_a_refusal_says_its_detail_or_its_cause(): void
    {
        $this->assertSame('oidc.discovery_failed', OidcRefused::of(OidcRejection::DiscoveryFailed)->getMessage());
        $this->assertSame('the issuer did not answer', OidcRefused::of(OidcRejection::DiscoveryFailed, 'the issuer did not answer')->getMessage());

        $this->assertSame('saml.config_invalid', SamlRefused::of(SamlRejection::ConfigInvalid)->getMessage());
        $this->assertSame('no sign-on URL', SamlRefused::of(SamlRejection::ConfigInvalid, 'no sign-on URL')->getMessage());

        $this->assertSame('federation.subject_missing', ProvisioningRefused::of(ProvisioningRejection::SubjectMissing)->getMessage());
        $this->assertSame('no sub claim', ProvisioningRefused::of(ProvisioningRejection::SubjectMissing, 'no sub claim')->getMessage());
    }

    /** An exchange's refusal keeps the organisation and binding it was refused for, beside the same message. */
    public function test_an_exchange_refusal_keeps_where_it_was_refused(): void
    {
        $bare = OidcRefused::ofExchange(OidcRejection::StateExpired, 'the-organisation', 'the-binding');

        $this->assertSame(OidcRejection::StateExpired, $bare->rejection);
        $this->assertSame('oidc.state_expired', $bare->getMessage());
        $this->assertSame('the-organisation', $bare->organisationId);
        $this->assertSame('the-binding', $bare->bindingId);

        $this->assertSame(
            'expired an hour ago',
            OidcRefused::ofExchange(OidcRejection::StateExpired, 'the-organisation', 'the-binding', 'expired an hour ago')->getMessage(),
        );
    }

    /** LDAP and mTLS refusals say their cause, then the detail after a colon when there is one. */
    public function test_a_directory_or_certificate_refusal_says_its_cause_then_its_detail(): void
    {
        $bare = LdapRefused::of(LdapRejection::ExtensionMissing);

        $this->assertSame('ldap.extension_missing', $bare->getMessage());
        $this->assertSame('', $bare->detail);
        $this->assertSame(
            'ldap.extension_missing: php-ldap is not loaded',
            LdapRefused::of(LdapRejection::ExtensionMissing, 'php-ldap is not loaded')->getMessage(),
        );

        $this->assertSame('mtls.header_not_configured', MtlsRefused::of(MtlsRejection::HeaderNotConfigured)->getMessage());
        $this->assertSame(
            'mtls.header_not_configured: no header is named',
            MtlsRefused::of(MtlsRejection::HeaderNotConfigured, 'no header is named')->getMessage(),
        );
    }

    /** A role grant without its scope says which scope, and which flag supplies it. */
    public function test_a_role_grant_without_its_scope_says_which_flag_names_it(): void
    {
        $this->assertSame(
            'The [project_writer] role is held at [project] scope; name the project with --project.',
            RoleGrantRefused::needsScope(Role::ProjectWriter)->getMessage(),
        );
        $this->assertSame(
            'The [org_member] role is held at [organisation] scope; name the organisation with --organisation.',
            RoleGrantRefused::needsScope(Role::OrgMember)->getMessage(),
        );
        $this->assertSame('role.needs_scope', RoleGrantRefused::needsScope(Role::OrgMember)->identifier());
    }
}
