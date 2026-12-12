<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Doctor\Checks;

use App\Audit\Audit;
use App\Console\Doctor\DoctorCheck;
use App\Console\Doctor\DoctorReport;
use App\Operations\PartitionedTable;
use App\Operations\Partitions;
use App\Retention\Retention;

/**
 * 🛑 §10.9 pairs the `MAXVALUE` catch-all partition with alerting, and this
 * is the on-demand half of that alerting.
 *
 * The catch-all exists so that a lapse in partition maintenance degrades
 * instead of failing: without it, an insert past the last boundary is
 * rejected, and because §8.22.4 commits the audit row in the same
 * transaction as the mutation, the whole dashboard would stop accepting
 * writes. With it, rows pile into one fat partition and nothing appears
 * wrong — which is precisely why it has to be reported. A silent safety net
 * is a safety net nobody notices has been load-bearing for a year.
 *
 * 🛑 Reads {@see Partitions::survey()} rather than querying
 * `information_schema` itself, which it used to. Two readers of one layout
 * disagreeing is the drift {@see PartitionedTable} exists to prevent: a
 * check that expects a longer horizon than the job maintains reports a
 * problem that has just been fixed, every night, until somebody stops
 * reading the output.
 *
 * Was `checkAuditPartitions` and covered `audit_events` only. Corrected in
 * place, Phase 36: `access_decisions` is partitioned by DAY and is the
 * delivery plane’s hottest table, so it is the one whose horizon runs out
 * first and the one that was unchecked.
 */
final class PartitionsCheck implements DoctorCheck
{
    public function run(DoctorReport $report): void
    {
        $partitions = app()->make(Partitions::class);

        foreach (PartitionedTable::all() as $table) {
            $survey = $partitions->survey($table);
            $name = ucfirst(str_replace('_', ' ', $table->table())).' partitions';

            if (! $survey['partitioned']) {
                $report->fail(
                    $name,
                    $table->table().' is not partitioned; retention by DROP PARTITION is impossible',
                    'SPEC 10.9',
                );

                continue;
            }

            if (! $survey['catch_all']) {
                /*
                 * 🛑 A failure, not a warning, and the only condition in this
                 * check that is one. Everything else here is a countdown; this
                 * is the state in which an insert past the last boundary FAILS
                 * rather than degrading.
                 */
                $report->fail(
                    $name,
                    sprintf(
                        'no %s catch-all partition: an insert past %s fails outright — %s',
                        PartitionedTable::CATCH_ALL,
                        $survey['covered_to'] ?? 'the last boundary',
                        $table->why(),
                    ),
                    'SPEC 10.9',
                );

                continue;
            }

            if ($survey['gaps'] !== []) {
                $report->warn(
                    $name,
                    sprintf(
                        '%d partition(s) missing below coverage (%s); these need hand-written DDL',
                        count($survey['gaps']),
                        implode(', ', $survey['gaps']),
                    ),
                    'SPEC 10.9',
                );

                continue;
            }

            if ($survey['catch_all_occupied']) {
                /*
                 * 🛑 Reported before the horizon, because it is the worse
                 * state and it outlives the fix: topping the horizon up now
                 * leaves these rows where they are, in a partition retention
                 * cannot drop.
                 */
                $report->warn(
                    $name,
                    sprintf(
                        'rows have landed in %s, so some are outside every dated partition and retention cannot drop them',
                        PartitionedTable::CATCH_ALL,
                    ),
                    'SPEC 10.9',
                );

                continue;
            }

            if ($survey['missing'] !== []) {
                $report->warn(
                    $name,
                    sprintf(
                        'no partition covers beyond %s; %d short of the %d-%s horizon, and rows will fall into %s',
                        $survey['covered_to'] ?? 'the last boundary',
                        count($survey['missing']),
                        $table->horizon(),
                        $table->monthly() ? 'month' : 'day',
                        PartitionedTable::CATCH_ALL,
                    ),
                    'SPEC 10.9',
                );

                continue;
            }

            $report->pass(
                $name,
                sprintf(
                    '%d partitions, covered to %s, catch-all empty',
                    count($survey['partitions']),
                    $survey['covered_to'] ?? 'unknown',
                ),
                'SPEC 10.9',
            );
        }
    }
}
