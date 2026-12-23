<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Retention — SPEC 8.22.8 and SPEC 20.3
|--------------------------------------------------------------------------
| 🛑 ONE block. SPEC 8.22.8: "One retention table MUST exist, in this document
| (SPEC 20.3) and as one configuration block", with exactly one named owner per
| class, a `retention:report` command, and "minimum and maximum bounds per
| class."
|
| It states the reason as well, which is the part worth keeping in front of
| whoever edits this file: "Scattered, mutually inconsistent retention numbers
| are how a compliance claim quietly becomes false."
|
| Nothing else holds these numbers: no other configuration file, and no class
| constant. The failure a second copy invites is not a wrong number. It is a right number here and a
| stale one there, with the privacy notice quoting whichever an operator read.
|
| Every row below is SPEC 20.3 verbatim: the same default, the same minimum, the
| same maximum, the same reason. If this file and SPEC 20.3 ever disagree, the
| specification is right and this is a bug — not the other way round, and not a
| licence to edit the table. SPEC 1.1's amendment protocol is how the table
| changes.
|
| `min` and `max` are the bounds an operator may move the figure between.
| `null` for `max` means SPEC 20.3's "none". A configured value outside the
| bounds is CLAMPED and the clamp is reported by `doctor` and by
| `retention:report`, never silently honoured and never silently ignored — see
| `App\Retention\Retention::clamped()`.
|
| `variable` names the one environment variable that governs the class, so
| `retention:report` can tell an operator what to set rather than making them
| search. A class with no variable is not configurable, and says why.
|
| `tables` is what the class's owner sweeps. A class whose
| table does not exist yet carries an empty list and a note saying so: SPEC 20.3
| is the plan and this is the record, and an absent sweep that claims to run is
| worse than one that admits it does not.
|
| 🛑 The figure is read from `env()` UNCAST, with SPEC 20.3's documented
| default in a `default` key beside it rather than as `env()`'s second
| argument. This looks like a redundancy and is not: `(int) env('VAR', 90)`
| returns 0 when an operator writes `VAR=ninety`, and 0 raised by a one-day
| floor is a one-day retention — every analytics row older than yesterday
| destroyed nightly by a job whose own report said the retention was one day
| and was therefore working correctly. `App\Retention\Retention::configured()`
| narrows with `is_numeric` and falls to `default`, so an unreadable value
| gives the DOCUMENTED period and a `doctor` finding, which is the only
| outcome of the three that is both safe and honest. SPEC 9.4 puts the
| analytics namespace at level 9 because this exact cast shipped once.
*/

