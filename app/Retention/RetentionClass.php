<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Retention;

/**
 * The §20.3 retention classes, as an enum rather than as strings.
 *
 * 🛑 §8.22.8 requires **one** retention table, "in this document (§20.3) and as
 * one configuration block", with exactly one named owner per class, a
 * `retention:report` command and "minimum and maximum bounds per class", and states the reason: "Scattered,
 * mutually inconsistent retention numbers are how a compliance claim quietly
 * becomes false."
 *
 * Before this enum existed the numbers lived in `config/analytics.php`,
 * `config/docup.php`, `config/webhooks.php` and as constants on
 * `AnalyticsRetention`, `Deletions`, `DomainVerificationEvent` and
 * `PreviewVersions` — seven places, four of them with no bounds at all. The
 * failure that invites is not a wrong number; it is a **right** number in one
 * place and a stale one in another, with a privacy notice quoting whichever the
 * operator read first.
 *
 * The enum is the key into `config/retention.php`. A class with no case here
 * cannot be configured, reported or purged, which is the point: adding a
 * retention period is adding a case, and the architecture test that forbids a
 * bare day count elsewhere makes that the only way in.
 *
 * @see Retention for the figure in force and its clamp
 */
enum RetentionClass: string
{
    case AuditEvents = 'audit_events';
    case AuditAnchors = 'audit_anchors';
    case AuditExports = 'audit_exports';
    case AccessDecisionDenials = 'access_decision_denials';
    case AccessDecisionAllows = 'access_decision_allows';
    case SecurityEvents = 'security_events';
    case PageViews = 'page_views';
    case AnalyticsSalt = 'analytics_salt';
    case SearchQueries = 'search_queries';
    case BuildLogs = 'build_logs';
    case BuildArtifactsRetained = 'build_artifacts_retained';
    case BuildArtifactsFailed = 'build_artifacts_failed';
    case PreviewArtifacts = 'preview_artifacts';
    case PreviewIdle = 'preview_idle';
    case QuarantinedObjects = 'quarantined_objects';
    case ManifestRevisions = 'manifest_revisions';
    case DomainVerificationEvents = 'domain_verification_events';
    case DomainTombstones = 'domain_tombstones';
    case SoftDeletedRows = 'soft_deleted_rows';
    case ApplicationLogs = 'application_logs';
    case NotificationDeliveries = 'notification_deliveries';
    case WebhookDeliveries = 'webhook_deliveries';

    /** §8.24.14's rollups of what AI agents did. */
    case AgentUsageHourly = 'agent_usage_hourly';

    /** §8.24.10's grants and their tokens, once revoked or run out. */
    case OAuthGrants = 'oauth_grants';

    /** §8.24.10's authorization codes. */
    case OAuthCodes = 'oauth_codes';

    /** §8.24.8's agent sign-ins that were never finished. */
    case OAuthPending = 'oauth_pending';

    /** §8.24.12's record that an identity provider's assertion was used. */
    case IdJagReplays = 'id_jag_replays';

    /** §8.24.11's fetched client metadata documents. */
    case OAuthClientMetadata = 'oauth_client_metadata';

    /**
     * §8.22.7, §20.3 (RM-523): invitations, from the day they were accepted,
     * revoked or ran out. Each holds the address it was sent to, and one
     * never accepted held it for ever.
     */
    case Invitations = 'invitations';

    /**
     * 🛑 Whether the operator may switch this class off entirely.
     *
     * Exactly one class answers false, and §8.22.6 is why: "`deleted_at` MUST
     * be a **recovery window, not a state**: a mandatory scheduled hard purge
     * at 30 days, not operator-optional, documented as the erasure latency
     * floor. Soft-deleted rows otherwise retain personal data indefinitely
     * while the product claims erasure."
     *
     * So the bound an operator may move is the *length* of the window, 1 to 90
     * days, and the thing they may not do is stop it running. Expressed as a
     * method on the class rather than as a flag in configuration, because a
     * configuration key called `enabled` is a key somebody sets to false.
     */
    public function isOperatorDisableable(): bool
    {
        return $this !== self::SoftDeletedRows;
    }

    /**
     * The unit the figure is expressed in.
     *
     * §20.3 is not uniformly in days and pretending otherwise would be the
     * easy lie: the analytics salt is **24 hours** and destroyed rather than
     * archived, a failed build's artifacts go at the terminal state with no
     * window at all, and two classes are counts — three artifact copies per
     * version, twenty manifest revisions. A report that rendered those as
     * "0 days" would read as "no retention", which is the opposite of what
     * each one means.
     */
    public function unit(): RetentionUnit
    {
        return match ($this) {
            self::AnalyticsSalt, self::OAuthClientMetadata => RetentionUnit::Hours,
            self::OAuthCodes, self::OAuthPending, self::IdJagReplays => RetentionUnit::Minutes,
            self::BuildArtifactsFailed => RetentionUnit::Immediate,
            self::BuildArtifactsRetained => RetentionUnit::Copies,
            self::ManifestRevisions => RetentionUnit::Revisions,
            default => RetentionUnit::Days,
        };
    }
}
