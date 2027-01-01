<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Artifacts;

use App\Audit\ActorType;
use App\Audit\Audit;
use App\Models\Build;
use App\Models\GcCandidate;
use App\Retention\Retention;
use App\Retention\RetentionClass;
use App\Support\Uuid;
use Illuminate\Support\Carbon;

/**
 * Stored build trees that no build row names (RM-820, §8.8.9, §8.8.10).
 *
 * The garbage collector starts from build rows. A process killed between
 * storing a tree and writing its row leaves `builds/<uuid>/` that nothing
 * finds, no quota counts, and that stays on disk and in every backup. This
 * pass starts from the store instead.
 *
 * 🛑 **Quarantined, never deleted on sight.** An orphan is reported at once.
 * It is moved to `quarantine/<sweep_id>/` only once its newest object is older
 * than a day: an upload writes its files before its row, so a younger tree may
 * be one whose row is a moment away. It is deleted only after
 * `DOCUP_QUARANTINE_GRACE_DAYS`, as the collector's own sweeps are, so an
 * operator who finds a tree they wanted can move it back.
 *
 * 🛑 **The grace is counted from the sweep, not the files.** A local move
 * keeps each file's time, so a tree a year old would be "older than the
 * grace" the moment it arrived. The sweep id is a UUIDv7, whose first 48 bits
 * are the time it was made, and that is when the tree was quarantined.
 *
 * A quarantine prefix any `gc_candidates` row names is the collector's, and
 * is left to {@see GarbageCollector::expire()}, which keeps its own deadlines.
 */
final readonly class OrphanPrefixes
{
    /** How long a tree with no row must have been still before it is moved. */
    public const int AGE_FLOOR_SECONDS = 86_400;

    /**
     * @param  ArtifactStore  $store  the trees, and the quarantine they move to
     * @param  Retention  $retention  how long a quarantined tree waits before it goes
     */
    public function __construct(
        private ArtifactStore $store,
        private Retention $retention,
    ) {}

    /**
     * Find, quarantine and expire orphaned build trees.
     *
     * @param  bool  $dryRun  report, and move and delete nothing
     * @param  Carbon|null  $now  the time to judge ages by; now when null
     * @return array{found: int, quarantined: int, expired: int, sweep: string|null}
     */
    public function collect(bool $dryRun = false, ?Carbon $now = null): array
    {
        $at = ($now ?? Carbon::now())->getTimestamp();
        $sweepId = Uuid::v7();
        $found = 0;
        $quarantined = 0;

        foreach (array_chunk($this->store->buildIds(), 500) as $ids) {
            // Soft-deleted rows included: a build the purge has not reached yet still owns its tree.
            $named = self::keysOf(Build::withoutGlobalScopes()->whereIn('id', $ids)->pluck('id')->all());

            foreach ($ids as $id) {
                if (isset($named[$id])) {
                    continue;
                }

                $prefix = $this->store->prefixFor($id);
                $newest = $this->store->newestUnder($prefix);

                if ($newest === null) {
                    continue;
                }

                $found++;

                if ($newest > $at - self::AGE_FLOOR_SECONDS) {
                    continue;
                }

                $quarantined++;

                if ($dryRun) {
                    continue;
                }

                $bytes = $this->store->sizeOfPrefix($prefix);
                $moved = $this->store->movePrefix($prefix, $this->store->quarantinePrefixFor($sweepId).'/'.$prefix);

                Audit::record(
                    action: 'artifact.orphan_quarantined',
                    actorType: ActorType::System,
                    subjectType: 'build',
                    subjectId: $id,
                    reasonCode: 'no_build_row',
                    payload: ['bytes' => $bytes, 'objects' => $moved, 'sweep' => Uuid::toText($sweepId), 'grace_days' => $this->graceDays()],
                );
            }
        }

        return [
            'found' => $found,
            'quarantined' => $quarantined,
            'expired' => $this->expire($dryRun, $at),
            'sweep' => $quarantined > 0 && ! $dryRun ? Uuid::toText($sweepId) : null,
        ];
    }

    /** Delete this pass's sweeps whose grace has run out, and count them. */
    private function expire(bool $dryRun, int $at): int
    {
        $collectors = self::keysOf(GcCandidate::query()->whereNotNull('sweep_id')->distinct()->pluck('sweep_id')->all());
        $expired = 0;

        foreach ($this->store->quarantineSweepIds() as $sweepId) {
            if (isset($collectors[$sweepId]) || self::madeAt($sweepId) > $at - $this->graceDays() * 86_400) {
                continue;
            }

            $prefix = $this->store->quarantinePrefixFor($sweepId);

            if ($this->store->newestUnder($prefix) === null) {
                continue;
            }

            $expired++;

            if ($dryRun) {
                continue;
            }

            $bytes = $this->store->sizeOfPrefix($prefix);
            $this->store->deletePrefix($prefix);

            Audit::record(
                action: 'artifact.orphan_expired',
                actorType: ActorType::System,
                reasonCode: 'quarantine_grace_elapsed',
                payload: ['bytes' => $bytes, 'sweep' => Uuid::toText($sweepId), 'grace_days' => $this->graceDays()],
            );
        }

        return $expired;
    }

    private function graceDays(): int
    {
        return $this->retention->days(RetentionClass::QuarantinedObjects);
    }

    /**
     * Raw ids as set keys, for membership checks.
     *
     * @param  array<array-key, mixed>  $ids
     * @return array<string, true>
     */
    private static function keysOf(array $ids): array
    {
        $keys = [];

        foreach ($ids as $id) {
            if (is_string($id)) {
                $keys[$id] = true;
            }
        }

        return $keys;
    }

    /** A UUIDv7's time, in seconds: its first 48 bits are milliseconds since the epoch. */
    private static function madeAt(string $id): int
    {
        return intdiv((int) hexdec(bin2hex(substr($id, 0, 6))), 1000);
    }
}