return [

    'classes' => [

        /*
         * 400 days satisfies PCI DSS 4.0.1 §10.5.1. 🛑 The minimum is a year
         * because an operator claiming PCI compliance cannot go below one, and
         * the clamp is what stops a well-meant `DOCUP_AUDIT_RETENTION_DAYS=30`
         * from quietly invalidating that claim.
         *
         * 🛑 The sweep is NOT ours to run. §8.22.1 keeps the application's
         * database account from removing audit rows, so `AuditRetention`
         * retires them from `partitions:maintain`, on the maintenance
         * principal's connection (`database.connections.maintenance`). The
         * tables are listed so the report is complete; the purge job reports
         * them as delegated rather than sweeping them.
         */
        'audit_events' => [
            'days' => env('DOCUP_AUDIT_RETENTION_DAYS'),
            'default' => 400,
            'min' => 365,
            'max' => null,
            'variable' => 'DOCUP_AUDIT_RETENTION_DAYS',
            'tables' => ['audit_events'],
            // §8.22.1 holds the application to INSERT and SELECT here; the purge job reports it rather than attempting it
            'owner' => 'maintenance-principal',
            'note' => '400 days satisfies PCI DSS 4.0.1 §10.5.1; cannot drop below one year if the operator claims it',
        ],

        /*
         * "Anchors outlive nothing they anchor" — §20.3. An anchor whose events
         * are gone is still the evidence that they were not edited while they
         * existed, so it follows the events rather than carrying a figure of
         * its own. No variable, deliberately: a separately configurable anchor
         * retention is a way to end up with anchors shorter than the chain.
         */
        'audit_anchors' => [
            'days' => null,
            'min' => null,
            'max' => null,
            'variable' => null,
            'tables' => ['audit_anchors'],
            'follows' => 'audit_events',
            // same privilege boundary as the events it anchors
            'owner' => 'maintenance-principal',
            'note' => 'anchors outlive nothing they anchor, so they follow the audit_events figure',
        ],

        /*
         * The files a dashboard audit export leaves for its requester, not
         * the log. Short by default, because a file is outside the triggers
         * and privileges that protect the rows it was copied from.
         */
        'audit_exports' => [
            'days' => env('DOCUP_AUDIT_EXPORT_RETENTION_DAYS'),
            'default' => 2,
            'min' => 1,
            'max' => 30,
            'variable' => 'DOCUP_AUDIT_EXPORT_RETENTION_DAYS',
            'tables' => [],
            'owner' => 'docup:purge',
            'note' => 'the files written for a dashboard export, not the log itself; never served past this period',
        ],

        'access_decision_denials' => [
            'days' => env('DOCUP_ACCESS_DECISION_RETENTION_DAYS'),
            'default' => 90,
            'min' => 30,
            'max' => 400,
            'variable' => 'DOCUP_ACCESS_DECISION_RETENTION_DAYS',
            'tables' => ['access_decisions'],
            // swept by DROP PARTITION, which §20.3 names as the method
            'owner' => 'docup:purge',
            'note' => 'day-partitioned; purged by DROP PARTITION, every deny and challenge written in full (§8.22.2)',
        ],

        /*
         * §20.3 lists allows as their own class with the same bounds, and they
         * are a different shape of row: one per session, version and hour,
         * counter-incremented (§8.22.2). Same partitions, so the same sweep —
         * but a separate figure, because an operator who wants denials for a
         * year and aggregates for a quarter is asking for something reasonable.
         */
        'access_decision_allows' => [
            'days' => env('DOCUP_ACCESS_ALLOW_RETENTION_DAYS'),
            'default' => 90,
            'min' => 30,
            'max' => 400,
            'variable' => 'DOCUP_ACCESS_ALLOW_RETENTION_DAYS',
            'tables' => ['access_decisions'],
            // the same partitions as the denials, so the same DROP
            'owner' => 'docup:purge',
            'note' => 'one row per session, version and hour, counter-incremented',
        ],

        /*
         * 🛑 §20.3: "The only place a raw IP exists." Seven days, one minimum,
         * thirty maximum — the tightest window in the table, and the class with
         * the shortest distance between a configuration mistake and a
         * notifiable one.
         *
         * `security_events` is the table §8.22.2 names (C-10). It
         * is not yet the only one holding raw addresses: Laravel's own
         * `sessions` table has `ip_address` and `user_agent` columns, which the
         * §8.22.7 register classifies `personal` under THIS retention class, so
         * both are swept on this figure and the register and this file agree
         * rather than each describing half of it.
         */
        'security_events' => [
            'days' => env('DOCUP_SECURITY_EVENT_RETENTION_DAYS'),
            'default' => 7,
            'min' => 1,
            'max' => 30,
            'variable' => 'DOCUP_SECURITY_EVENT_RETENTION_DAYS',
            'tables' => ['security_events', 'sessions'],
            // the shortest window in the table, so the one job owns it directly
            'owner' => 'docup:purge',
            'note' => 'the only place a raw IP exists: security_events, and sessions.ip_address, which the §8.22.7 register files here',
        ],

        /*
         * 25 months is the CNIL audience-measurement ceiling, expressed as 760
         * days because retention is compared against a `DATE` column and a
         * fixed number of days is a number an operator can check. 25 months is
         * 760 or 762 days depending where the window falls; the shorter reading
         * is the one that cannot overrun.
         */
        'page_views' => [
            'days' => env('DOCUP_ANALYTICS_RETENTION_DAYS'),
            'default' => 90,
            'min' => 1,
            'max' => 760,
            'variable' => 'DOCUP_ANALYTICS_RETENTION_DAYS',
            'tables' => ['page_views', 'page_feedback', 'broken_links'],
            // §17's Phase 31 exit criterion asserts that job is scheduled and sweeps the day-91 rows
            'owner' => 'docup:analytics-retention',
            'note' => '25 months is the CNIL audience-measurement ceiling; page_feedback and broken_links are the same rollup class',
        ],

        /*
         * 🛑 §20.3: "Destroyed, not archived." Twenty-four hours is both the
         * default and the maximum, which is the only row in the table where
         * those are the same number — and they are the same number because the
         * salt is what makes a visitor hash re-identifiable. §8.22.9: "Analytics
         * visitor hashes make reader erasure impossible **by design** — that is
         * the point, and it is why the salt must be destroyed."
         *
         * Not configurable. A variable here would be a variable somebody raises
         * to debug something.
         */
        'analytics_salt' => [
            'days' => null,
            'hours' => 24,
            'default' => 24,
            'min' => null,
            'max' => 24,
            'variable' => null,
            'tables' => ['analytics_salts'],
            // rotated FIRST in that job, before any delete, so a failed purge still destroys the salt
            'owner' => 'docup:analytics-retention',
            'note' => '🛑 destroyed, not archived: the salt is what makes a visitor hash re-identifiable (§8.22.9)',
        ],

        /*
         * Redacted at write, k-anonymity on display (§20.3). Falls back to the
         * `page_views` variable when its own is unset, so an operator who set
         * `DOCUP_ANALYTICS_RETENTION_DAYS` before this class had a variable of
         * its own keeps the behaviour they configured.
         */
        'search_queries' => [
            'days' => env('DOCUP_SEARCH_QUERY_RETENTION_DAYS', env('DOCUP_ANALYTICS_RETENTION_DAYS')),
            'default' => 90,
            'min' => 1,
            'max' => 760,
            'variable' => 'DOCUP_SEARCH_QUERY_RETENTION_DAYS',
            'tables' => ['search_queries'],
            // one of that job's tables; `docup:search-retention` sweeps the INDEX, which is a different class
            'owner' => 'docup:analytics-retention',
            'note' => 'redacted at write, k-anonymity on display; defaults to the page_views figure',
        ],

        /*
         * `build_logs` does not exist as a table: §8.5.21's log lives on
         * `build_steps` and in the step output rows. Listed with the tables
         * that actually hold it rather than with a name from the plan, so the
         * sweep is the one that runs.
         */
        'build_logs' => [
            'days' => env('DOCUP_BUILD_LOG_RETENTION_DAYS'),
            'default' => 90,
            'min' => 7,
            'max' => 400,
            'variable' => 'DOCUP_BUILD_LOG_RETENTION_DAYS',
            'tables' => ['build_steps'],
            'owner' => 'docup:purge',
            'note' => 'redacted by the §8.5.21 Monolog processor before it is stored',
        ],

        'build_artifacts_retained' => [
            'copies' => env('DOCUP_BUILD_ARTIFACT_COPIES'),
            'default' => 3,
            'min' => 1,
            'max' => null,
            'variable' => 'DOCUP_BUILD_ARTIFACT_COPIES',
            'tables' => [],
            // ~~reaped inline when a version publishes, not on a schedule: the count is per version and only that version's publish knows it~~ FAILED (2026-12-08): nothing ever called the reaper on publish, and a publish CANNOT do this job - SPEC 8.8.9 requires a build to be observed unreferenced TWICE at two separate times, and a publish is one moment. Owned by the two-phase collector, which SPEC 8.8.9 always required
            'owner' => 'docup:purge',
            'note' => 'plus anything referenced by a manifest or a pin, which is never swept; counted per (version, component), because three copies of one component is not three copies of a composed version',
        ],

        'build_artifacts_failed' => [
            'min' => null,
            'max' => null,
            'variable' => null,
            'tables' => [],
            // discarded at the terminal state by BuildPipeline, which is inline by definition; `docup:purge` is the belt for the build whose worker died between the failure and the discard
            'owner' => 'docup:purge',
            'note' => 'deleted at the terminal state; there is no window to configure',
        ],

        'preview_artifacts' => [
            'days' => env('DOCUP_PREVIEW_ARTIFACT_DAYS'),
            'default' => 7,
            'min' => 1,
            'max' => 90,
            'variable' => 'DOCUP_PREVIEW_ARTIFACT_DAYS',
            'tables' => ['version_previews'],
            // §8.20.1's deadline is set at pull-request close and that job honours it
            'owner' => 'docup:previews:purge',
            'note' => 'measured from pull-request close, not from the build (§8.20.1)',
        ],

        /*
         * 🛑 How long an open preview may go with no delivery that changed it
         * before it is closed as abandoned (RM-792, B18-15). A pull request
         * merged while DocUp was down for an upgrade sent its `closed` event
         * to nothing, and GitHub does not resend one by itself, so the
         * preview stayed public with its files held from collection for ever.
         * The next push to a still-open pull request opens it again.
         */
        'preview_idle' => [
            'days' => env('DOCUP_PREVIEW_IDLE_DAYS'),
            'default' => 30,
            'min' => 7,
            'max' => 365,
            'variable' => 'DOCUP_PREVIEW_IDLE_DAYS',
            'tables' => ['version_previews'],
            'owner' => 'docup:previews:purge',
            'note' => 'an open preview with no delivery for this long is closed; its purge window starts then',
        ],

        /*
         * The grace before a swept object is hard-deleted. No table yet: the
         * quarantine is object storage, not rows, and the sweep belongs to the
         * artifact store.
         */
        'quarantined_objects' => [
            'days' => env('DOCUP_QUARANTINE_GRACE_DAYS'),
            'default' => 14,
            'min' => 7,
            'max' => 90,
            'variable' => 'DOCUP_QUARANTINE_GRACE_DAYS',
            'tables' => ['gc_candidates'],
            // swept by SPEC 8.8.9's collector inside `docup:purge`. 🛑 `grace_until` is STORED on the row, not recomputed from this figure: the grace is a promise made at the moment of the sweep, and lowering this would otherwise destroy objects an operator was still inside the window for
            'owner' => 'docup:purge',
            'note' => 'grace before hard delete; the quarantine is object storage, and `gc_candidates` is only the register that names it',
        ],

        /*
         * Twenty is measured, not guessed (§18.26): twenty revisions of 10,000
         * versions with five components each took 1.16 GB on MySQL 8.4, most
         * of it the composition JSON. The cost scales with this figure.
         */
        'manifest_revisions' => [
            'revisions' => env('DOCUP_MANIFEST_REVISIONS'),
            'default' => 20,
            'min' => 2,
            'max' => null,
            'variable' => 'DOCUP_MANIFEST_REVISIONS',
            'tables' => ['project_version_manifests'],
            // 🛑 the count is not the whole rule: what a version serves and what it could roll back to survive it, whatever their age
            'owner' => 'docup:purge',
            'note' => 'plus the one a version serves, the one it replaced and the one a rollback returns to',
        ],

        'domain_verification_events' => [
            'days' => env('DOCUP_DOMAIN_EVENT_RETENTION_DAYS'),
            'default' => 400,
            'min' => 90,
            'max' => null,
            'variable' => 'DOCUP_DOMAIN_EVENT_RETENTION_DAYS',
            'tables' => ['domain_verification_events'],
            // swept beside the re-verification that produces them
            'owner' => 'docup:domains:verify --purge',
            'note' => 'ownership evidence, which is why the minimum is a quarter rather than a week',
        ],

        'domain_tombstones' => [
            'days' => env('DOCUP_DOMAIN_TOMBSTONE_DAYS'),
            'default' => 90,
            'min' => 30,
            'max' => 365,
            'variable' => 'DOCUP_DOMAIN_TOMBSTONE_DAYS',
            'tables' => ['domain_tombstones'],
            'owner' => 'docup:purge',
            'note' => 'the reclaim window for a hostname\'s prior owner (§8.10.9)',
        ],

        /*
         * 🛑 THE ERASURE LATENCY FLOOR, and the one class an operator cannot
         * switch off. §8.22.6: "a mandatory scheduled hard purge at 30 days,
         * not operator-optional, documented as the erasure latency floor. Soft-
         * deleted rows otherwise retain personal data indefinitely while the
         * product claims erasure."
         *
         * The window's LENGTH moves between 1 and 90 days. Its existence does
         * not — see `RetentionClass::isOperatorDisableable()`, which answers
         * false for this case alone, and the architecture test that asserts it
         * stays the only one.
         */
        'soft_deleted_rows' => [
            'days' => env('DOCUP_RECOVERY_WINDOW_DAYS'),
            'default' => 30,
            'min' => 1,
            'max' => 90,
            'variable' => 'DOCUP_RECOVERY_WINDOW_DAYS',
            'tables' => [],
            // 🛑 the class this job was created for, and the one an operator cannot switch off
            'owner' => 'docup:purge',
            'note' => '🛑 not operator-disableable: this is the erasure latency floor (§8.22.6)',
        ],

        'application_logs' => [
            'days' => env('DOCUP_LOG_RETENTION_DAYS'),
            'default' => 90,
            'min' => 7,
            'max' => 400,
            'variable' => 'DOCUP_LOG_RETENTION_DAYS',
            'tables' => [],
            /*
             * Files on disk rather than rows, so no tables. Swept by the
             * `daily` channel's own rotation, which AppServiceProvider sets
             * from this figure (RM-59: before that, nothing read it and the
             * shipped channel was one file never rotated). The stderr copy
             * belongs to the container log driver and the operator's
             * collector, and its retention is theirs; the note says so.
             */
            'owner' => 'logging.channels.daily',
            'note' => 'the on-host daily file, redacted by the §8.5.21 Monolog processor and rotated at this figure; the stderr copy is kept by your container log driver',
        ],

        'notification_deliveries' => [
            'days' => env('DOCUP_NOTIFICATION_RETENTION_DAYS'),
            'default' => 90,
            'min' => 7,
            'max' => 400,
            'variable' => 'DOCUP_NOTIFICATION_RETENTION_DAYS',
            'tables' => ['notification_digest_items', 'notification_suppressions'],
            'owner' => 'docup:purge',
            'note' => '🛑 recipient lists are personal data with their own retention (§8.18.4)',
        ],

        'webhook_deliveries' => [
            'days' => env('DOCUP_WEBHOOK_DELIVERY_RETENTION_DAYS'),
            'default' => 30,
            'min' => 7,
            'max' => 90,
            'variable' => 'DOCUP_WEBHOOK_DELIVERY_RETENTION_DAYS',
            'tables' => ['webhook_deliveries', 'incoming_webhook_deliveries'],
            // already scheduled, already reading one number
            'owner' => 'docup:webhooks:prune',
            'note' => 'including replay payloads, which is why the maximum is 90 days and not 400',
        ],

        // RM-523: counted from acceptance, revocation or expiry, whichever came.
        'invitations' => [
            'days' => env('DOCUP_INVITATION_RETENTION_DAYS'),
            'default' => 30,
            'min' => 1,
            'max' => 400,
            'variable' => 'DOCUP_INVITATION_RETENTION_DAYS',
            'tables' => ['invitations'],
            'owner' => 'docup:purge',
            'note' => 'each holds the address it was sent to; the audit chain keeps the events',
        ],

        'agent_usage_hourly' => [
            'days' => env('DOCUP_AGENT_USAGE_RETENTION_DAYS'),
            'default' => 90,
            'min' => 1,
            'max' => 400,
            'variable' => 'DOCUP_AGENT_USAGE_RETENTION_DAYS',
            'tables' => ['agent_usage_hourly'],
            'owner' => 'docup:purge',
            'note' => '§8.24.14\'s rollups of what AI agents did. No query text',
        ],

        /*
         * Counted from the day a grant was revoked or ran out, not from the
         * day it was made. 🛑 A rotated refresh token goes with its grant and
         * not before: it is what shows that a stolen one was used again
         * (§8.24.10).
         */
        'oauth_grants' => [
            'days' => null,
            'default' => 30,
            'min' => null,
            'max' => null,
            'variable' => null,
            'tables' => ['oauth_grants', 'oauth_tokens'],
            'owner' => 'docup:purge',
            'note' => 'after a grant is revoked or runs out; the audit chain keeps the events (§8.24.14)',
        ],

        'oauth_codes' => [
            'minutes' => null,
            'default' => 10,
            'min' => null,
            'max' => 10,
            'variable' => null,
            'tables' => ['oauth_authorization_codes'],
            'owner' => 'docup:readers:maintain',
            'note' => 'after a code runs out: single use, live for 60 seconds. Swept hourly; both rules hold on every use',
        ],

        'oauth_pending' => [
            'minutes' => null,
            'default' => 60,
            'min' => null,
            'max' => null,
            'variable' => null,
            'tables' => ['oauth_pending_authorizations'],
            'owner' => 'docup:readers:maintain',
            'note' => 'after its ten minutes run out: a reader who left before consenting (§8.24.8)',
        ],

        /*
         * Not a figure anybody sets: the assertion's own five minutes and two
         * of clock skew, after which it is refused as expired without asking.
         */
        'id_jag_replays' => [
            'minutes' => null,
            'default' => 7,
            'min' => null,
            'max' => 7,
            'variable' => null,
            'tables' => ['id_jag_replays'],
            'owner' => 'docup:readers:maintain',
            'note' => 'that an identity provider\'s assertion was used, as a hash, until it would be refused as expired (§8.24.12). Swept hourly',
        ],

        'oauth_client_metadata' => [
            'hours' => 24,
            'default' => 24,
            'min' => null,
            'max' => 24,
            'variable' => null,
            'tables' => ['oauth_clients'],
            'owner' => 'docup:readers:maintain',
            'note' => 'a fetched client metadata document (§8.24.11). Kept past this, unused, only while something is connected through it, so its connections still have a name',
        ],

    ],

];
