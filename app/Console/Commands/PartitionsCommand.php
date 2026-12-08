<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Commands;

use App\Logging\RedactSecrets;
use App\Operations\MaintenanceMode;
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
 * is written to.
 */
final class PartitionsCommand extends Command
{
    protected $signature = 'docup:partitions:maintain
        {--rebuild : Reorganise an occupied catch-all. It BLOCKS WRITES on a hot table: maintenance window only (§10.9)}
        {--dry-run : Report what it would do and change nothing}
        {--json : Machine-readable output}';

    protected $description = 'Keep the partition horizon ahead of now, and alert when it cannot (SPEC 10.9)';

    public function handle(Partitions $partitions, MaintenanceMode $maintenance): int
    {
        /*
         * 🛑 The maintenance window is read, not assumed.
         *
         * §10.9 puts the write-blocking repair "in the maintenance window", and
         * until Phase 36 the application had no way to know when that was —
         * which is why `docup:search-retention` reports the same class of work
         * and waits to be asked. It knows now: an operator who has run
         * `docup:maintenance` has declared the window, so the scheduled run may
         * take the expensive repair while it is open. Outside it the repair is
         * deferred and reported, never taken quietly.
         */
        $window = $maintenance->active();
        $permitted = $window || $this->option('rebuild') === true;
        $dryRun = $this->option('dry-run') === true;

        $results = [];

        foreach (PartitionedTable::all() as $table) {
            $results[] = $partitions->maintain($table, $permitted, $dryRun);
        }

        $alerts = array_values(array_filter(
            $results,
            static fn (array $result): bool => $result['alert'] !== null,
        ));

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
