<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Commands;

use App\Audit\AuditRetention;
use App\Logging\RedactSecrets;
use App\Operations\MaintenancePrincipal;
use App\Operations\MaintenanceWindow;
use App\Operations\PartitionedTable;
use App\Operations\Partitions;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * `docup:partitions:maintain` — §10.9's partition-management job and its alerting.
 *
 * ## 🛑 Why this is scheduled and not a runbook step
 *
 * §10.9 calls a missing partition "a classic self-host outage", and the reason
 * is the shape of the failure rather than its severity. Nothing is wrong on the
 * day the job stops running. Nothing is wrong a month later. The installation
 * is fine until the horizon runs out, at which point — without the `MAXVALUE`
 * catch-all — every audited action starts failing, and §8.22.4 writes the audit
 * row in the mutation's own transaction, so the dashboard stops accepting
 * writes. A failure whose cause is fourteen months upstream of its symptom is
 * not one an operator can be asked to remember.
 *
 * ## 🛑 Why the alerting is the other half of the requirement
 *
 * The catch-all converts that outage into a degradation, and a degradation
 * nobody is told about is worse than an outage in one specific way: it has no
 * deadline. Events pile into one partition, retention can no longer drop them
 * by month, and the cheap repair {@see Partitions} describes expires the moment
 * the first row lands. So this command is loud, in three places that do not
 * depend on an operator thinking to look:
 *
 *   1. a non-zero exit, which is what the scheduler reports;
 *   2. `Log::error`, which reaches `docker logs` and whatever the installation
 *      ships its logs to — redacted by {@see RedactSecrets};
 *   3. `docup:doctor`, which reports the same state on demand.
 *
 * 🛑 Not the audit log. Scheduled sweeps in this codebase do not audit (§8.22.5
 * wants identifiers and references, and a partition top-up has no subject), and
 * an alert written only into `audit_events` would be an alert about the table it
 * is written to. The one exception is {@see AuditRetention}'s checkpoint, which
 * is not an alert: it is the record that lets `docup:audit:verify` tell a
 * retired prefix from deleted history.
 *
 * ## 🛑 The maintenance principal's job (§8.22.1)
 *
 * Every statement here that changes a table runs as {@see MaintenancePrincipal},
 * and compose gives that account's credentials to the scheduler alone. The job
 * does both halves of partition management in order, extend and then trim:
 * first the horizon, then §20.3's audit retention, which retires audit
 * partitions and anchors past 400 days by default. The retention registry
 * delegates that half here, so nothing else does it.
 */
final class PartitionsCommand extends Command
{
    protected $signature = 'docup:partitions:maintain
        {--rebuild : Reorganise an occupied catch-all. It BLOCKS WRITES on a hot table: maintenance window only (§10.9)}
        {--dry-run : Report what it would do and change nothing}
        {--json : Machine-readable output}';

    protected $description = 'Keep the partition horizon ahead of now, retire the audit log past retention, and alert when either cannot';

    /**
     * Keep the partition horizon ahead of now, retire the audit log past retention, and alert when
     * either cannot (§10.9, §8.22.1, §20.3).
     */
    public function handle(Partitions $partitions, MaintenanceWindow $maintenance, AuditRetention $auditRetention): int
    {
        /*
         * 🛑 The maintenance window is read, not assumed.
         *
         * §10.9 puts the write-blocking repair "in the maintenance window". An
         * operator who has run `docup:maintenance` has declared the window, so the
         * scheduled run may take the expensive repair while it is open. Outside it
         * the repair is deferred and reported, never taken quietly, as
         * `docup:search-retention` reports the same class of work and waits to be
         * asked.
         *
         * 🛑 The declared window counts as well as maintenance mode. Only the
         * mode was asked, so a repair waiting for DOCUP_MAINTENANCE_WINDOW was
         * deferred every night for ever (RM-804, B31-6). The schedule also
         * runs this at the window's own start.
         */
        $window = $maintenance->open();
        $permitted = $window || $this->option('rebuild') === true;
        $dryRun = $this->option('dry-run') === true;

        $results = [];

        foreach (PartitionedTable::all() as $table) {
            $results[] = $partitions->maintain($table, $permitted, $dryRun);
        }

        /*
         * Trim after extending, never instead of it: a night on which the
         * extension fails still runs retention, because the two touch opposite
         * ends of the layout and an expired partition is no safer for being
         * kept. A retention failure is an alert like any other, and nothing
         * was dropped, because the checkpoint goes first.
         */
        try {
            $retained = $auditRetention->run($dryRun);
            $retentionAlert = null;
        } catch (\Throwable $thrown) {
            $retained = null;
            $retentionAlert = 'audit retention did not run: '.$thrown->getMessage();
        }

        $alerts = array_values(array_filter(
            $results,
            static fn (array $result): bool => $result['alert'] !== null,
        ));

        if ($retentionAlert !== null) {
            $alerts[] = ['table' => 'audit_events', 'alert' => $retentionAlert, 'note' => 'audit retention failed'];
        }

        foreach ($alerts as $alert) {
            /*
             * 🛑 `error`, not `warning`, for every one of them. Each alert this
             * command raises is a latent write failure on a hot table, and the
             * only difference between them is how many months of warning the
             * operator has left.
             */
            Log::error('Partition maintenance needs an operator: '.$alert['alert'], [
                'table' => $alert['table'],
                'outcome' => $alert['note'],
                'maintenance_window_open' => $window,
            ]);
        }

        if ($this->option('json') === true) {
            $this->line((string) json_encode([
                'dry_run' => $dryRun,
                'maintenance_window_open' => $window,
                'rebuild_permitted' => $permitted,
                'tables' => $results,
                'audit_retention' => $retained,
                'alerts' => count($alerts),
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

            return $alerts === [] ? self::SUCCESS : self::FAILURE;
        }

        foreach ($results as $result) {
            $this->line(sprintf('  %-18s %s', $result['table'], $result['note']));

            if ($result['statement'] !== null && ($dryRun || $this->output->isVerbose())) {
                $this->line('                     '.$result['statement']);
            }
        }

        if ($retained !== null) {
            $this->line(sprintf('  %-18s %s', 'audit retention', $retained['note']));
        }

        foreach ($alerts as $alert) {
            $this->components->error($alert['table'].': '.$alert['alert']);
        }

        if ($alerts !== []) {
            return self::FAILURE;
        }

        if ($window && ! $dryRun) {
            $this->line('  maintenance window open, so a write-blocking repair was permitted');
        }

        return self::SUCCESS;
    }
}
