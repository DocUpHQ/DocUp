<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Commands;

use App\Analytics\AnalyticsRetention;
use App\Console\Concerns\KeepsJsonOutputClean;
use Illuminate\Console\Command;

/**
 * `docup:analytics-retention` — §8.17.4's purge and §8.17.3's salt destruction.
 *
 * ## 🛑 Why the salt destruction is not a separate command
 *
 * It would be tidier and it would be wrong. The two are one obligation read
 * from two angles: purging rollups removes data past its retention, and
 * destroying the salt removes the ability to re-link the rollups that remain.
 * An installation where the purge is scheduled and the rotation is not — which
 * is the state two commands eventually produce — keeps 90 days of rollups that
 * can all be re-linked to each other, which is the one outcome §8.17.3's
 * "destroyed, not archived" exists to prevent.
 *
 * So one command, one schedule entry, and the output names both so that an
 * operator reading a cron log can see the salt was destroyed.
 *
 * ## 🛑 It reports, rather than running silently
 *
 * The same argument `docup:purge` makes: "a purge job that runs silently is one
 * nobody notices has stopped". A nightly line in a log is how an operator finds
 * out that retention stopped three weeks ago, and it is the only way they will.
 */
final class AnalyticsRetentionCommand extends Command
{
    use KeepsJsonOutputClean;

    protected $signature = 'docup:analytics-retention
        {--json : Machine-readable output}';

    protected $description = 'Purge expired analytics rollups and destroy rotated visitor salts';

    /** Purge expired analytics rollups and destroy rotated visitor salts (§8.17.3, §8.17.4). */
    public function handle(AnalyticsRetention $retention): int
    {
        $result = $retention->run();

        if ($this->option('json') === true) {
            $this->line((string) json_encode($result, JSON_THROW_ON_ERROR));

            /*
             * 🛑 The SAME exit status the human path returns below, and this
             * branch previously returned SUCCESS unconditionally.
             *
             * `--json` is the mode a monitoring system uses, so it is the one
             * where a swallowed failure does the damage: the run hit its batch
             * ceiling with rows still past their retention, the JSON said so
             * in `incomplete`, and the exit code said everything was fine.
             * Anything alerting on exit status - which is most things - would
             * have stayed quiet while personal data accumulated past the date
             * the operator published.
             */
            return $result['incomplete'] === [] ? self::SUCCESS : self::FAILURE;
        }

        $this->line(sprintf(
            '  retention %d days%s, UTC day boundary',
            $result['retention_days'],
            $result['clamped'] ? ' (CLAMPED — see below)' : '',
        ));

        /*
         * 🛑 Named explicitly, and named even when it is zero. "0 salts
         * destroyed" on the first night of an installation is correct; the same
         * line every night for a week is an operator's signal that the rotation
         * is not reaching anything, which they cannot notice if the line is
         * omitted when the number is zero.
         */
        $this->line(sprintf(
            '  %d rotated visitor salt(s) DESTROYED, not archived',
            $result['salts_destroyed'],
        ));

        foreach ($result['purged'] as $table => $rows) {
            $this->line(sprintf('  %-16s %d row(s) purged', $table, $rows));
        }

        if ($result['clamped']) {
            /*
             * §20.3's ceiling is 25 months and §8.17.2 names "collected-data
             * retention ≤25 months" as a condition of the audience-measurement
             * profile this product documents. An operator who set more than
             * that is told here, because the number they believe is in force is
             * the number they will put in a privacy notice.
             */
            $this->warnAside(sprintf(
                'DOCUP_ANALYTICS_RETENTION_DAYS is outside its bounds (%d–%d); %d days is in force.',
                AnalyticsRetention::MIN_DAYS,
                AnalyticsRetention::MAX_DAYS,
                $result['retention_days'],
            ));
        }

        if ($result['incomplete'] !== []) {
            /*
             * 🛑 A warning and a non-zero exit, because this is the one outcome
             * that silently leaves personal data past its retention. The run
             * hit its batch ceiling with work left — see
             * {@see AnalyticsRetention::MAX_BATCHES} for why it stops rather
             * than looping — and tonight's run did not finish the job.
             */
            $this->warnAside(sprintf(
                'batch ceiling reached with work remaining: %s. Re-run, or lower the batch backlog.',
                implode(', ', $result['incomplete']),
            ));

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
