<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Audit;

use App\Audit\Exceptions\AuditKeyMissing;
use App\Audit\Exceptions\ChainLockUnavailable;
use App\Operations\MaintenancePrincipal;
use App\Operations\PartitionedTable;
use App\Operations\Partitions;
use App\Retention\Retention;
use App\Retention\RetentionClass;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * 🛑 §20.3's audit-log retention, as §8.22.1's maintenance principal
 * (D2-03).
 *
 * > §20.3: `audit_events` — 400 days by default, never below 365.
 * > `audit_anchors` — "same as events … Anchors outlive nothing they anchor".
 *
 * Without this class the retention registry would delegate both classes to a
 * principal that implements nothing, and the log would grow without bound while
 * `retention:report` printed a 400-day figure.
 *
 * ## 🛑 A purge is recorded in the chain before it happens
 *
 * Dropping the oldest partition removes a prefix of every chain that had
 * rows in it. `docup:audit:verify` cannot tell a legitimately purged prefix
 * from deleted history unless something says which was which, and the only
 * record an attacker cannot forge is a chained, HMAC'd event. So before
 * anything is dropped, each affected chain gets an `audit.retention.purged`
 * checkpoint naming the last sequence it will lose and that event's hash.
 * The verifier then accepts a missing prefix only where a checkpoint in the
 * retained chain names exactly the sequence and hash the first survivor links
 * back to. Without one, the gap is reported as deleted history.
 *
 * The checkpoint is written first because the two failures are not alike. A
 * checkpoint whose drop then fails describes a purge that has not happened,
 * and the verifier never consults it while the prefix is still present. A
 * drop with no checkpoint would leave a permanent, unexplainable gap.
 *
 * It also records the anchor cutoff it applied (`anchors_before`). The
 * independent digest (§8.22.1) is append-only and keeps every
 * anchor ever made, so after anchor retention the verifier needs the same
 * kind of chained record to tell a retired anchor from a deleted one.
 *
 * ## Who does what
 *
 * - Reads of `audit_events` and `audit_anchors` and the checkpoint `INSERT`
 *   run as the application. Those are the only rights §8.22.1 leaves it.
 * - `DROP PARTITION` and the anchor `DELETE` run as
 *   {@see MaintenancePrincipal}. The anchors' delete trigger admits that
 *   account and no other.
 */
