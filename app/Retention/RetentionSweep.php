<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Retention;

use App\Audit\AuditExports;
use App\Operations\PartitionedTable;
use App\Operations\Partitions;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The §20.3 classes `docup:purge` sweeps itself, as bounded batched deletes.
 *
 * 🛑 Three of these — `sessions`, `build_steps` and `domain_tombstones` —
 * have no other sweep, and a fourth, `access_decisions`, is partitioned
 * for a `DROP PARTITION` that nothing else issues. §20.3 publishes a
 * retention period for each of them. A published period nothing enforces
 * is the quietly-false compliance claim §8.22.8 names in its own
 * rationale, so sweeping these is the point of the clause rather than a
 * tidy-up beside it.
 *
 * ## Bounded, like every other sweep here
 *
 * `BATCH` rows per statement and `MAX_BATCHES` statements per table per run,
 * the same ceiling `AnalyticsRetention` uses and for the same reason: one
 * night's run must not become an unbounded delete against a hot table. A run
 * that hits its ceiling reports the table as incomplete rather than pretending
 * it finished — the next run continues, and an operator watching the report
 * sees a table that never completes.
 */
final class RetentionSweep
{
    /** Rows per delete statement. */
    public const int BATCH = 1_000;

    /** Statements per table per run, so one night cannot run unbounded. */
    public const int MAX_BATCHES = 200;

    /**
     * @param  Retention  $retention  the retention figure in force for each class (§20.3)
     * @param  Partitions  $partitions  adds the partitions a table will need (§10.9)
     * @param  AuditExports  $exports  the audit export files, which have a period too
     * @param  ManifestRevisions  $manifests  the published revisions each version keeps
     */
    public function __construct(
        private readonly Retention $retention,
        private readonly Partitions $partitions,
        private readonly AuditExports $exports,
        private readonly ManifestRevisions $manifests,
    ) {}

    /**
     * Sweep every class this job owns.
     *
     * @return array<string, array{class: string, deleted: int, incomplete: bool, detail: string}>
     */
    public function run(bool $dryRun = false, ?Carbon $now = null): array
    {
        $at = $now instanceof Carbon ? $now->copy() : Carbon::now('UTC');

        return [
            'security_events' => $this->securityEvents($dryRun, $at),
            'sessions' => $this->sessions($dryRun, $at),
            'build_steps' => $this->buildSteps($dryRun, $at),
            'domain_tombstones' => $this->domainTombstones($dryRun, $at),
            'notification_digest_items' => $this->digestItems($dryRun, $at),
            'notification_suppressions' => $this->lapsedSuppressions($dryRun, $at),
            'access_decisions' => $this->accessDecisions($dryRun, $at),
            'agent_usage_hourly' => $this->agentUsage($dryRun, $at),
            'oauth_grants' => $this->agentGrants($dryRun, $at),
            'invitations' => $this->invitations($dryRun, $at),
            'oauth_tokens' => $this->agentTokens($dryRun, $at),
            'project_version_manifests' => $this->manifests->prune($dryRun),
            'audit exports (files)' => $this->auditExports($dryRun),
        ];
    }

    /**
     * 🛑 §20.3's `security_events` class, on the table it is named for.
     *
     * "The only place a raw IP exists", for seven days by default and thirty
     * at most — the tightest window in the table, because the raw address is
     * the most identifying thing DocUp stores about anyone it has not
     * identified. Swept on `occurred_at` against the configured figure, so
     * lowering the setting shortens the window for rows already written.
     *
     * @return array{class: string, deleted: int, incomplete: bool, detail: string}
     */
    private function securityEvents(bool $dryRun, Carbon $at): array
    {
        $days = $this->retention->days(RetentionClass::SecurityEvents);
        $cutoff = $at->copy()->subDays($days);

        return $this->delete(
            class: RetentionClass::SecurityEvents,
            table: 'security_events',
            dryRun: $dryRun,
            detail: 'security events and their raw addresses older than '.$days.' days',
            apply: static fn (): Builder => DB::table('security_events')
                ->where('occurred_at', '<', $cutoff),
        );
    }

