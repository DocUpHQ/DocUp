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
    case WildcardExpiring = 'certificate.wildcard_expiring';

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

    /*
     * 🛑 **Two cases §8.18.1's sentence does not name, added because the code
     * already mailed them.** `BreakGlassOpened` and `PolicyReachabilityChanged`
     * existed as notification classes with their own recipient rules and no
     * catalogue entry — so no subscription could govern them, no unsubscribe
     * could stop them and no digest could hold them. A notification outside
     * the catalogue is the drift §8.18.1 says the catalogue is for, so the
     * catalogue grew rather than the senders staying outside it. §8.18.1's list
     * is a floor ("MUST implement an event catalogue with"), not a ceiling.
     *
     * 🛑 `WebhookTriggeringDisabled` is **not** a third case, though it was
     * nearly written as one. §8.5.17's governor disables webhook triggering and
     * nothing else, and that action is what §8.18.1 already calls "project
     * auto-disabled" — Read the Docs' name for it. The class is the prose for
     * {@see self::ProjectAutoDisabled}, not an event of its own. Two names for
     * one fact is how a subscriber to `project.auto_disabled` ends up told
     * nothing while an identically-worded email goes out beside it.
     */

    // ------------------------------------------------------------ access
    case BreakGlassOpened = 'access.break_glass_opened';

    // --------------------------------------------------------- policies
    case PolicyReachabilityChanged = 'policy.reachability_changed';

    // --------------------------------------------------------- AI agents
    /** §8.24.11: a reader tried an AI application that awaits an administrator. */
    case AgentClientRequested = 'agents.client_requested';

    // ------------------------------------------------- outgoing webhooks
    /**
     * §8.19.4: an endpoint was paused after its deliveries kept failing.
     *
     * 🛑 From then on no event reaches it and none is kept for a replay, so
     * an endpoint paused on a Friday was found on Monday, if at all, by the
     * absence of something. Nobody was told and nothing was audited (RM-793,
     * B16-10).
     */
    case WebhookEndpointDisabled = 'webhook.endpoint_disabled';

    /**
     * 🛑 Whether this event may leave the installation over a webhook
     * (§8.18.3, §8.19.4).
     *
     * **The rule, stated so a later case is decided rather than guessed:** an
     * event is mail-only when the only legitimate recipient is the one person
     * it is about. §8.19.4's destination is a URL an operator typed, and a
     * colleague's password reset, second factor or erasure is not its
     * business. A security team that wants those facts has them in the audit
     * log (§8.22.1).
     *
     * Everything else is operational fact about the installation, which is
     * precisely what an operator's monitoring is for. That includes
     * `member.invited`, which names the role and never the code: the code is
     * returned to whoever issued it and goes nowhere else (§8.2.4).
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
            self::PasswordReset,
            self::MfaEnrolled,
            self::AuditExportReady,
            self::ErasureCompleted,

            // Belongs to no organisation, and every endpoint belongs to one.
            self::WildcardExpiring => false,

            self::BuildFailed,
            self::BuildRecovered,
            self::BuildFirstSuccess,
            self::ProjectAutoDisabled,
            self::DomainVerificationFailing,
            self::DomainVerificationExpiring,
            self::CertificateIssuanceFailing,
            self::QuotaExceeded,
            self::MemberInvited,
            self::IdpBindingCreated,

            /*
             * A break-glass grant is the single most SIEM-worthy thing this
             * application does (§8.12.20): somebody took access they do not
             * normally hold. It carries no credential — the grant is
             * already open by the time this is sent — so the rule above
             * admits it.
             */
            self::BreakGlassOpened,
            self::AgentClientRequested,
            self::WebhookEndpointDisabled,
            self::PolicyReachabilityChanged => true,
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
            self::WildcardExpiring,
            self::MemberInvited,
            self::PasswordReset,
            self::MfaEnrolled,
            self::IdpBindingCreated,
            self::AuditExportReady,
            self::ErasureCompleted,
            self::WebhookEndpointDisabled,
            self::AgentClientRequested => false,

            /*
             * Both name one project: a break-glass grant is scoped to a
             * project (§8.12.20) and a reader-policy observation is a project's
             * policy (§8.12.9). So a project-scoped endpoint receives both,
             * which is what an operator watching one project expects.
             */
            self::BreakGlassOpened,
            self::PolicyReachabilityChanged => true,
        };
    }

    /** One line for the preference centre and the API's event list. */
    public function describe(): string
    {
        return match ($this) {
            self::BuildFailed => 'A build of a tracked version failed.',
            self::BuildRecovered => 'A build succeeded after a failure.',
            self::BuildFirstSuccess => 'A version built successfully for the first time.',
            self::ProjectAutoDisabled => 'Webhook build triggering was disabled after repeated failures (§8.5.17).',
            self::DomainVerificationFailing => 'A verified domain stopped verifying (§8.10.6).',
            self::DomainVerificationExpiring => 'A domain claim is approaching expiry.',
            self::CertificateIssuanceFailing => 'Certificate issuance or renewal is failing (§8.11).',
            self::WildcardExpiring => 'The certificate for this installation\'s own addresses needs renewing (§8.10.10).',
            self::QuotaExceeded => 'A configured quota was exceeded.',
            self::MemberInvited => 'Somebody was invited to an organisation.',
            self::PasswordReset => 'Your password was reset.',
            self::MfaEnrolled => 'Two-step sign-in was turned on for your account.',
            self::IdpBindingCreated => 'An identity-provider binding was created (§8.13.2).',
            self::AuditExportReady => 'The audit export you asked for is ready to download.',
            self::ErasureCompleted => 'Your personal data was erased from this installation (§8.22.9).',
            self::BreakGlassOpened => 'Somebody opened a break-glass grant on a project (§8.12.20).',
            self::PolicyReachabilityChanged => 'A reader policy changed what it admits (§8.12.9).',
            self::AgentClientRequested => 'A reader asked to connect an AI application that is waiting for approval (§8.24.11).',
            self::WebhookEndpointDisabled => 'A webhook endpoint was paused after its deliveries kept failing (§8.19.4).',
        };
    }

    /**
     * Who this reaches when nobody has expressed a preference (§8.18.2).
     *
     * 🛑 **Asked of the event, so a case added later is decided rather than
     * defaulted to nobody.** The match is exhaustive on purpose: a new event
     * that forgot this would otherwise inherit whatever the last `default`
     * arm happened to say, and "notifies nobody" is indistinguishable from a
     * broken mailer from the outside.
     *
     * 🛑 {@see NotificationAudience::ProjectOwners} must only appear for an
     * event {@see self::isProjectScoped()} agrees about, because the project
     * is where the owners come from.
     * `NotificationEventTest::test_every_event_that_reaches_project_owners_names_a_project()`
     * asserts the pair rather than trusting two matches written three screens
     * apart.
     */
    public function defaultAudience(): NotificationAudience
    {
        return match ($this) {
            self::BuildFailed,
            self::BuildRecovered,
            self::BuildFirstSuccess,
            self::ProjectAutoDisabled,
            self::QuotaExceeded,
            self::PolicyReachabilityChanged => NotificationAudience::ProjectOwners,

            self::WildcardExpiring,
            self::BreakGlassOpened => NotificationAudience::InstallationOwners,

            self::DomainVerificationFailing,
            self::DomainVerificationExpiring,
            self::CertificateIssuanceFailing,
            self::MemberInvited,
            self::IdpBindingCreated,
            self::WebhookEndpointDisabled,
            self::AgentClientRequested => NotificationAudience::OrganisationOwners,

            /*
             * 🛑 One mailbox each: facts about one person. Mailing an
             * organisation's owners about a colleague's second factor would
             * disclose a security event to people with no need for it.
             */
            self::PasswordReset,
            self::MfaEnrolled,
            self::AuditExportReady,
            self::ErasureCompleted => NotificationAudience::Subject,
        };
    }

    /**
     * Whether a person may choose to hear about this event, or not to
     * (§8.18.4).
     *
     * 🛑 Not where the event is about one person. That person is always told,
     * because a notice that their password changed is worth nothing if
     * whoever changed it could have turned it off. And nobody else may ask
     * for it, which a subscription would be.
     *
     * Nor where it belongs to no organisation: a subscription is made in one.
     */
    public function isSubscribable(): bool
    {
        return $this !== self::WildcardExpiring && $this->defaultAudience() !== NotificationAudience::Subject;
    }

    /** @return list<self> the events a person may subscribe to */
    public static function subscribable(): array
    {
        return array_values(array_filter(self::cases(), static fn (self $event): bool => $event->isSubscribable()));
    }

    /** @return list<string> every identifier, for validation and the API */
    public static function identifiers(): array
    {
        return array_map(static fn (self $event): string => $event->value, self::cases());
    }
}
