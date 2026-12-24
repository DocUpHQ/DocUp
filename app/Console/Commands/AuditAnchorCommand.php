<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Commands;

use App\Audit\AnchorDigest;
use App\Audit\Audit;
use App\Support\Uuid;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * `docup:audit:anchor` — write the daily signed anchors (§8.22.1).
 *
 * 🛑 **Why anchors exist at all**, because a hash chain alone looks sufficient
 * until you name the attacker.
 *
 * A chain detects edits by anyone who *cannot* recompute it. But an attacker
 * with database write access and the audit key can rewrite history and
 * recompute every hash from the edit forward, and the result verifies perfectly
 * — the chain is internally consistent, just not the one that was written. A
 * signed anchor defeats that: it fixes the head hash for a given day, and
 * forging a matching anchor needs `k_audit` at the time of the forgery. Export
 * the anchors off-box, or send them to the §8.22.1 external sink, and the
 * window for undetectable rewriting closes at one day.
 *
 * Anchors are immutable: the §8.22.1 guards refuse `UPDATE` on `audit_anchors`
 * outright. So this command skips a day it has already anchored rather than
 * recomputing — if a day's anchor is wrong, that is a finding to investigate,
 * not a row to correct.
 */
final class AuditAnchorCommand extends Command
{
    /** How far back a catch-up reaches: the audit log's 400-day retention (§20.3). */
    private const int CATCH_UP_DAYS = 400;

    protected $signature = 'docup:audit:anchor
        {--date= : The day to anchor (YYYY-MM-DD, UTC). Defaults to every finished day since the last anchor.}
        {--json : Machine-readable output}';

    protected $description = 'Write daily signed anchors over the audit chains';

    /** Write daily signed anchors over the audit chains (§8.22.1). */
    public function handle(AnchorDigest $digest): int
    {
        if (! Audit::hasKey()) {
            $this->components->error('No audit key configured. Set DOCUP_AUDIT_KEY (§8.22.1).');

            return self::FAILURE;
        }

        $dates = $this->resolveDates();

        if ($dates === null) {
            return self::FAILURE;
        }

        $key = Audit::key();
        $written = [];
        $skipped = [];

        foreach ($dates as $date) {
            $this->anchorDay($date, $key, $written, $skipped);
        }

        $date = $dates[array_key_last($dates)];

        /*
         * 🛑 Appended to the independent digest by this same run, never by a
         * second command: the anchor's whole value against an attacker who
         * holds the database and the key is a copy where they are not looking,
         * and a step an operator can forget is a window. {@see AnchorDigest}.
         *
         * After every chain is anchored, not inside the loop (RM-518). A
         * digest that cannot be written used to throw after the first chain's
         * insert and leave every other chain unanchored, night after night.
         * The database anchors stand on their own against anyone without the
         * key, so they are made first; then the file is brought up to date,
         * including anything an earlier failure left out; then a failure
         * fails the run.
         *
         * Still after the inserts, never before: a digest line for an anchor
         * that does not exist reads as a deleted anchor, which is the alarm
         * the file exists to raise.
         */
        $digestError = null;
        $backfilled = 0;

        try {
            $caughtUp = $digest->catchUp(array_column($written, 'reference'));
            $backfilled = $caughtUp['backfilled'];

            foreach ($written as $index => $entry) {
                $written[$index]['digested'] = in_array($entry['reference'], $caughtUp['written'], true);
            }
        } catch (\RuntimeException|\JsonException|\ErrorException $failed) {
            $digestError = $failed->getMessage();
        }

        return $this->report($digest, $dates[0], $date, $written, $skipped, $backfilled, $digestError);
    }

