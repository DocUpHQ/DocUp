<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Notifications;

use App\Webhooks\Outgoing\OutgoingWebhooks;

/**
 * §8.18.1's event catalogue, as one enum.
 *
 * > "The system MUST implement an event catalogue with a per-user and
 * > per-project subscription model: build failed, build recovered, first
 * > successful build, project auto-disabled, domain verification failing or
 * > expiring, certificate issuance failing, quota exceeded, invitation,
 * > password reset, MFA enrolled, new IdP binding created, audit export
 * > ready, erasure completed."
 *
 * 🛑 **One catalogue for every channel**, which is the whole reason this is
 * here and not in `App\Webhooks\Outgoing`. §8.18.3 lists four channels —
 * email, signed outgoing webhook, chat integrations and the `log` driver —
 * and an outgoing webhook delivers the *same* event an email announces. Two
 * enums would be two lists to keep in step, and the one that drifts is the
 * one nobody tested: an event added for mail that silently never reaches a
 * webhook subscriber looks exactly like an endpoint that stopped working.
 *
 * The identifiers are §8.1.11 public contract. They appear in a delivery
 * body, in an endpoint's `events` list and in an operator's alert rule, so
 * they are renamed the way a published API is renamed, not the way a
 * variable is.
 */
enum NotificationEvent: string
{
    // ------------------------------------------------------------- builds
    case BuildFailed = 'build.failed';
    case BuildRecovered = 'build.recovered';
    case BuildFirstSuccess = 'build.first_success';

    // ----------------------------------------------------------- projects
    case ProjectAutoDisabled = 'project.auto_disabled';

    // ------------------------------------------------- domains and certificates
    case DomainVerificationFailing = 'domain.verification_failing';
    case DomainVerificationExpiring = 'domain.verification_expiring';
    case CertificateIssuanceFailing = 'certificate.issuance_failing';

    // -------------------------------------------------------------- limits
    case QuotaExceeded = 'quota.exceeded';

    // ------------------------------------------------- people and credentials
    case MemberInvited = 'member.invited';
    case PasswordReset = 'user.password_reset';
    case MfaEnrolled = 'user.mfa_enrolled';
    case IdpBindingCreated = 'installation.idp_binding_created';

    // --------------------------------------------------- audit and erasure
    case AuditExportReady = 'audit.export_ready';
    case ErasureCompleted = 'erasure.completed';

    /**
     * 🛑 Whether this event may leave the installation over a webhook
     * (§8.18.3, §8.19.4).
     *
     * **The rule, stated so a later case is decided rather than guessed:** an
     * event is mail-only when its notification carries a credential, or when
     * the only legitimate recipient is the one person it is about. An
     * invitation carries a join token and a password reset carries a reset
     * token — both are bearer credentials, and §8.19.4's destination is a URL
     * an operator typed, which is not the same trust boundary as a mailbox
     * the subject owns. A webhook of either would be a credential posted to
     * third-party plumbing by design.
     *
     * Everything else is operational fact about the installation, which is
     * precisely what an operator's monitoring is for — including
     * `user.mfa_enrolled` and `installation.idp_binding_created`, which a
     * security team wants in its SIEM the moment they happen rather than at
     * the next audit export.
     *
     * Asked of the event rather than checked against a list in
     * {@see OutgoingWebhooks}, so a case added later is covered by the rule
     * the moment it exists. A list at the call site is a list someone
     * forgets to extend — the failure shape this phase has now found five
     * times.
     */
    public function deliverableToWebhook(): bool
    {
        return match ($this) {
            self::MemberInvited,
            self::PasswordReset => false,

            self::BuildFailed,
            self::BuildRecovered,
            self::BuildFirstSuccess,
            self::ProjectAutoDisabled,
            self::DomainVerificationFailing,
            self::DomainVerificationExpiring,
            self::CertificateIssuanceFailing,
            self::QuotaExceeded,
            self::MfaEnrolled,
            self::IdpBindingCreated,
            self::AuditExportReady,
            self::ErasureCompleted => true,
        };
    }

    /**
     * Whether this event is about one project.
     *
     * What it decides: a project-scoped endpoint (§8.19.4) receives only
     * events that name its project, and an event that is not about a project
     * at all — an erasure, an audit export, an IdP binding — reaches
     * organisation-wide endpoints only. Without this a project-scoped
     * destination would either miss nothing (every organisation event
     * arriving at every project's endpoint) or miss everything, depending on
     * how the match happened to be written.
     */
    public function isProjectScoped(): bool
    {
        return match ($this) {
            self::BuildFailed,
            self::BuildRecovered,
            self::BuildFirstSuccess,
            self::ProjectAutoDisabled,
            self::QuotaExceeded => true,

            /*
             * A domain or a certificate belongs to the organisation even
             * though it is usually mounted on one project: §8.10.2 lets one
             * domain carry several projects' mounts, so attributing the
             * failure to a project would attribute it to whichever mount was
             * read first.
             */
            self::DomainVerificationFailing,
            self::DomainVerificationExpiring,
            self::CertificateIssuanceFailing,
            self::MemberInvited,
            self::PasswordReset,
            self::MfaEnrolled,
            self::IdpBindingCreated,
            self::AuditExportReady,
            self::ErasureCompleted => false,
        };
    }

    /** One line for the preference centre and the API's event list. */
    public function describe(): string
    {
        return match ($this) {
            self::BuildFailed => 'A build of a tracked version failed.',
            self::BuildRecovered => 'A build succeeded after a failure.',
            self::BuildFirstSuccess => 'A version built successfully for the first time.',
            self::ProjectAutoDisabled => 'A project was auto-disabled after repeated failures (§8.6.14).',
            self::DomainVerificationFailing => 'A verified domain stopped verifying (§8.10.6).',
            self::DomainVerificationExpiring => 'A domain claim is approaching expiry.',
            self::CertificateIssuanceFailing => 'Certificate issuance or renewal is failing (§8.11).',
            self::QuotaExceeded => 'A configured quota was exceeded.',
            self::MemberInvited => 'Somebody was invited to an organisation.',
            self::PasswordReset => 'A password reset was requested.',
            self::MfaEnrolled => 'A second factor was enrolled.',
            self::IdpBindingCreated => 'An identity-provider binding was created (§8.13.2).',
            self::AuditExportReady => 'An audit export finished and is ready to download.',
            self::ErasureCompleted => 'An erasure request completed (§8.22.9).',
        };
    }

    /** @return list<string> every identifier, for validation and the API */
    public static function identifiers(): array
    {
        return array_map(static fn (self $event): string => $event->value, self::cases());
    }
}
