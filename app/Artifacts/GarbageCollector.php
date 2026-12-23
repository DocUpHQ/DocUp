<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Artifacts;

use App\Audit\ActorType;
use App\Audit\Audit;
use App\Builds\BuildPipeline;
use App\Models\Build;
use App\Models\GcCandidate;
use App\Retention\Retention;
use App\Retention\RetentionClass;
use App\Retention\RetentionSweep;
use App\Support\Uuid;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\LazyCollection;

/**
 * §8.8.9's two-phase mark-and-sweep, with quarantine.
 *
 * > "Garbage collection MUST be two-phase mark-and-sweep against live pointers
 * > and pins, only for terminal builds older than 24 hours, and MUST move
 * > swept objects to a quarantine prefix with a 14-day grace before permanent
 * > deletion. The objects of a build in a **failed** terminal state are exempt
 * > from both the age floor and quarantine — they can never have been
 * > published, so neither buys anything — and are deleted at terminal state
 * > (§20.3). Every deletion MUST be audited, and a dry-run report MUST be
 * > producible."
 *
 * ## 🛑 Why two phases rather than one careful pass
 *
 * Liveness is a property of pointers that **move while you are looking**.
 * §8.8.4's publish is a compare-and-swap on `published_manifest_id` and
 * §8.8.5's rollback flips it backwards, so a build that is unreferenced at the
 * instant the collector reads the table may be the published build a
 * millisecond later. A single pass could only be made safe by holding a lock
 * across every version in the installation for the duration of a walk of
 * object storage, which is not a lock anybody can afford.
 *
 * Two phases buy the same safety with time instead: a build must be observed
 * unreferenced **twice, at two separate times**, and `gc_candidates` is where
 * the first observation lives in between. Anything that became live in the
 * interval is dropped from candidacy rather than swept. The dwell is what makes
 * the second look worth taking, which is why it is a configured minimum and not
 * zero.
 *
 * ## 🛑 Why quarantine rather than delete
 *
 * The mark-and-sweep logic is this class, and this class can be wrong. Moving
 * to `quarantine/<sweep_id>/` (§10.3) makes a mistake recoverable for the
 * length of the grace, and makes it recoverable **as one unit** — an operator
 * restoring from a bad run restores the run. The move also takes the objects
 * out of the `builds/` tree the edge serves, so a swept build stops being
 * reachable over HTTP at the moment of the sweep rather than at the moment of
 * deletion. Both halves matter; neither alone would justify the copy.
 *
 * ## What is NOT collected here, and who owns it
 *
 * 🛑 **Preview builds.** §8.20.4 gives them their own deadline measured from
 * pull-request close, and `docup:previews:purge` honours it. §8.22.8 is
 * explicit that two jobs deleting the same objects on two different numbers is
 * the expensive kind of wrong, so this collector excludes every build of an
 * ephemeral preview version and says so in its report.
 *
 * 🛑 **Fragments and source snapshots.** `cas/frag/` is an LRU-bounded cache
 * with its own refcount (§10.3) and `cas/src/` is pinned; neither is addressed
 * by build id, so neither is reachable from here. Their collection is a
 * different mechanism and is not pretended at.
 */