    /**
     * Anchor every chain for one finished day.
     *
     * @param  list<array{chain: string, reference: string, head_sequence: int, event_count: int, digested: bool}>  $written
     * @param  list<array{chain: string, reason: string}>  $skipped
     */
    private function anchorDay(Carbon $date, string $key, array &$written, array &$skipped): void
    {
        // Anchored by its last instant, not its first: an anchor for a day must
        // cover every event in that day.
        $upTo = $date->copy()->addDay()->format('Y-m-d H:i:s.v');

        foreach ($this->chains() as $chainKey) {
            /** @var object{hash: string, sequence: int|string}|null $head */
            $head = DB::selectOne(
                'SELECT `hash`, `sequence`
                   FROM `audit_events`
                  WHERE `chain_key` = ? AND `occurred_at` < ?
                  ORDER BY `sequence` DESC
                  LIMIT 1',
                [$chainKey, $upTo],
            );

            // A chain with no events by the end of that day has nothing to
            // anchor. Recorded as skipped rather than treated as an error: a
            // tenant created yesterday legitimately has no history the day
            // before.
            if ($head === null) {
                $skipped[] = ['chain' => $this->label($chainKey), 'reason' => 'no events by that date'];

                continue;
            }

            $existing = DB::selectOne(
                'SELECT 1 AS present FROM `audit_anchors` WHERE `chain_key` = ? AND `anchored_on` = ?',
                [$chainKey, $date->format('Y-m-d')],
            );

            if ($existing !== null) {
                $skipped[] = ['chain' => $this->label($chainKey), 'reason' => 'already anchored'];

                continue;
            }

            /** @var object{n: int|string} $count */
            $count = DB::selectOne(
                'SELECT COUNT(*) AS n FROM `audit_events` WHERE `chain_key` = ? AND `sequence` <= ?',
                [$chainKey, $head->sequence],
            );

            $signature = Audit::anchorSignature($head->hash, $chainKey, $date->format('Y-m-d'), $key);

            DB::insert(
                'INSERT INTO `audit_anchors`
                    (`id`, `chain_key`, `anchored_on`, `head_hash`, `head_sequence`, `event_count`,
                     `signature`, `created_at`, `updated_at`)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [
                    Uuid::v7(),
                    $chainKey,
                    $date->format('Y-m-d'),
                    $head->hash,
                    (int) $head->sequence,
                    (int) $count->n,
                    $signature,
                    now(),
                    now(),
                ],
            );

            $written[] = [
                'chain' => $this->label($chainKey),
                'reference' => bin2hex($chainKey).':'.$date->format('Y-m-d'),
                'head_sequence' => (int) $head->sequence,
                'event_count' => (int) $count->n,
                'digested' => false,
            ];
        }
    }

    /**
     * The days to anchor, oldest first.
     *
     * 🛑 Without `--date`, every finished day since the oldest of the chains'
     * newest anchors, up to yesterday. It anchored yesterday only, so a
     * scheduler down for a week left six days unanchored for good, and the
     * window in which history could be rewritten unnoticed grew to the
     * outage (RM-801, B25-11). A day a chain already has is skipped.
     *
     * @return non-empty-list<Carbon>|null null when `--date` is refused
     */
    private function resolveDates(): ?array
    {
        $given = $this->option('date');

        if (is_string($given) && $given !== '') {
            $date = $this->resolveDate($given);

            return $date === null ? null : [$date];
        }

        $yesterday = now('UTC')->subDay()->startOfDay();

        /** @var object{oldest: string|null}|null $row */
        /*
         * Over the chains that still have events. A purged organisation's
         * chain keeps its anchors and gets no new ones, and counting it would
         * start every run at its last day.
         */
        $row = DB::selectOne(
            'SELECT MIN(`newest`) AS `oldest`
               FROM (SELECT MAX(`anchored_on`) AS `newest` FROM `audit_anchors`
                      WHERE `chain_key` IN (SELECT DISTINCT `chain_key` FROM `audit_events`)
                      GROUP BY `chain_key`) AS `heads`'
        );

        $oldest = $row?->oldest;

        if (! is_string($oldest) || $oldest === '') {
            return [$yesterday];
        }

        $day = Carbon::createFromFormat('Y-m-d', substr($oldest, 0, 10), new \DateTimeZone('UTC'));
        $day = $day instanceof Carbon ? $day->startOfDay()->addDay() : $yesterday;

        // Bounded by the audit log's own retention: an older day has no events to anchor.
        $floor = $yesterday->copy()->subDays(self::CATCH_UP_DAYS);

        if ($day->lessThan($floor)) {
            $day = $floor;
        }

        $dates = [];

        for (; $day->lessThanOrEqualTo($yesterday); $day = $day->copy()->addDay()) {
            $dates[] = $day->copy();
        }

        return $dates === [] ? [$yesterday] : $dates;
    }