    /**
     * §8.24.14's usage rollups.
     *
     * @return array{class: string, deleted: int, incomplete: bool, detail: string}
     */
    private function agentUsage(bool $dryRun, Carbon $at): array
    {
        $days = $this->retention->days(RetentionClass::AgentUsageHourly);
        $cutoff = $at->copy()->subDays($days);

        return $this->delete(
            class: RetentionClass::AgentUsageHourly,
            table: 'agent_usage_hourly',
            dryRun: $dryRun,
            detail: 'agent usage older than '.$days.' days',
            apply: static fn (): Builder => DB::table('agent_usage_hourly')->where('hour', '<', $cutoff),
        );
    }

    /**
     * Grants to AI agents that ended. Their tokens go with them, by cascade.
     *
     * @return array{class: string, deleted: int, incomplete: bool, detail: string}
     */
    private function agentGrants(bool $dryRun, Carbon $at): array
    {
        $days = $this->retention->days(RetentionClass::OAuthGrants);
        $cutoff = $at->copy()->subDays($days);

        return $this->delete(
            class: RetentionClass::OAuthGrants,
            table: 'oauth_grants',
            dryRun: $dryRun,
            detail: 'agent grants revoked or run out more than '.$days.' days ago, with their tokens',
            apply: static fn (): Builder => DB::table('oauth_grants')
                ->where(static fn (Builder $ended): Builder => $ended->where('revoked_at', '<', $cutoff)->orWhere('expires_at', '<', $cutoff)),
        );
    }

    /**
     * Invitations that were accepted, revoked or ran out (RM-523). A pending
     * one is kept: it is a live offer, and its row is what accepts it.
     *
     * @return array{class: string, deleted: int, incomplete: bool, detail: string}
     */
    private function invitations(bool $dryRun, Carbon $at): array
    {
        $days = $this->retention->days(RetentionClass::Invitations);
        $cutoff = $at->copy()->subDays($days);

        return $this->delete(
            class: RetentionClass::Invitations,
            table: 'invitations',
            dryRun: $dryRun,
            detail: 'invitations accepted, revoked or run out more than '.$days.' days ago',
            apply: static fn (): Builder => DB::table('invitations')
                ->where(static fn (Builder $ended): Builder => $ended
                    ->where('accepted_at', '<', $cutoff)
                    ->orWhere('revoked_at', '<', $cutoff)
                    ->orWhere('expires_at', '<', $cutoff)),
        );
    }

    /**
     * Access tokens that ran out, of grants that may still be live: one is
     * issued an hour for as long as an agent is used.
     *
     * 🛑 Never a rotated refresh token of a live grant. Its second use is how a
     * stolen token is caught (§8.24.10), and a deleted one would be merely
     * unknown.
     *
     * @return array{class: string, deleted: int, incomplete: bool, detail: string}
     */
    private function agentTokens(bool $dryRun, Carbon $at): array
    {
        $days = $this->retention->days(RetentionClass::OAuthGrants);
        $cutoff = $at->copy()->subDays($days);

        return $this->delete(
            class: RetentionClass::OAuthGrants,
            table: 'oauth_tokens',
            dryRun: $dryRun,
            detail: 'agent access tokens that ran out more than '.$days.' days ago',
            apply: static fn (): Builder => DB::table('oauth_tokens')->where('kind', 'access')->where('expires_at', '<', $cutoff),
        );
    }

    /**
     * 🛑 The same class on Laravel's own `sessions` table.
     *
     * `security_events` is the table §8.22.2 names, but it is not the only one
     * holding raw addresses: `sessions` has `ip_address` and `user_agent`,
     * which the §8.22.7 register files under this very class. So the register
     * and `config/retention.php` agree, and this is the sweep that makes the
     * figure true there too.
     *
     * `last_activity` is a Unix timestamp rather than a `DATETIME(3)`, because
     * the table is the framework's and §8.22.13's rule about `DATETIME(3)`
     * governs DocUp's own schema. Compared as an integer for that reason.
     *
     * @return array{class: string, deleted: int, incomplete: bool, detail: string}
     */
    private function sessions(bool $dryRun, Carbon $at): array
    {
        $days = $this->retention->days(RetentionClass::SecurityEvents);
        $cutoff = $at->copy()->subDays($days)->getTimestamp();

        return $this->delete(
            class: RetentionClass::SecurityEvents,
            table: 'sessions',
            dryRun: $dryRun,
            detail: 'raw IP and user agent older than '.$days.' days',
            apply: static fn (): Builder => DB::table('sessions')
                ->where('last_activity', '<', $cutoff),
        );
    }