final readonly class GarbageCollector
{
    /**
     * Builds examined per mark run, and candidates swept per sweep run.
     *
     * Bounded for the reason {@see RetentionSweep} is bounded:
     * one night's run must not become an unbounded walk of object storage. A
     * run that hits the ceiling reports itself incomplete rather than claiming
     * it finished, and the next night continues.
     */
    public const int CEILING = 500;

    /**
     * @param  ArtifactStore  $store  the objects, and the quarantine they move to first
     * @param  ArtifactReaper  $reaper  what a failed build left behind
     * @param  Retention  $retention  how long quarantined objects wait before they go
     */
    public function __construct(
        private ArtifactStore $store,
        private ArtifactReaper $reaper,
        private Retention $retention,
        private int $ceiling = self::CEILING,
    ) {}

    /**
     * Phase one: observe which terminal builds nothing points at.
     *
     * Also the phase that **releases** candidates: a build marked last night
     * and republished this morning has its row deleted, which is the whole
     * point of there being a row.
     *
     * @return array{considered: int, marked: int, released: int, incomplete: bool, reasons: array<string, int>}
     */
    public function mark(bool $dryRun = false, ?Carbon $now = null): array
    {
        $at = $this->at($now);
        $live = $this->liveBuildIds();
        $released = $this->release($live, $dryRun);

        $considered = 0;
        $marked = 0;
        $new = 0;
        $waiting = array_fill_keys($this->ids(GcCandidate::query()->where('state', 'marked')->pluck('build_id')->all()), true);
        $reasons = [];

        foreach ($this->collectableBuilds($at) as $build) {
            $considered++;

            if (isset($live[$build->id])) {
                continue;
            }

            // 🛑 Only what is newly marked counts. Counting the live builds as
            // well spent every night's allowance on the same ones (RM-441).
            $isNew = ! isset($waiting[$build->id]);

            if ($isNew && $new >= $this->ceiling) {
                return [
                    'considered' => $considered,
                    'marked' => $marked,
                    'released' => $released,
                    'incomplete' => true,
                    'reasons' => $reasons,
                ];
            }

            $id = $build->id;

            $reason = $this->reasonFor($build);
            $reasons[$reason] = ($reasons[$reason] ?? 0) + 1;
            $marked++;
            $new += $isNew ? 1 : 0;

            if ($dryRun || ! $isNew) {
                continue;
            }

            /*
             * `updateOrCreate` on the unique build id, so a nightly run that
             * sees the same build again refreshes one row. 🛑 `marked_at` is
             * NOT refreshed for a row that already exists: refreshing it would
             * restart the dwell every night and the build would never become
             * sweepable. That is the whole bug this comment exists to prevent,
             * and it would present as "the collector runs every night and
             * reclaims nothing".
             */
            GcCandidate::query()->firstOrCreate(
                ['build_id' => $id],
                [
                    'organisation_id' => $build->organisation_id,
                    'state' => 'marked',
                    'marked_at' => $at,
                    'reason' => $reason,
                ],
            );
        }

        return [
            'considered' => $considered,
            'marked' => $marked,
            'released' => $released,
            'incomplete' => false,
            'reasons' => $reasons,
        ];
    }

    /**
     * Phase two: look again, then move what is still unreferenced.
     *
     * @return array{eligible: int, swept: int, released: int, bytes: int, objects: int, sweep: ?string, incomplete: bool}
     */
    public function sweep(bool $dryRun = false, ?Carbon $now = null): array
    {
        $at = $this->at($now);
        $live = $this->liveBuildIds();

        $dwell = $at->copy()->subHours($this->dwellHours());
        $sweepId = Uuid::v7();
        $used = null;

        $eligible = 0;
        $swept = 0;
        $released = 0;
        $bytes = 0;
        $objects = 0;

        /** @var Collection<int, GcCandidate> $candidates */
        $candidates = GcCandidate::query()
            ->where('state', 'marked')
            ->where('marked_at', '<=', $dwell)
            ->orderBy('marked_at')
            ->limit($this->ceiling + 1)
            ->get();

        $incomplete = $candidates->count() > $this->ceiling;

        foreach ($candidates->take($this->ceiling) as $candidate) {
            $eligible++;
            $id = $candidate->build_id;

            /*
             * 🛑 THE SECOND LOOK. Everything above is bookkeeping; this is the
             * requirement. A candidate that has become live between the two
             * phases is released, not swept — which is the case the whole
             * two-phase design exists for.
             */
            /*
             * 🛑 And asked again, about this one build, just before it moves
             * (RM-538): the reading above can be hours old by the time the
             * loop reaches it. Retained copies only ever stop being retained
             * as newer builds arrive, so the start's reading still answers for
             * them.
             */
            if (isset($live[$id]) || LiveBuilds::isLive($id)) {
                $released++;

                if (! $dryRun) {
                    $this->reprieve($candidate);
                }

                continue;
            }

            $from = $this->store->prefixFor($id);
            $size = $this->store->sizeOfPrefix($from);

            if ($dryRun) {
                $swept++;
                $bytes += $size;

                continue;
            }

            /*
             * 🛑 The sweep is written on the row BEFORE the move, and a row
             * that already has one is finished under it. A move the store
             * failed partway, or a killed process, left half the files under
             * one sweep and the next night moved the rest under another, which
             * the row and the audit event named alone. The first folder was
             * never expired, and a restore from the recorded sweep got half a
             * site (RM-790, B10-13). The removal is recorded first too, so a
             * half-moved build is never reused ({@see BuildIdentity::reusable()}).
             */
            ArtifactReaper::recordRemoval($id);
            $candidateSweep = $candidate->sweep_id ?? $sweepId;
            $candidate->forceFill(['sweep_id' => $candidateSweep])->save();
            $used = $candidateSweep;

            $moved = $this->store->movePrefix($from, $this->store->quarantinePrefixFor($candidateSweep).'/'.ltrim($from, '/'));

            $grace = $at->copy()->addDays($this->retention->days(RetentionClass::QuarantinedObjects));

            /*
             * 🛑 Audited BEFORE the row is updated and after the bytes have
             * moved, in that order. The audit event is the permanent record
             * (§8.22.1 outlives the data it describes), and an event written
             * before the move would claim a sweep that may not have happened.
             */
            Audit::record(
                action: 'artifact.swept',
                actorType: ActorType::System,
                organisationId: $candidate->organisation_id,
                subjectType: 'build',
                subjectId: $id,
                reasonCode: $candidate->reason,
                payload: [
                    'sweep' => Uuid::toText($candidateSweep),
                    'objects' => $moved,
                    'bytes' => $size,
                    'grace_until' => $grace->toIso8601ZuluString(),
                    'marked_at' => $candidate->marked_at->toIso8601ZuluString(),
                ],
            );

            $candidate->forceFill([
                'state' => 'quarantined',
                'swept_at' => $at,
                'grace_until' => $grace,
                'bytes' => $size,
            ])->save();

            $swept++;
            $bytes += $size;
            $objects += $moved;
        }

        return [
            'eligible' => $eligible,
            'swept' => $swept,
            'released' => $released,
            'bytes' => $bytes,
            'objects' => $objects,
            'sweep' => $used !== null ? Uuid::toText($used) : null,
            'incomplete' => $incomplete,
        ];
    }

    /**
     * Phase three: destroy what has sat out its grace.
     *
     * 🛑 `grace_until` is read from the ROW, not recomputed from `swept_at`
     * plus the current setting. The grace is a promise made at the moment of
     * the sweep, and `DOCUP_QUARANTINE_GRACE_DAYS` can be lowered by somebody
     * who has no idea what is currently in quarantine — recomputing would
     * destroy objects an operator was still inside the window for.
     *
     * @return array{eligible: int, deleted: int, released: int, bytes: int, incomplete: bool}
     */
    public function expire(bool $dryRun = false, ?Carbon $now = null): array
    {
        $at = $this->at($now);

        /** @var Collection<int, GcCandidate> $expired */
        $expired = GcCandidate::query()
            ->where('state', 'quarantined')
            ->whereNotNull('grace_until')
            ->where('grace_until', '<=', $at)
            ->orderBy('grace_until')
            ->limit($this->ceiling + 1)
            ->get();

        $incomplete = $expired->count() > $this->ceiling;
        $deleted = 0;
        $released = 0;
        $bytes = 0;

        foreach ($expired->take($this->ceiling) as $candidate) {
            $size = (int) $candidate->bytes;

            /*
             * 🛑 Never destroy a build that is live again (RM-538): a version
             * published it while it waited in quarantine. Its files go back
             * where they were, which is what the quarantine is for.
             */
            if (LiveBuilds::isLive($candidate->build_id)) {
                $released++;

                if (! $dryRun) {
                    $this->restore($candidate);
                }

                continue;
            }

            if ($dryRun) {
                $deleted++;
                $bytes += $size;

                continue;
            }

            $sweepId = $candidate->sweep_id;
            $id = $candidate->build_id;

            if ($sweepId === null || $sweepId === '') {
                // A quarantined row with no sweep cannot name a prefix. Left
                // alone and reported rather than guessed at: deleting the
                // wrong prefix is the one outcome worth stopping for.
                continue;
            }

            $prefix = $this->store->quarantinePrefixFor($sweepId).'/'.ltrim($this->store->prefixFor($id), '/');

            Audit::record(
                action: 'artifact.quarantine_expired',
                actorType: ActorType::System,
                organisationId: $candidate->organisation_id,
                subjectType: 'build',
                subjectId: $id,
                reasonCode: $candidate->reason,
                payload: [
                    'sweep' => Uuid::toText($sweepId),
                    'bytes' => $size,
                    'swept_at' => $candidate->swept_at?->toIso8601ZuluString(),
                    'grace_days' => $this->retention->days(RetentionClass::QuarantinedObjects),
                ],
            );

            $this->store->deletePrefix($prefix);

            /*
             * The row goes with the bytes. The audit event above is the
             * permanent record; a `deleted` row here would be a second
             * register of the same fact with no retention class of its own.
             */
            $candidate->delete();

            $deleted++;
            $bytes += $size;
        }

        return [
            'eligible' => $expired->count(),
            'deleted' => $deleted,
            'released' => $released,
            'bytes' => $bytes,
            'incomplete' => $incomplete,
        ];
    }

    /**
     * Let a candidate that is live again go.
     *
     * One whose sweep was interrupted has files in quarantine already, so
     * they are put back first, or the live build would serve without them
     * (RM-790, B10-13).
     */
    private function reprieve(GcCandidate $candidate): void
    {
        if ($candidate->sweep_id !== null && $candidate->sweep_id !== '') {
            $this->restore($candidate);

            return;
        }

        $candidate->delete();
    }

    /**
     * Put a quarantined build's files back where they were, and say so.
     *
     * The row says it was removed only while its files were away, so that
     * mark goes too, and the candidate row with it.
     */
    private function restore(GcCandidate $candidate): void
    {
        $id = $candidate->build_id;
        $sweepId = $candidate->sweep_id;

        if ($sweepId === null || $sweepId === '') {
            return;
        }

        $home = $this->store->prefixFor($id);
        $moved = $this->store->movePrefix($this->store->quarantinePrefixFor($sweepId).'/'.ltrim($home, '/'), $home);

        Build::withoutGlobalScopes()->whereKey($id)->update(['artifacts_removed_at' => null]);

        Audit::record(
            action: 'artifact.restored',
            actorType: ActorType::System,
            organisationId: $candidate->organisation_id,
            subjectType: 'build',
            subjectId: $id,
            reasonCode: 'live_again',
            payload: ['sweep' => Uuid::toText($sweepId), 'objects' => $moved],
        );

        $candidate->delete();
    }

    /**
     * §8.8.9's exemption: a failed build's objects, with no floor and no grace.
     *
     * > "The objects of a build in a **failed** terminal state are exempt from
     * > both the age floor and quarantine — they can never have been
     * > published, so neither buys anything."
     *
     * 🛑 The exemption is sound and worth restating, because it looks like a
     * shortcut: a failed build never reached §8.8.4's compare-and-swap, so no
     * manifest can name it and no pointer can move onto it. The two protections
     * the general path buys — a second look at a pointer that might change, and
     * a window to undo a mistake — have nothing to protect here.
     *
     * This is the belt. {@see BuildPipeline} discards at the
     * terminal state, which is what §20.3 means by "deleted at the terminal
     * state"; this catches the build whose discard did not run because the
     * worker died between the two.
     *
     * @return array{eligible: int, discarded: int, bytes: int, incomplete: bool}
     */
    public function discardFailed(bool $dryRun = false): array
    {
        $previews = $this->previewVersionIds();
        $live = LiveBuilds::ids();

        /** @var Collection<int, Build> $failed */
        $failed = Build::query()
            ->where('state', 'failed')
            ->whereNull('artifacts_removed_at')
            ->where(self::outside($previews))
            ->orderBy('finished_at')
            ->limit($this->ceiling + 1)
            ->get();

        $incomplete = $failed->count() > $this->ceiling;
        $discarded = 0;
        $bytes = 0;

        $settled = $this->at(null)->subHours($this->ageFloorHours());

        foreach ($failed->take($this->ceiling) as $build) {
            if (isset($live[$build->id])) {
                continue;
            }

            if (! $this->reaper->holdsAnything($build)) {
                // Most failed builds stored nothing. Recorded, so tomorrow's
                // allowance goes to the next ones. Not while a worker that was
                // cut off could still be writing.
                if (! $dryRun && $build->finished_at?->lt($settled) === true) {
                    ArtifactReaper::recordRemoval($build->id);
                }

                continue;
            }

            $size = $this->store->sizeOfPrefix($this->store->prefixFor($build->id));

            if ($dryRun) {
                $discarded++;
                $bytes += $size;

                continue;
            }

            /*
             * Audited before the bytes go, because the event is the permanent
             * record (§8.22.1) and an event written after a delete that threw
             * would leave the bytes gone and nothing saying so.
             */
            Audit::record(
                action: 'artifact.failed_discarded',
                actorType: ActorType::System,
                organisationId: $build->organisation_id,
                subjectType: 'build',
                subjectId: $build->id,
                reasonCode: 'failed_terminal_state',
                payload: ['bytes' => $size, 'quarantined' => false],
            );

            /*
             * 🛑 Through `discardIfFailed`, not `discard`, so the predicate
             * deciding which states may be deleted outright lives in ONE place
             * ({@see ArtifactReaper::discardIfFailed()}). The query above and
             * the predicate could otherwise drift, and the direction that
             * matters is the query widening: a state that reaches this loop
             * without being `failed` is a build deleted with no second look
             * and no grace.
             */
            if ($this->reaper->discardIfFailed($build) === 0) {
                continue;
            }

            $discarded++;
            $bytes += $size;
        }

        return [
            'eligible' => $failed->count(),
            'discarded' => $discarded,
            'bytes' => $bytes,
            'incomplete' => $incomplete,
        ];
    }

    /**
     * Every build id that something points at, as a set keyed by raw id.
     *
     * 🛑 Computed ONCE per phase and in full, rather than asked per build. Not
     * for speed: a per-build check would read the pointer tables at a different
     * instant for each build, so two builds of one version could be judged
     * against two different published pointers. One snapshot of liveness is
     * what makes the phase's answer internally consistent.
     *
     * @return array<string, true>
     */
    private function liveBuildIds(): array
    {
        $live = LiveBuilds::ids();

        foreach ($this->withinRetainedCopies() as $id) {
            $live[$id] = true;
        }

        return $live;
    }

    /**
     * §20.3's `build_artifacts_retained`: the newest N copies per mount.
     *
     * > "the last N copies per version, plus anything referenced by a manifest
     * > or a pin, which is never swept"
     *
     * 🛑 Per (version, component) rather than per version, because a composed
     * version (§8.7) has several components and three copies of one component
     * is not three copies of the version. Keeping three per version would have
     * left a nine-component project with one copy of eight of them.
     *
     * `ROW_NUMBER()` rather than a per-mount query, so the ranking is one
     * consistent read.
     *
     * 🛑 Never a build with no version (RM-516). Its version is gone, so
     * there is nothing to keep copies for, and ranked together the orphans
     * of every deleted version of a component kept their newest three for
     * ever. One another project still serves is kept by {@see LiveBuilds}.
     *
     * @return list<string>
     */
    private function withinRetainedCopies(): array
    {
        $copies = $this->retention->figure(RetentionClass::BuildArtifactsRetained) ?? 3;

        /** @var list<object{id: string}> $rows */
        $rows = DB::select(
            <<<'SQL'
                SELECT id FROM (
                    SELECT id, ROW_NUMBER() OVER (
                        PARTITION BY project_version_id, component_id
                        ORDER BY finished_at DESC, id DESC
                    ) AS copy_rank
                    FROM builds
                    WHERE state IN ('published', 'success_unpublished')
                      AND artifacts_removed_at IS NULL
                      AND project_version_id IS NOT NULL
                ) ranked
                WHERE copy_rank <= ?
                SQL,
            [$copies],
        );

        return $this->ids(array_map(static fn (object $row): mixed => $row->id, $rows));
    }

    /**
     * Builds no preview caused.
     *
     * A build kept for another project outlives the version that caused it, so
     * its `project_version_id` is NULL, and SQL's `NULL NOT IN (…)` is not
     * true: without the first half such a build would never be collected.
     *
     * @param  list<string>  $previews  raw 16 bytes each
     * @return \Closure(Builder<Build>): mixed
     */
    private static function outside(array $previews): \Closure
    {
        return static fn (Builder $builds): mixed => $builds
            ->whereNull('project_version_id')
            ->orWhereNotIn('project_version_id', $previews);
    }

    /**
     * The terminal, aged, non-preview builds this collector may consider.
     *
     * 🛑 `failed` is excluded here and handled by {@see self::discardFailed()},
     * because §8.8.9 exempts it from the floor and the quarantine both. Putting
     * it through this path would hold a failed build's bytes for 24 hours plus
     * the dwell plus 14 days, which is the opposite of what §20.3 says.
     *
     * @return LazyCollection<int, Build>
     */
    private function collectableBuilds(Carbon $at): LazyCollection
    {
        $floor = $at->copy()->subHours($this->ageFloorHours());
        $previews = $this->previewVersionIds();

        return Build::query()
            ->whereIn('state', ['published', 'success_unpublished', 'cancelled'])
            ->whereNotNull('finished_at')
            ->where('finished_at', '<', $floor)
            ->where(self::outside($previews))
            ->whereNull('artifacts_removed_at')
            ->whereNotIn('id', GcCandidate::query()->select('build_id')->where('state', 'quarantined'))
            ->lazyById();
    }

    /**
     * Candidates that have become live again, released.
     *
     * Run at the START of the mark phase rather than only at the sweep, so an
     * operator reading tonight's report sees that last night's candidate was
     * reprieved. Without it the only evidence would be the row quietly
     * vanishing at sweep time.
     *
     * @param  array<string, true>  $live
     */
    private function release(array $live, bool $dryRun): int
    {
        $released = 0;

        /** @var Collection<int, GcCandidate> $marked */
        $marked = GcCandidate::query()->where('state', 'marked')->get();

        foreach ($marked as $candidate) {
            if (! isset($live[$candidate->build_id])) {
                continue;
            }

            $released++;

            if (! $dryRun) {
                $this->reprieve($candidate);
            }
        }

        return $released;
    }

    /**
     * Ephemeral preview versions, whose builds belong to §8.20.4's purge.
     *
     * @return list<string>
     */
    private function previewVersionIds(): array
    {
        return $this->ids(DB::table('version_previews')->pluck('project_version_id')->all());
    }

    /**
     * A stable identifier for why a build was marked, never free text.
     *
     * An operator asking "why is this about to go" gets something they can
     * grep for and something the API could publish. The order matters: the
     * most specific true reason first.
     */
    private function reasonFor(Build $build): string
    {
        return match (true) {
            $build->state === 'cancelled' => 'cancelled_build',
            $build->state === 'success_unpublished' => 'never_published',
            default => 'beyond_retained_copies',
        };
    }

    /**
     * Raw 16-byte ids from a mixed pluck, as a list of strings.
     *
     * `pluck` on a BINARY(16) column gives strings already; the narrowing is
     * for the analyser and for the one case it is not — a driver that hands
     * back a stream.
     *
     * @param  array<array-key, mixed>  $values
     * @return list<string>
     */
    private function ids(array $values): array
    {
        $ids = [];

        foreach ($values as $value) {
            if (is_string($value) && $value !== '') {
                $ids[] = $value;
            }
        }

        return $ids;
    }

    /** §8.8.9's "older than 24 hours", configurable because a busy installation may want longer. */
    private function ageFloorHours(): int
    {
        $hours = config('artifacts.gc.age_floor_hours');

        return max(24, is_int($hours) ? $hours : 24);
    }

    /**
     * The gap between the two looks.
     *
     * 🛑 Floored at one hour, not at zero. A dwell of zero collapses the two
     * phases into one pass with extra bookkeeping, which is the design §8.8.9
     * rejects — so it is not something configuration may ask for.
     */
    private function dwellHours(): int
    {
        $hours = config('artifacts.gc.mark_dwell_hours');

        return max(1, is_int($hours) ? $hours : 24);
    }

    private function at(?Carbon $now): Carbon
    {
        return $now instanceof Carbon ? $now->copy() : Carbon::now('UTC');
    }
}
