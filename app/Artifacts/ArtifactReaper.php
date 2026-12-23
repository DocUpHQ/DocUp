<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Artifacts;

use App\Audit\ActorType;
use App\Audit\Audit;
use App\Models\Build;
use App\Serving\ManifestReader;
use App\Support\Uuid;

/**
 * The one place a published build's bytes are discarded.
 *
 * §8.8.2 gives the artifact tree one write path, and
 * `ArchitectureTest::test_only_the_artifact_namespace_writes_to_the_artifact_store`
 * enforces it. Deletion is a write: a second place that removed a prefix
 * would be a second place that could remove the wrong one, and the key
 * grammar it would have to rebuild to do so is §8.8.1's — which has exactly
 * one construction site for the same reason.
 *
 * 🛑 **One class for both callers.** §8.6.7's "wipe version" and §8.8.9's
 * garbage collector are two callers of one operation, and the architecture test
 * refuses `deletePrefix` anywhere else: giving them each their own would mean
 * two places that know how a build's bytes are addressed.
 *
 * 🛑 **It discards bytes and touches no rows.** The caller owns the
 * database side — clearing a published pointer, recording an audit event —
 * because the orders differ: a wipe clears the pointer *before* the bytes
 * go (otherwise a reader gets a 502 from the edge rather than a 404), and
 * a GC sweep deletes bytes nothing points at. A class doing both would have
 * to pick one order and be wrong for the other caller.
 */
final readonly class ArtifactReaper
{
    /** @param  ArtifactStore  $store  where a build's objects are kept, by its prefix */
    public function __construct(private ArtifactStore $store) {}

    /**
     * Discard every stored byte of one build.
     *
     * Idempotent: a build whose bytes are already gone is not an error.
     * §8.8.9's sweeper and a version wipe can both reach the same build,
     * and the second one to arrive should find nothing rather than fail.
     */
    public function discard(Build $build): void
    {
        // First, so that nothing chooses the build while its files are going.
        self::recordRemoval($build->id);
        $this->store->deletePrefix($this->store->prefixFor($build->id));
    }

    /**
     * Record that a build's files are gone, or are about to be.
     *
     * 🛑 The row goes on saying the build succeeded, which it did. This is what
     * stops a mount choosing it (§8.7.5), a rollback returning to it, and the
     * collector looking at it again every night (§8.8.9).
     *
     * @param  string  $buildId  raw 16 bytes
     */
    public static function recordRemoval(string $buildId): void
    {
        Build::withoutGlobalScopes()->whereKey($buildId)->whereNull('artifacts_removed_at')->update(['artifacts_removed_at' => now()]);

        // RM-536: and its manifests leave Valkey with it.
        ManifestReader::forgetBuild(Uuid::toText($buildId));
    }

    /**
     * Discard several, returning how many were reaped.
     *
     * @param  iterable<Build>  $builds
     */
    public function discardAll(iterable $builds): int
    {
        $count = 0;

        foreach ($builds as $build) {
            $this->discard($build);
            $count++;
        }

        return $count;
    }

    /** Is anything still stored for this build? For a caller asserting a sweep. */
    public function holdsAnything(Build $build): bool
    {
        return $this->store->list($this->store->prefixFor($build->id)) !== [];
    }

    /**
     * §20.3's "deleted at terminal state", for a build that just failed.
     *
     * > §20.3: "Build artifacts (failed) | immediate | — | — | Deleted at
     * > terminal state"
     *
     * 🛑 The DECISION lives here and nowhere else, and it is asked of the
     * build rather than restated: {@see Build::isSweepableImmediately()} is
     * what knows that a failed build never reached §8.8.4's compare-and-swap,
     * so neither §8.8.9's age floor nor its quarantine has anything to
     * protect. Two call sites need this — the pipeline at the moment of
     * failure and the nightly collector catching the build whose worker died
     * between the two — and a second copy of the predicate is how one of them
     * comes to disagree about which states are safe to delete outright.
     *
     * Idempotent, and counted rather than boolean: a caller that wants to say
     * "discarded 240 objects" in a build log should not have to list the prefix
     * itself, and a caller that only wants to know whether anything happened
     * reads `> 0`.
     *
     * @return int objects discarded; 0 when the build has not failed, or had
     *             nothing stored
     */
    public function discardIfFailed(Build $build): int
    {
        if (! $build->isSweepableImmediately()) {
            return 0;
        }

        /*
         * 🛑 RM-445: `failed` alone is not proof that it was never published. A
         * build that was marked failed after the pointer moved to it was
         * deleted from under its readers. Whatever a version serves is kept.
         */
        if (isset(LiveBuilds::ids()[$build->id])) {
            return 0;
        }

        $held = count($this->store->list($this->store->prefixFor($build->id)));

        if ($held === 0) {
            return 0;
        }

        /*
         * 🛑 Audited here, for both callers, before the bytes go: the event is
         * the permanent record (§8.22.1), and one written after a delete that
         * threw would leave the bytes gone and nothing saying so. Only the
         * nightly collector audited, and it usually found nothing left,
         * because the pipeline had already discarded them (RM-791, B51-2).
         */
        Audit::record(
            action: 'artifact.failed_discarded',
            actorType: ActorType::System,
            organisationId: $build->organisation_id,
            subjectType: 'build',
            subjectId: $build->id,
            reasonCode: 'failed_terminal_state',
            payload: ['bytes' => $this->store->sizeOfPrefix($this->store->prefixFor($build->id)), 'objects' => $held, 'quarantined' => false],
        );

        $this->discard($build);

        return $held;
    }
}