    /**
     * §20.3's `build_logs` class, on the table that actually holds them.
     *
     * The plan calls the class `build_logs`; there is no such table. §8.5.21's
     * log is stored on `build_steps`, already redacted by the Monolog
     * processor, so that is what the window applies to.
     *
     * @return array{class: string, deleted: int, incomplete: bool, detail: string}
     */
    private function buildSteps(bool $dryRun, Carbon $at): array
    {
        $days = $this->retention->days(RetentionClass::BuildLogs);
        $cutoff = $at->copy()->subDays($days);

        return $this->delete(
            class: RetentionClass::BuildLogs,
            table: 'build_steps',
            dryRun: $dryRun,
            detail: 'step rows older than '.$days.' days',
            apply: static fn (): Builder => DB::table('build_steps')
                ->where('created_at', '<', $cutoff),
        );
    }

    /**
     * §20.3's `domain_tombstones` class: the prior owner's reclaim window.
     *
     * 🛑 Swept on `released_at` and the **configured** figure, not on the
     * `expires_at` the row was written with. The two are the same ninety days
     * by default, and they come apart the moment an operator changes the
     * variable: `expires_at` was computed when the hostname was released and
     * does not move, so sweeping on it would honour a figure nobody can see in
     * the configuration. `expires_at` remains what the prior owner is shown;
     * this is what the retention table promises.
     *
     * @return array{class: string, deleted: int, incomplete: bool, detail: string}
     */
    private function domainTombstones(bool $dryRun, Carbon $at): array
    {
        $days = $this->retention->days(RetentionClass::DomainTombstones);
        $cutoff = $at->copy()->subDays($days);

        return $this->delete(
            class: RetentionClass::DomainTombstones,
            table: 'domain_tombstones',
            dryRun: $dryRun,
            detail: 'released more than '.$days.' days ago',
            apply: static fn (): Builder => DB::table('domain_tombstones')
                ->where('released_at', '<', $cutoff),
        );
    }

    /**
     * §20.3's `notification_deliveries` class, on the digest items.
     *
     * §8.18.4 puts it plainly: recipient lists are personal data with their
     * own retention. A digest item names a user and an event, and it has no
     * reason to outlive the digest it was gathered for.
     *
     * @return array{class: string, deleted: int, incomplete: bool, detail: string}
     */
    private function digestItems(bool $dryRun, Carbon $at): array
    {
        $days = $this->retention->days(RetentionClass::NotificationDeliveries);
        $cutoff = $at->copy()->subDays($days);

        return $this->delete(
            class: RetentionClass::NotificationDeliveries,
            table: 'notification_digest_items',
            dryRun: $dryRun,
            detail: 'digest items older than '.$days.' days',
            apply: static fn (): Builder => DB::table('notification_digest_items')
                ->where('created_at', '<', $cutoff),
        );
    }

    /**
     * 🛑 Lapsed suppressions only. A suppression with no expiry is NEVER swept.
     *
     * This is the one sweep in the file where the retention period is the
     * wrong instrument, and getting it wrong would be worse than not sweeping
     * at all. A `notification_suppressions` row is a **do-not-send** record:
     * an unsubscribe, or a hard bounce. Deleting it on a ninety-day window
     * would resume mail to somebody who asked to stop — turning a retention
     * control into a consent violation, and re-opening by hand the exact
     * defect §8.18.4 records as "the digest that outran an unsubscribe".
     *
     * So only a suppression that carries a finite `expires_at` already in the
     * past is deleted, because that row has stopped suppressing anything. A
     * permanent one stays for as long as the address might be mailed, which is
     * for ever, and that is the correct answer: the lawful basis for keeping it
     * is the objection it records.
     *
     * @return array{class: string, deleted: int, incomplete: bool, detail: string}
     */
    private function lapsedSuppressions(bool $dryRun, Carbon $at): array
    {
        $cutoff = $at->copy();

        return $this->delete(
            class: RetentionClass::NotificationDeliveries,
            table: 'notification_suppressions',
            dryRun: $dryRun,
            detail: '🛑 lapsed temporary suppressions only; a permanent one is never swept',
            apply: static fn (): Builder => DB::table('notification_suppressions')
                ->whereNotNull('expires_at')
                ->where('expires_at', '<', $cutoff),
        );
    }