final readonly class AuditRetention
{
    /** The checkpoint event's action, which the verifier looks for. */
    public const string CHECKPOINT = 'audit.retention.purged';

    /**
     * @param  Retention  $retention  the retention figure in force for each class (§20.3)
     * @param  Partitions  $partitions  adds the partitions a table will need (§10.9)
     */
    public function __construct(
        private Retention $retention,
        private Partitions $partitions,
    ) {}

    /**
     * Retire every audit partition and anchor wholly past the window.
     *
     * @return array{
     *     days: int,
     *     cutoff: string,
     *     partitions: list<string>,
     *     chains: int,
     *     anchors: int,
     *     dry_run: bool,
     *     note: string,
     * }
     *
     * @throws AuditKeyMissing when there is something to purge and no key to
     *                         record the checkpoint with, so nothing is dropped
     * @throws ChainLockUnavailable when a chain is busy; nothing is dropped
     * @throws QueryException when MySQL refuses a drop or
     *                        the anchor delete
     */
    public function run(bool $dryRun = false, ?CarbonImmutable $at = null): array
    {
        $now = $at ?? CarbonImmutable::now('UTC');
        $days = $this->retention->days(RetentionClass::AuditEvents);
        $cutoff = $now->subDays($days)->toDateString();

        $doomed = $this->partitions->expired(PartitionedTable::AuditEvents, $cutoff);
        $through = $this->lastPurgedEvents($doomed);

        /** @var list<object{chain_key: string}> $anchorChains */
        $anchorChains = DB::select(
            'SELECT DISTINCT `chain_key` FROM `audit_anchors` WHERE `anchored_on` < ?',
            [$cutoff],
        );

        /** @var int $anchors */
        $anchors = DB::table('audit_anchors')->where('anchored_on', '<', $cutoff)->count();

        $chains = array_keys($through);

        foreach ($anchorChains as $row) {
            if (! in_array($row->chain_key, $chains, true)) {
                $chains[] = $row->chain_key;
            }
        }

        $summary = [
            'days' => $days,
            'cutoff' => $cutoff,
            'partitions' => $doomed,
            'chains' => count($chains),
            'anchors' => $anchors,
            'dry_run' => $dryRun,
            'note' => $doomed === [] && $anchors === 0
                ? 'nothing is wholly past '.$days.' days'
                : sprintf(
                    '%s %d partition(s) and %d anchor(s) older than %s (%d days), across %d chain(s)',
                    $dryRun ? 'would retire' : 'retired',
                    count($doomed),
                    $anchors,
                    $cutoff,
                    $days,
                    count($chains),
                ),
        ];

        /*
         * Nothing to retire means no maintenance connection is opened at all,
         * so a dry run, or a night with nothing expired, works in a process
         * that holds no maintenance credentials.
         */
        if ($dryRun || ($doomed === [] && $anchors === 0)) {
            return $summary;
        }

        foreach ($chains as $chainKey) {
            $this->checkpoint($chainKey, $through[$chainKey] ?? null, $doomed, $cutoff, $days);
        }

        // An expired partition that held no row costs no chain anything, so it
        // needs no checkpoint and is dropped all the same.
        $this->partitions->drop(PartitionedTable::AuditEvents, $doomed);

        if ($anchors > 0) {
            MaintenancePrincipal::connection()
                ->table('audit_anchors')
                ->where('anchored_on', '<', $cutoff)
                ->delete();
        }

        return $summary;
    }

    /**
     * Each chain's last event inside the partitions about to go.
     *
     * Sequences rise with time within a chain, so the highest sequence in the
     * expired partitions is the last one the chain loses, and everything below
     * it goes with it.
     *
     * @param  list<string>  $partitions  already checked by {@see Partitions::expired()}
     * @return array<string, array{sequence: int, hash: string}> keyed by raw chain key
     */
    private function lastPurgedEvents(array $partitions): array
    {
        if ($partitions === []) {
            return [];
        }

        $list = implode(', ', array_map(static fn (string $name): string => '`'.$name.'`', $partitions));

        /** @var list<object{chain_key: string, sequence: int|string}> $rows */
        $rows = DB::select(
            'SELECT `chain_key`, MAX(`sequence`) AS `sequence`
               FROM `audit_events` PARTITION ('.$list.')
              GROUP BY `chain_key`',
        );

        $through = [];

        foreach ($rows as $row) {
            /** @var object{hash: string}|null $event */
            // Where two events share that place, the one the next event links to.
            $event = DB::selectOne(
                'SELECT `e`.`hash` FROM `audit_events` AS `e`
                  WHERE `e`.`chain_key` = ? AND `e`.`sequence` = ?
                  ORDER BY EXISTS (SELECT 1 FROM `audit_events` AS `n`
                                    WHERE `n`.`chain_key` = `e`.`chain_key`
                                      AND `n`.`sequence` = `e`.`sequence` + 1
                                      AND `n`.`prev_hash` = `e`.`hash`) DESC
                  LIMIT 1',
                [$row->chain_key, $row->sequence],
            );

            if ($event !== null) {
                $through[$row->chain_key] = ['sequence' => (int) $row->sequence, 'hash' => $event->hash];
            }
        }

        return $through;
    }

    /**
     * Append the checkpoint to one chain.
     *
     * 🛑 The checkpoint names the chain's floor AFTER this purge. That is the
     * last sequence this run removes, or, for a chain losing only anchors, the
     * floor an earlier purge left. So the most recent checkpoint always
     * describes the chain as it now stands. §8.22.5: identifiers, sequence
     * numbers and hashes only, nothing erasure would have to reach.
     *
     * @param  array{sequence: int, hash: string}|null  $through
     * @param  list<string>  $partitions
     *
     * @throws AuditKeyMissing
     * @throws ChainLockUnavailable
     */
    private function checkpoint(string $chainKey, ?array $through, array $partitions, string $cutoff, int $days): void
    {
        if ($through === null) {
            /** @var object{sequence: int|string, prev_hash: string|null}|null $floor */
            $floor = DB::selectOne(
                'SELECT `sequence`, `prev_hash` FROM `audit_events` WHERE `chain_key` = ? ORDER BY `sequence` ASC LIMIT 1',
                [$chainKey],
            );

            $through = $floor !== null && (int) $floor->sequence > 1 && $floor->prev_hash !== null
                ? ['sequence' => (int) $floor->sequence - 1, 'hash' => $floor->prev_hash]
                : null;
        }

        Audit::record(
            self::CHECKPOINT,
            ActorType::System,
            organisationId: $chainKey === str_repeat("\x00", 16) ? null : $chainKey,
            reasonCode: 'retention',
            payload: [
                'through_sequence' => $through['sequence'] ?? 0,
                'through_hash' => $through === null ? null : bin2hex($through['hash']),
                'anchors_before' => $cutoff,
                'partitions' => $partitions,
                'retention_days' => $days,
            ],
        );
    }
}
