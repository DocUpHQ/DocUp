<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Artifacts;

use App\Artifacts\ArtifactReaper;
use App\Artifacts\GarbageCollector;
use App\Builds\BuildPipeline;
use App\Models\GcCandidate;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Support\MakesCollectableBuilds;
use Tests\TestCase;

/**
 * §20.3's "Build artifacts (failed) | immediate | — | — | Deleted at terminal
 * state", which is one decision with two callers.
 *
 * 🛑 The predicate lives in {@see ArtifactReaper::discardIfFailed()} and is
 * asked of the build, so the two callers cannot come to disagree about which
 * states may be deleted outright with no second look and no grace. The callers
 * are {@see BuildPipeline} at the moment of failure — which is what "at
 * terminal state" means — and {@see GarbageCollector::discardFailed()}, the
 * belt that catches the build whose worker died between the two.
 *
 * The direction that matters is the predicate widening. A build deleted here
 * is deleted outright: no mark, no dwell, no quarantine, no grace. So every
 * test below that asserts a deletion is paired with one asserting a build in
 * another state survives.
 */
final class FailedArtifactDiscardTest extends TestCase
{
    use DatabaseTransactions;
    use MakesCollectableBuilds;

    protected function setUp(): void
    {
        parent::setUp();

        $this->bootCollectableBuilds('discard');
    }

    protected function tearDown(): void
    {
        $this->context->forget();

        parent::tearDown();
    }

    /** A failed build's objects go at once, and the count is reported. */
    public function test_a_failed_build_is_discarded_immediately_and_the_objects_are_counted(): void
    {
        // Minutes old, so the §8.8.9 age floor would still be holding it.
        $failed = $this->aBuild('failed', $this->now->copy()->subMinutes(2));
        $prefix = $this->store->prefixFor($this->raw($failed));

        $this->assertCount(2, $this->store->list($prefix), 'the fixture wrote no bytes');

        $discarded = $this->reaper()->discardIfFailed($failed);

        $this->assertSame(2, $discarded, '§20.3: the objects were not discarded');
        $this->assertSame([], $this->store->list($prefix));

        // 🛑 Deleted, not quarantined: the grace exists to undo a mistake
        // about a build somebody might still be serving, and nothing ever
        // served this one.
        $this->assertSame([], $this->store->list('quarantine'));
        $this->assertSame(0, GcCandidate::query()->count());

        /*
         * 🛑 And audited by the call itself, for the pipeline as for the
         * collector. Only the collector audited, and it usually found the
         * pipeline had already taken everything (RM-791, B51-2).
         */
        $event = DB::table('audit_events')
            ->where('action', 'artifact.failed_discarded')
            ->where('subject_id', $this->raw($failed))
            ->first();
        $this->assertNotNull($event, '§8.22: a discard left no audit event');
        $this->assertSame('failed_terminal_state', $event->reason_code);
        $this->assertSame(2, json_decode((string) $event->payload, true)['objects'] ?? null);

        // The second caller finds nothing, and claims nothing.
        $this->reaper()->discardIfFailed($failed);
        $this->assertSame(1, DB::table('audit_events')->where('action', 'artifact.failed_discarded')->where('subject_id', $this->raw($failed))->count());
    }

    /**
     * 🛑 Every other terminal state is refused by the same call.
     *
     * This is the assertion that stops the predicate widening. A `cancelled`
     * build looks equally dead and is not: §8.8.9 puts it through the mark,
     * the dwell and the quarantine, because a cancellation can be a mistake
     * and a published build can be cancelled behind the operator's back.
     */
    public function test_no_other_state_is_discarded_by_the_same_call(): void
    {
        /*
         * One non-terminal state only: §10.3's `inflight` unique index
         * permits a single queued-or-running build per version, which is
         * §8.5.4's fourth deduplication layer doing its job.
         */
        foreach (['published', 'success_unpublished', 'cancelled', 'running'] as $state) {
            $build = $this->aBuild($state, $this->now->copy()->subDays(400));
            $prefix = $this->store->prefixFor($this->raw($build));

            $this->assertSame(0, $this->reaper()->discardIfFailed($build), $state.' was discarded outright');
            $this->assertCount(2, $this->store->list($prefix), $state.' lost its bytes');
        }
    }

    /**
     * Idempotent, because two callers can reach the same build.
     *
     * §8.8.9's nightly collector and the pipeline's terminal-state discard
     * both act on a failed build, and the second to arrive should find nothing
     * rather than report work it did not do.
     */
    public function test_a_second_discard_finds_nothing_and_says_so(): void
    {
        $failed = $this->aBuild('failed', $this->now->copy()->subHour());

        $this->assertSame(2, $this->reaper()->discardIfFailed($failed));
        $this->assertSame(0, $this->reaper()->discardIfFailed($failed), 'the second caller claimed the first one\'s work');
    }

    /**
     * The nightly belt goes through the same predicate.
     *
     * Asserted by state rather than by inspecting the collector: a
     * `discardFailed()` that read `whereIn('state', …)` and deleted without
     * asking would pass a test that only looked at the failed build.
     */
    public function test_the_nightly_collector_discards_only_what_the_predicate_allows(): void
    {
        $failed = $this->aBuild('failed', $this->now->copy()->subMinutes(2));
        $cancelled = $this->aBuild('cancelled', $this->now->copy()->subDays(400));

        $report = app(GarbageCollector::class)->discardFailed();

        $this->assertSame(1, $report['discarded']);
        $this->assertSame([], $this->store->list($this->store->prefixFor($this->raw($failed))));
        $this->assertCount(2, $this->store->list($this->store->prefixFor($this->raw($cancelled))));
    }

    private function reaper(): ArtifactReaper
    {
        return app(ArtifactReaper::class);
    }
}