    /**
     * Dashboard audit exports past their period. Files, so there is no table
     * to delete from.
     *
     * @return array{class: string, deleted: int, incomplete: bool, detail: string}
     */
    private function auditExports(bool $dryRun): array
    {
        return [
            'class' => RetentionClass::AuditExports->value,
            'deleted' => $this->exports->prune($dryRun),
            'incomplete' => false,
            'detail' => 'export files older than '.$this->retention->days(RetentionClass::AuditExports).' days',
        ];
    }

    /**
     * §20.3's two `access_decisions` classes, by `DROP PARTITION`.
     *
     * §20.3 names the method for this table — "Day-partitioned; purge by
     * `DROP PARTITION`" — and the reason is in §9.2's budget: a `DELETE` over a
     * day of denials on the delivery plane's hottest table is a lock nobody
     * asked for, while dropping a partition is metadata.
     *
     * 🛑 Denials and aggregated allows are separate classes with separate
     * figures and **one** set of partitions, so a partition may only go when
     * it is past BOTH. Taking the longer of the two is the only answer that
     * cannot delete a row the other class still promises to keep — an operator
     * who sets denials to 400 days and allows to 30 gets 400 days of
     * partitions, with the aggregates inside them, and the report says so
     * rather than claiming thirty.
     *
     * @return array{class: string, deleted: int, incomplete: bool, detail: string}
     */
    private function accessDecisions(bool $dryRun, Carbon $at): array
    {
        $denials = $this->retention->days(RetentionClass::AccessDecisionDenials);
        $allows = $this->retention->days(RetentionClass::AccessDecisionAllows);
        $days = max($denials, $allows);

        $cutoff = $at->copy()->subDays($days)->toDateString();

        $doomed = $this->partitions->expired(PartitionedTable::AccessDecisions, $cutoff);

        if ($doomed !== [] && ! $dryRun) {
            /*
             * 🛑 As the maintenance principal, not as this application
             * (§8.22.1). The application's database user holds no
             * ALTER or DROP any more, so this statement cannot run on its
             * connection. That is the point: the same privilege would let it
             * drop the audit log's triggers. `docup:purge` runs in the
             * scheduler, which is the one container given the maintenance
             * credentials.
             *
             * A refusal is reported as an incomplete class rather than thrown,
             * so a purge run somewhere without those credentials still sweeps
             * every other class, and says which one it could not.
             */
            try {
                $this->partitions->drop(PartitionedTable::AccessDecisions, $doomed);
            } catch (\Throwable $refused) {
                return [
                    'class' => RetentionClass::AccessDecisionDenials->value.' + '.RetentionClass::AccessDecisionAllows->value,
                    'deleted' => 0,
                    'incomplete' => true,
                    'detail' => 'could not DROP PARTITION '.implode(', ', $doomed).' as the maintenance principal: '
                        .$refused->getMessage(),
                ];
            }
        }

        return [
            'class' => RetentionClass::AccessDecisionDenials->value.' + '.RetentionClass::AccessDecisionAllows->value,
            'deleted' => count($doomed),
            'incomplete' => false,
            'detail' => $doomed === []
                ? 'no partition is wholly past '.$days.' days'
                : 'DROP PARTITION '.implode(', ', $doomed).' (the longer of '.$denials.' and '.$allows.' days)',
        ];
    }

    /**
     * Delete in bounded batches, reporting whether the run finished.
     *
     * @param  \Closure(): Builder  $apply
     * @return array{class: string, deleted: int, incomplete: bool, detail: string}
     */
    private function delete(
        RetentionClass $class,
        string $table,
        bool $dryRun,
        string $detail,
        \Closure $apply,
    ): array {
        if ($dryRun) {
            return [
                'class' => $class->value,
                'deleted' => $apply()->count(),
                'incomplete' => false,
                'detail' => $detail,
            ];
        }

        $deleted = 0;
        $batches = 0;

        do {
            $taken = $apply()->limit(self::BATCH)->delete();

            $deleted += $taken;
            $batches++;
        } while ($taken === self::BATCH && $batches < self::MAX_BATCHES);

        return [
            'class' => $class->value,
            'deleted' => $deleted,
            'incomplete' => $taken === self::BATCH,
            'detail' => $detail,
        ];
    }
}
