<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Artifacts;

use App\Artifacts\GarbageCollector;
use App\Models\GcCandidate;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Support\MakesCollectableBuilds;
use Tests\TestCase;

/**
 * Phase 36's four `gc` cases from the permanent abuse corpus (§9.4).
 *
 * All four are the same shape of danger and it is not an attacker: a collector
 * that is wrong **quietly**. Three of them delete bytes somebody still needs
 * while reporting a healthy run, and the fourth deletes nothing for ever while
 * reporting a healthy run. None of the four would produce an error anywhere.
 *
 * Driven from `corpus.json` so the case text and the assertion cannot drift
 * apart, and kept separate from {@see GarbageCollectorTest} because the corpus
 * is a permanent commitment and that file is free to be reorganised.
 */
final class GcCorpusTest extends TestCase
{
    use DatabaseTransactions;
    use MakesCollectableBuilds;

    protected function setUp(): void
    {
        parent::setUp();

        $this->bootCollectableBuilds('gc-corpus');
    }

    protected function tearDown(): void
    {
        $this->context->forget();

        parent::tearDown();
    }

    /**
     * 🛑 `gc-001` (§8.8.9): the reference that does not go through a manifest.
     */
    public function test_corpus_gc_001_a_pinned_mount_keeps_a_build_alive(): void
    {
        $case = $this->case('gc-001');

        $this->assertSame('8.8.9', $case['defends']);

        $pinned = $this->aBuild('success_unpublished', $this->now->copy()->subDays(90));
        $this->retainedCopiesNewerThan($this->now->copy()->subDays(90));
        $this->pinMountTo($pinned);

        // Mark, dwell, sweep — the whole run, because the corpus case says
        // "never marked, never swept and never destroyed" and a mark-only
        // assertion would miss a sweep that read liveness differently.
        $this->assertSame(0, $this->collector()->mark(now: $this->now)['marked'], $case['expect']);
        $this->assertSame(0, $this->collector()->sweep(now: $this->now->copy()->addDays(2))['swept'], $case['expect']);
        $this->assertNotSame([], $this->store->list($this->store->prefixFor($this->raw($pinned))), $case['expect']);

        /*
         * The second half of the case: "removing the mount makes the identical
         * build collectable, which is what proves the mount was the reason".
         * Without this the test would pass against a collector that marks
         * nothing at all.
         */
        DB::table('component_mounts')->where('selector_kind', 'pinned_build')->delete();

        $this->assertSame(1, $this->collector()->mark(now: $this->now)['marked']);
    }

    /**
     * 🛑 `gc-002` (§8.8.9): the second look, which is why there are two phases.
     */
    public function test_corpus_gc_002_a_republished_candidate_is_released(): void
    {
        $case = $this->case('gc-002');

        $build = $this->aBuild('success_unpublished', $this->now->copy()->subDays(30));
        $this->retainedCopiesNewerThan($this->now->copy()->subDays(30));

        $this->assertSame(1, $this->collector()->mark(now: $this->now)['marked'], 'the fixture is not a candidate');

        // §8.8.4's compare-and-swap lands between the two phases.
        $this->publishManifestNaming($build);

        $swept = $this->collector()->sweep(now: $this->now->copy()->addDays(2));

        $this->assertSame(1, $swept['released'], $case['expect']);
        $this->assertSame(0, $swept['swept'], $case['expect']);
        $this->assertSame(0, GcCandidate::query()->count(), $case['expect']);

        // "the published build still serves" — the bytes, not just the row.
        $this->assertNotSame([], $this->store->list($this->store->prefixFor($this->raw($build))), $case['expect']);
    }

    /**
     * 🛑 `gc-003` (§20.3): a configuration change cannot shorten a promise
     * already made to data.
     */
    public function test_corpus_gc_003_lowering_the_grace_spares_what_is_already_quarantined(): void
    {
        $case = $this->case('gc-003');

        $this->assertSame('20.3', $case['defends']);

        $this->aBuild('cancelled', $this->now->copy()->subDays(30));
        $this->collector()->mark(now: $this->now);

        $sweptAt = $this->now->copy()->addDays(2);
        $this->collector()->sweep(now: $sweptAt);

        $candidate = GcCandidate::query()->firstOrFail();
        $this->assertNotNull($candidate->grace_until);

        // 14 at sweep time, 7 the next morning, and the run on day 8.
        config(['retention.classes.quarantined_objects.days' => 7]);

        $expired = $this->collector()->expire(now: $sweptAt->copy()->addDays(8));

        $this->assertSame(0, $expired['deleted'], $case['expect']);
        $this->assertSame('quarantined', GcCandidate::query()->firstOrFail()->state, $case['expect']);

        // And it does go once the stored deadline passes, or the test above
        // would be satisfied by a collector that never expires anything.
        $this->assertSame(
            1,
            $this->collector()->expire(now: $candidate->grace_until->copy()->addMinute())['deleted'],
            'the stored deadline never arrives',
        );
    }

    /**
     * 🛑 `gc-004` (§8.8.9): seven nights, one row, the original observation.
     *
     * The case the corpus exists for: correct code and broken code differ by
     * one method name, and the broken one reclaims nothing for ever while
     * reporting a healthy mark count every night.
     */
    public function test_corpus_gc_004_a_nightly_mark_does_not_restart_the_dwell(): void
    {
        $case = $this->case('gc-004');

        $this->aBuild('cancelled', $this->now->copy()->subDays(30));

        $firstNight = null;

        for ($night = 0; $night < 7; $night++) {
            $marked = $this->collector()->mark(now: $this->now->copy()->addDays($night));

            $this->assertSame(1, $marked['marked'], 'night '.$night.' stopped reporting the candidate');
            $this->assertSame(1, GcCandidate::query()->count(), 'night '.$night.' created a second row');

            $observed = GcCandidate::query()->firstOrFail()->marked_at;
            $firstNight ??= $observed;

            $this->assertTrue($firstNight->equalTo($observed), $case['expect']);
        }

        // The consequence the assertion protects: it is still sweepable.
        $this->assertSame(
            1,
            $this->collector()->sweep(now: $this->now->copy()->addDays(7))['swept'],
            $case['expect'],
        );
    }

    private function collector(): GarbageCollector
    {
        return app(GarbageCollector::class);
    }

    /**
     * One case, from the file on disk.
     *
     * @return array{id: string, category: string, defends: string, input: string, expect: string, note: string}
     */
    private function case(string $id): array
    {
        /** @var array{cases: list<array<string, string>>} $corpus */
        $corpus = json_decode(
            (string) file_get_contents(dirname(__DIR__, 2).'/Fixtures/AbuseCorpus/corpus.json'),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );

        foreach ($corpus['cases'] as $case) {
            if (($case['id'] ?? null) === $id) {
                /** @var array{id: string, category: string, defends: string, input: string, expect: string, note: string} $case */
                return $case;
            }
        }

        $this->fail('the corpus is append-only (§9.4) and case '.$id.' is missing');
    }
}