    /**
     * The one day `--date` names.
     *
     * Never today: an anchor is a statement about a finished day, and one
     * written at noon would pin a head that the afternoon's events move past.
     * `audit:verify` would then report the anchor as describing a stale head
     * — a false alarm manufactured by the anchoring job itself.
     */
    private function resolveDate(string $given): ?Carbon
    {

        try {
            /*
             * 🛑 A `DateTimeZone`, not the string `'UTC'`.
             *
             * Carbon coerces a string at runtime, so both forms work — but on
             * **PHP 8.5** the inherited `DateTime::createFromFormat` signature
             * types the parameter `DateTimeZone|null`, and Larastan level 8
             * refuses the string. It does not on 8.4, which is what CI runs,
             * so this was invisible to the gate while being wrong on the newest
             * PHP the project supports (§11's floor is 8.4.1 and the image
             * ships 8.5.11). An explicit object is correct on every version and
             * depends on no library's coercion.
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
            $this->components->error("[{$given}] is not a date in YYYY-MM-DD form.");

            return null;
        }

        $date = $date->startOfDay();

        if ($date->greaterThanOrEqualTo(now('UTC')->startOfDay())) {
            $this->components->error(
                'Refusing to anchor today or a future date: an anchor pins the head of a '
                .'FINISHED day, and one written mid-day would be overtaken by later events.'
            );

            return null;
        }

        return $date;
    }

    /** @return list<string> */
    private function chains(): array
    {
        /** @var list<object{chain_key: string}> $rows */
        $rows = DB::select('SELECT DISTINCT `chain_key` FROM `audit_events` ORDER BY `chain_key`');

        return array_map(static fn (object $row): string => (string) $row->chain_key, $rows);
    }

    private function label(string $chainKey): string
    {
        return $chainKey === str_repeat("\x00", 16) ? 'installation' : bin2hex($chainKey);
    }

    /**
     * @param  list<array{chain: string, reference: string, head_sequence: int, event_count: int, digested: bool}>  $written
     * @param  list<array{chain: string, reason: string}>  $skipped
     * @param  int  $backfilled  earlier anchors this run wrote to the digest late
     * @param  string|null  $digestError  why the digest could not be brought up to date
     */
    private function report(AnchorDigest $digest, Carbon $from, Carbon $date, array $written, array $skipped, int $backfilled, ?string $digestError): int
    {
        if ($this->option('json')) {
            $this->line((string) json_encode([
                'anchored_from' => $from->format('Y-m-d'),
                'anchored_on' => $date->format('Y-m-d'),
                'written' => $written,
                'skipped' => $skipped,
                'digest' => $digest->path(),
                'backfilled' => $backfilled,
                'digest_error' => $digestError,
            ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

            return $digestError === null ? self::SUCCESS : self::FAILURE;
        }

        $this->newLine();
        $this->line('  <options=bold>Anchors for '.($from->equalTo($date) ? '' : $from->format('Y-m-d').' to ').$date->format('Y-m-d').'</>');
        $this->newLine();

        foreach ($written as $entry) {
            $this->line(sprintf(
                '  <fg=green>made</>  %s — head sequence %d, %d event%s',
                $entry['chain'],
                $entry['head_sequence'],
                $entry['event_count'],
                $entry['event_count'] === 1 ? '' : 's',
            ));
        }

        foreach ($skipped as $entry) {
            $this->line(sprintf('  <fg=gray>skip</>  %s — %s', $entry['chain'], $entry['reason']));
        }

        if ($written === [] && $skipped === []) {
            $this->line('  <fg=gray>none</>  no chains exist yet');
        }

        $this->newLine();

        /*
         * 🛑 The absence of a digest is REPORTED, every run.
         *
         * An installation with no digest is not broken; it is unprotected
         * against one specific attacker — somebody holding both database
         * credentials and `k_audit`, for whom an in-database anchor is
         * something they can recompute. Saying so on every anchor run is the
         * only way an operator who has never read §8.22.1 finds out, and it is
         * cheap: one line a day.
         */
        if ($digest->isConfigured()) {
            $this->line('  <fg=gray>digest</> '.(string) $digest->path());
            $this->line('  <fg=gray>       </> Copy it off-box. It is only as independent as its storage.');
        } else {
            $this->line('  <fg=yellow>🛑 No independent digest.</> These anchors live only in the database,');
            $this->line('     so anyone holding database credentials AND the audit key can rewrite the chain');
            $this->line('     and recompute them. Set DOCUP_AUDIT_ANCHOR_DIGEST (§8.22.1).');
        }

        $this->newLine();

        if ($backfilled > 0) {
            $this->line('  <fg=yellow>late</>   '.$backfilled.' earlier anchor'.($backfilled === 1 ? '' : 's')
                .' written to the digest now, marked backfilled.');
        }

        if ($digestError !== null) {
            $this->components->error('Every chain is anchored in the database, and the digest could not be '
                .'written: '.$digestError.'. The next run writes what it is missing.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
