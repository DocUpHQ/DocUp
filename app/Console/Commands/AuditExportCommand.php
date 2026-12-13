<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Commands;

use App\Audit\Audit;
use App\Audit\AuditExporter;
use App\Operations\OperatorAudit;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * `docup:audit:export` — NDJSON export of the audit log (§8.22.1).
 *
 * 🛑 **The export is designed to be verifiable away from this installation**,
 * which is the whole point of having one. An export that could not be checked
 * independently would just be a copy, and a copy of a log proves nothing about
 * the log.
 *
 * So every line carries the fields the hash covers, plus `prev_hash` and
 * `hash`, and the anchors ship alongside by default. Given those and
 * `k_audit`, a third party can recompute each hash, walk the links, and check
 * each day's signature without touching this database.
 *
 * NDJSON rather than a JSON array: a 400-day log does not fit in a parser's
 * memory as one document, and a truncated array is invalid JSON whereas a
 * truncated NDJSON file is a valid prefix of itself.
 *
 * 🛑 §8.13.2 holds `installation.audit.export` apart from
 * `installation_owner` as a separation of duty. This command has no
 * capability check because it has no authenticated actor — running it requires
 * shell access to the application container, which is a strictly higher bar.
 * The capability governs the dashboard download, which writes through the
 * same {@see AuditExporter} (RM-131).
 */
final class AuditExportCommand extends Command
{
    protected $signature = 'docup:audit:export
        {--organisation= : Export one organisation\'s chain only, by UUID}
        {--from= : Only events on or after this date (YYYY-MM-DD, UTC)}
        {--to= : Only events before this date (YYYY-MM-DD, UTC)}
        {--output= : Write to this file instead of stdout}
        {--no-anchors : Omit the anchor records}';

    protected $description = 'Export the audit log as NDJSON (SPEC 8.22.1)';

    /** Export the audit log as NDJSON (§8.22.1). */
    public function handle(AuditExporter $exporter): int
    {
        $from = $this->date('from');
        $to = $this->date('to');

        if ($from === false || $to === false) {
            return self::FAILURE;
        }

        $output = $this->option('output');
        $handle = is_string($output) && $output !== ''
            ? @fopen($output, 'wb')
            : fopen('php://stdout', 'wb');

        if ($handle === false) {
            $this->components->error('Could not open the output for writing.');

            return self::FAILURE;
        }

        $organisation = $this->option('organisation');

        // §8.22.4: recorded before the first event is written, as the
        // dashboard's download records it before its stream starts.
        OperatorAudit::record('audit.exported', 'audit_log', [
            'from' => $from?->format('Y-m-d') ?? 'start',
            'to' => $to?->format('Y-m-d') ?? 'now',
            'organisation' => is_string($organisation) && $organisation !== '' ? $organisation : null,
        ]);

        try {
            ['events' => $events, 'anchors' => $anchors] = $exporter->export(
                $handle,
                $from,
                $to,
                is_string($organisation) && $organisation !== '' ? $organisation : null,
                anchors: $this->option('no-anchors') !== true,
            );
        } finally {
            if (is_string($output) && $output !== '') {
                fclose($handle);
            }
        }

        // 🛑 To stderr, never stdout: stdout is the NDJSON stream, and a
        // friendly summary written into it would corrupt every consumer that
        // pipes this command. The one place a progress message can do real
        // damage.
        if (is_string($output) && $output !== '') {
            $this->components->info("Exported {$events} events and {$anchors} anchors to {$output}");
        } else {
            fwrite(STDERR, "Exported {$events} events and {$anchors} anchors\n");
        }

        return self::SUCCESS;
    }

    /**
     * @return Carbon|null|false false when the option was given but unparseable
     */
    private function date(string $option): Carbon|null|false
    {
        $given = $this->option($option);

        if (! is_string($given) || $given === '') {
            return null;
        }

        try {
            /*
             * 🛑 A `DateTimeZone`, not the string `'UTC'` — see the identical
             * note in {@see AuditAnchorCommand}: the string is refused by
             * level 8 on PHP 8.5 and accepted on 8.4, which is what CI runs.
             */
            $date = Carbon::createFromFormat('Y-m-d', $given, new \DateTimeZone('UTC'));
        } catch (\Throwable) {
            $date = null;
        }

        // Both null and false are reachable: Carbon::createFromFormat() returns
        // false on a parse failure and is typed as nullable besides, so testing
        // only one of them leaves the other to blow up later as a method call
        // on null.
        if (! $date instanceof Carbon) {
            $this->components->error("--{$option}=[{$given}] is not a date in YYYY-MM-DD form.");

            return false;
        }

        return $date->startOfDay();
    }
}
