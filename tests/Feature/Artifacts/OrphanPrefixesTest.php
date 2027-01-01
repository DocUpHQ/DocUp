<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Artifacts;

use App\Artifacts\OrphanPrefixes;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\MakesCollectableBuilds;
use Tests\TestCase;

/**
 * 🛑 §8.8.9, RM-820: a stored tree that no build row names is found from the
 * store, reported at once, quarantined once it has been still for a day, and
 * deleted only after the quarantine's grace. A tree a row names is never
 * touched.
 */
final class OrphanPrefixesTest extends TestCase
{
    use DatabaseTransactions;
    use MakesCollectableBuilds;

    protected function setUp(): void
    {
        parent::setUp();

        $this->bootCollectableBuilds('orphans');
    }

    protected function tearDown(): void
    {
        $this->context->forget();

        parent::tearDown();
    }

    public function test_an_old_tree_no_row_names_is_quarantined_and_a_named_or_young_one_is_not(): void
    {
        $named = $this->aBuild('cancelled', Carbon::now()->subDays(30));
        $namedPrefix = $this->store->prefixFor($this->raw($named));
        $this->age($namedPrefix, days: 30);

        $old = $this->orphan(days: 2);
        $young = $this->orphan(days: 0);

        $report = app(OrphanPrefixes::class)->collect();

        $this->assertSame(2, $report['found'], 'both trees with no row are reported');
        $this->assertSame(1, $report['quarantined']);
        $this->assertIsString($report['sweep']);

        $this->assertSame([], $this->store->list($this->store->prefixFor($old)), 'the old orphan left builds/');
        $this->assertNotSame([], $this->store->list('quarantine/'.$report['sweep'].'/'.$this->store->prefixFor($old)), 'and is in the quarantine, in the same shape');
        $this->assertNotSame([], $this->store->list($this->store->prefixFor($young)), 'a tree younger than a day may be an upload whose row is a moment away');
        $this->assertNotSame([], $this->store->list($namedPrefix), '🛑 a tree a row names is never touched');

        $event = DB::table('audit_events')->where('action', 'artifact.orphan_quarantined')->orderByDesc('id')->first();
        $this->assertNotNull($event);
        $this->assertSame($old, $event->subject_id);
        $this->assertSame('no_build_row', $event->reason_code);
    }

    public function test_a_dry_run_reports_and_moves_nothing(): void
    {
        $old = $this->orphan(days: 2);

        $report = app(OrphanPrefixes::class)->collect(dryRun: true);

        $this->assertSame(1, $report['quarantined']);
        $this->assertNull($report['sweep']);
        $this->assertNotSame([], $this->store->list($this->store->prefixFor($old)));
        $this->assertSame([], $this->store->quarantineSweepIds());
    }

    /**
     * 🛑 Deleted only after the grace, counted from the sweep: a local move
     * keeps each file's old time, so counting from the files would delete a
     * year-old tree on the run after it was quarantined.
     */
    public function test_a_quarantined_orphan_is_deleted_only_after_the_grace(): void
    {
        $this->orphan(days: 400);
        $sweep = (string) app(OrphanPrefixes::class)->collect()['sweep'];
        $quarantine = 'quarantine/'.$sweep;

        $soon = app(OrphanPrefixes::class)->collect(now: Carbon::now()->addDays(1));
        $this->assertSame(0, $soon['expired']);
        $this->assertNotSame([], $this->store->list($quarantine), 'deleted a day into a 14-day grace');

        $later = app(OrphanPrefixes::class)->collect(now: Carbon::now()->addDays(15));
        $this->assertSame(1, $later['expired']);
        $this->assertSame([], $this->store->list($quarantine));
        $this->assertNotNull(DB::table('audit_events')->where('action', 'artifact.orphan_expired')->first());
    }

    /** The collector's own sweeps keep their own deadlines, so this pass leaves them alone. */
    public function test_a_sweep_the_collector_owns_is_left_to_the_collector(): void
    {
        $build = $this->aBuild('cancelled', Carbon::now()->subDays(30));
        $sweepId = Uuid::v7();
        $this->store->put($this->store->quarantinePrefixFor($sweepId).'/'.$this->store->prefixFor($this->raw($build)).'/x', 'x');

        DB::table('gc_candidates')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'build_id' => $this->raw($build),
            'sweep_id' => $sweepId,
            'state' => 'quarantined',
            'reason' => 'superseded',
            'bytes' => 1,
            'marked_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $report = app(OrphanPrefixes::class)->collect(now: Carbon::now()->addDays(400));

        $this->assertSame(0, $report['expired']);
        $this->assertNotSame([], $this->store->list($this->store->quarantinePrefixFor($sweepId)));
    }

    public function test_a_directory_that_is_not_a_build_id_is_not_a_build(): void
    {
        Storage::disk('artifacts')->put('builds/not-a-uuid/x', 'x');
        Storage::disk('artifacts')->put('builds/0196F3B2-0000-7000-8000-000000000000/x', 'x');

        $this->assertSame([], $this->store->buildIds());
    }

    /** A tree with no row, written `$days` ago, returning its raw id. */
    private function orphan(int $days): string
    {
        $id = Uuid::v7();
        $prefix = $this->store->prefixFor($id);
        $this->store->put($prefix.'/html/index.html', '<!doctype html><title>orphan</title>');
        $this->age($prefix, $days);

        return $id;
    }

    private function age(string $prefix, int $days): void
    {
        foreach ($this->store->list($prefix) as $key) {
            touch(Storage::disk('artifacts')->path($key), Carbon::now()->subDays($days)->getTimestamp());
        }
    }
}
