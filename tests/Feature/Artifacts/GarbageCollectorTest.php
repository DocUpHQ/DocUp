<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Artifacts;

use App\Artifacts\ArtifactReaper;
use App\Artifacts\ArtifactStore;
use App\Artifacts\FilesystemArtifactStore;
use App\Artifacts\GarbageCollector;
use App\Artifacts\LiveBuilds;
use App\Models\GcCandidate;
use App\Models\ProjectVersion;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\MakesCollectableBuilds;
use Tests\TestCase;

/**
 * §8.8.9's two-phase mark-and-sweep, with quarantine.
 *
 * 🛑 Every liveness rule is asserted in **both** directions in this file: that
 * a referenced build survives, and that an identical build without the
 * reference does not. A one-directional test of a garbage collector passes
 * trivially when the collector collects nothing, which is the failure mode an
 * operator discovers as a full disk six months later.
 *
 * The three requirements that would be catastrophic to get wrong, and which
 * each have a named test below:
 *
 * 1. the second look (a build republished between the phases is released);
 * 2. the dwell not restarting on a repeat mark (or nothing is ever swept);
 * 3. the grace being read from the row (or lowering a setting destroys objects
 *    an operator is still inside the window for).
 */
final class GarbageCollectorTest extends TestCase
{
    use DatabaseTransactions;
    use MakesCollectableBuilds;

    protected function setUp(): void
    {
        parent::setUp();

        $this->bootCollectableBuilds('collect');
    }

    protected function tearDown(): void
    {
        $this->context->forget();

        parent::tearDown();
    }

    // -------------------------------------------------- the whole lifecycle

    /**
     * Mark, sweep, expire — and at each step, where the bytes are.
     *
     * One test rather than three, because the thing being asserted is the
     * sequence: a build is not deleted by any single phase, and the phase that
     * finally deletes it is three decisions downstream of the one that noticed
     * it.
     */
    public function test_an_unreferenced_build_is_marked_then_quarantined_then_destroyed(): void
    {
        $build = $this->aBuild('cancelled', $this->now->copy()->subDays(30));
        $servingPrefix = $this->store->prefixFor($this->raw($build));

        $this->assertNotSame([], $this->store->list($servingPrefix), 'the fixture wrote no bytes');

        // Phase one: observed, not touched.
        $marked = $this->collector()->mark(now: $this->now);

        $this->assertSame(1, $marked['marked']);
        $this->assertSame(['cancelled_build' => 1], $marked['reasons']);
        $this->assertFalse($marked['incomplete']);
        $this->assertNotSame([], $this->store->list($servingPrefix), 'the mark phase moved bytes');

        $candidate = GcCandidate::query()->firstOrFail();
        $this->assertSame('marked', $candidate->state);
        $this->assertNull($candidate->grace_until);

        // Phase two, a dwell later: moved out of the served tree.
        $swept = $this->collector()->sweep(now: $this->now->copy()->addDays(2));

        $this->assertSame(1, $swept['swept']);
        $this->assertSame(0, $swept['released']);
        $this->assertGreaterThan(0, $swept['bytes']);
        $this->assertNotNull($swept['sweep']);

        // 🛑 Out of `builds/` at the moment of the sweep, which is half of what
        // the move buys: a swept build stops being reachable over HTTP before
        // anybody decides to destroy it.
        $this->assertSame([], $this->store->list($servingPrefix), '§8.8.9: the bytes are still served');

        $candidate->refresh();
        $this->assertSame('quarantined', $candidate->state);
        $this->assertNotNull($candidate->grace_until);

        $quarantined = $this->store->list($this->store->quarantinePrefixFor((string) $candidate->getRawOriginal('sweep_id')));
        $this->assertNotSame([], $quarantined, '§10.3: nothing arrived in quarantine');

        // Phase three, after the grace: gone.
        $expired = $this->collector()->expire(now: $candidate->grace_until->copy()->addMinute());

        $this->assertSame(1, $expired['deleted']);
        $this->assertSame(
            [],
            $this->store->list($this->store->quarantinePrefixFor((string) $candidate->getRawOriginal('sweep_id'))),
            '§8.8.9: the grace elapsed and the bytes are still there',
        );
        $this->assertSame(0, GcCandidate::query()->count(), 'the row outlived the bytes');
    }

    /**
     * 🛑 A sweep the store fails partway is finished by the next one, under
     * the same sweep, so one quarantine folder holds the whole build and the
     * expiry removes it. The next night's sweep used to move the rest under a
     * new id, and the first folder was never deleted (RM-790, B10-13).
     */
    public function test_an_interrupted_sweep_is_resumed_under_its_own_sweep(): void
    {
        $build = $this->aBuild('cancelled', $this->now->copy()->subDays(30));
        $servingPrefix = $this->store->prefixFor($this->raw($build));
        $this->store->put($servingPrefix.'/html/third.html', '<!doctype html><title>3</title>');

        $this->collector()->mark(now: $this->now);

        // A store that fails on the third object it moves.
        $failing = new class('artifacts') extends FilesystemArtifactStore
        {
            private int $moves = 0;

            public function driver(): string
            {
                return 'local';
            }

            protected function enforceImmutability(string $key): void {}

            protected function prepareForMove(string $key): void
            {
                $path = Storage::disk($this->disk)->path($key);

                if (is_file($path)) {
                    @chmod($path, 0o644);
                }

                if (++$this->moves === 3) {
                    throw new \RuntimeException('the store failed');
                }
            }
        };

        $this->app->instance(ArtifactStore::class, $failing);

        try {
            $this->collector()->sweep(now: $this->now->copy()->addDays(2));
            $this->fail('the failing store moved every object');
        } catch (\RuntimeException $failure) {
            $this->assertSame('the store failed', $failure->getMessage());
        } finally {
            $this->app->instance(ArtifactStore::class, $this->store);
        }

        $candidate = GcCandidate::query()->sole();
        $first = (string) $candidate->getRawOriginal('sweep_id');
        $this->assertNotSame('', $first, 'the sweep was not written before the move');
        $this->assertSame('marked', $candidate->state);
        $this->assertNotNull($build->fresh()?->artifacts_removed_at, 'a half-moved build looked whole');

        $swept = $this->collector()->sweep(now: $this->now->copy()->addDays(3));

        $this->assertSame(1, $swept['swept']);
        $candidate->refresh();
        $this->assertSame('quarantined', $candidate->state);
        $this->assertSame($first, (string) $candidate->getRawOriginal('sweep_id'), 'the resumed sweep took a new id');
        $this->assertSame([], $this->store->list($servingPrefix));

        $raw = ltrim($servingPrefix, '/');
        $held = array_values(array_filter($this->store->list('quarantine'), static fn (string $key): bool => str_contains($key, $raw)));
        $this->assertCount(3, $held, 'the build is not whole in quarantine');

        foreach ($held as $key) {
            $this->assertStringStartsWith($this->store->quarantinePrefixFor($first).'/', $key, 'a second quarantine folder holds part of the build');
        }

        $this->collector()->expire(now: ($candidate->grace_until ?? $this->now)->copy()->addMinute());

        $this->assertSame([], array_values(array_filter($this->store->list('quarantine'), static fn (string $key): bool => str_contains($key, $raw))));
    }

    /**
     * 🛑 **The second look.** Everything else is bookkeeping; this is §8.8.9.
     *
     * A build marked last night and published this morning must be released,
     * not swept. The whole two-phase design exists for this one case, so this
     * is the test that would fail if somebody "simplified" the collector into a
     * single careful pass.
     */
    public function test_a_build_published_between_the_two_phases_is_released_not_swept(): void
    {
        $build = $this->aBuild('success_unpublished', $this->now->copy()->subDays(30));
        $this->retainedCopiesNewerThan($this->now->copy()->subDays(30));
        $servingPrefix = $this->store->prefixFor($this->raw($build));

        $this->assertSame(1, $this->collector()->mark(now: $this->now)['marked']);

        // The pointer moves onto it in the interval, exactly as §8.8.4's
        // compare-and-swap would.
        $this->publishManifestNaming($build);

        $swept = $this->collector()->sweep(now: $this->now->copy()->addDays(2));

        $this->assertSame(1, $swept['eligible'], 'the candidate was not even considered');
        $this->assertSame(1, $swept['released'], '§8.8.9: the second look did not happen');
        $this->assertSame(0, $swept['swept']);
        $this->assertNotSame([], $this->store->list($servingPrefix), 'the published bytes were swept');
        $this->assertSame(0, GcCandidate::query()->count(), 'the released candidate kept its row');
    }

    /**
     * 🛑 RM-538 (§8.8.9): a build published while it waits in quarantine is
     * put back, not destroyed. Expiry deleted it whatever pointed at it, so a
     * version created for an old tag served a site of 404s for good.
     */
    public function test_a_build_published_while_quarantined_is_restored_not_destroyed(): void
    {
        $build = $this->aBuild('success_unpublished', $this->now->copy()->subDays(30));
        $this->retainedCopiesNewerThan($this->now->copy()->subDays(30));
        $servingPrefix = $this->store->prefixFor($this->raw($build));

        $this->assertSame(1, $this->collector()->mark(now: $this->now)['marked']);
        $this->assertSame(1, $this->collector()->sweep(now: $this->now->copy()->addDays(2))['swept']);
        $this->assertSame([], $this->store->list($servingPrefix));
        $candidate = GcCandidate::query()->firstOrFail();

        $this->publishManifestNaming($build);
        $this->assertTrue(LiveBuilds::isLive($this->raw($build)));

        $expired = $this->collector()->expire(now: $candidate->grace_until?->copy()->addMinute());

        $this->assertSame(0, $expired['deleted'], '🛑 a live build was destroyed');
        $this->assertSame(1, $expired['released']);
        $this->assertNotSame([], $this->store->list($servingPrefix), 'the files did not come back');
        $this->assertNull(DB::table('builds')->where('id', $this->raw($build))->value('artifacts_removed_at'));
        $this->assertSame(0, GcCandidate::query()->count());
        $this->assertTrue(DB::table('audit_events')->where('action', 'artifact.restored')->exists());
    }

    // ------------------------------------------------ liveness, both directions

    public function test_a_build_the_published_pointer_names_is_never_marked(): void
    {
        $live = $this->aBuild('published', $this->now->copy()->subDays(30));
        $this->publishManifestNaming($live);

        $dead = $this->aBuild('cancelled', $this->now->copy()->subDays(30));

        $marked = $this->collector()->mark(now: $this->now);

        $this->assertSame(1, $marked['marked'], 'the wrong number of builds was marked');
        $this->assertSame(
            $this->raw($dead),
            (string) GcCandidate::query()->firstOrFail()->getRawOriginal('build_id'),
            'the published build was marked',
        );
    }

    /**
     * §8.8.6's soft landing and §8.8.5's one-step rollback both live here.
     *
     * The previous manifest is not what serves, so it is easy to read as dead.
     * Sweeping it would make the rollback the specification promises resolve to
     * bytes that are not there.
     */
    public function test_the_previous_manifest_is_as_live_as_the_published_one(): void
    {
        $first = $this->aBuild('published', $this->now->copy()->subDays(40));
        $second = $this->aBuild('published', $this->now->copy()->subDays(39));
        $this->retainedCopiesNewerThan($this->now->copy()->subDays(39));

        $old = $this->manifestNaming($first);
        $new = $this->manifestNaming($second);

        // Both are past the retained window, so without the pointers both go.
        // Asserted first, or the test below would pass on retention alone.
        $this->assertSame(2, $this->collector()->mark(now: $this->now)['marked']);

        GcCandidate::query()->delete();

        $this->version->forceFill([
            'published_manifest_id' => $new->getRawOriginal('id'),
            'previous_manifest_id' => $old->getRawOriginal('id'),
        ])->save();

        $this->assertSame(0, $this->collector()->mark(now: $this->now)['marked'], '§8.8.6: the rollback target was marked');
    }

    /**
     * 🛑 §8.8.7's `pinned_build` mount — the one reference that bypasses
     * manifests entirely.
     *
     * A collector that read only manifests would break §8.8.7's promise that "a
     * shipped release can never drift", and break it silently: the mount would
     * still resolve and the bytes would be gone.
     */
    public function test_a_build_only_a_pinned_mount_names_is_never_marked(): void
    {
        $pinned = $this->aBuild('success_unpublished', $this->now->copy()->subDays(90));
        $this->retainedCopiesNewerThan($this->now->copy()->subDays(90));

        $this->pinMountTo($pinned);

        $this->assertSame(0, $this->collector()->mark(now: $this->now)['marked'], '§8.8.7: a pinned build was marked');

        // The other direction, with the same build and the pin removed.
        DB::table('component_mounts')->where('selector_kind', 'pinned_build')->delete();

        $this->assertSame(1, $this->collector()->mark(now: $this->now)['marked'], 'nothing is collectable without the pin either');
    }

    public function test_every_manifest_of_a_pinned_version_is_live(): void
    {
        $ancient = $this->aBuild('published', $this->now->copy()->subDays(200));
        $this->retainedCopiesNewerThan($this->now->copy()->subDays(200));
        $this->manifestNaming($ancient);

        // Unpinned: a manifest no pointer names is not a live pointer.
        $this->assertSame(1, $this->collector()->mark(now: $this->now)['marked']);

        GcCandidate::query()->delete();
        $this->version->forceFill(['pinned' => true, 'pinned_at' => $this->now])->save();

        $this->assertSame(0, $this->collector()->mark(now: $this->now)['marked'], '§8.8.5: a pinned version lost its history');
    }

    /**
     * §20.3's `build_artifacts_retained`, which is per (version, component).
     *
     * 🛑 Three copies of one component is not three copies of a composed
     * version. Keeping three per version would leave a nine-component project
     * with one copy of eight of them, and the failure would present as a
     * rollback that works for one component and 404s for the rest.
     */
    public function test_the_newest_copies_are_retained_per_component_and_older_ones_are_not(): void
    {
        $second = $this->aComponent('api', 'API');

        // Four of each, 3 retained by configuration: one of each should go.
        for ($i = 1; $i <= 4; $i++) {
            $this->aBuild('published', $this->now->copy()->subDays(100 - $i), $this->component);
            $this->aBuild('published', $this->now->copy()->subDays(100 - $i), $second);
        }

        $marked = $this->collector()->mark(now: $this->now);

        $this->assertSame(2, $marked['marked'], '§20.3: retention counted per version, not per component');
        $this->assertSame(['beyond_retained_copies' => 2], $marked['reasons']);
    }

    // --------------------------------------------------- the floor and the dwell

    public function test_a_build_younger_than_the_age_floor_is_never_marked(): void
    {
        $this->aBuild('cancelled', $this->now->copy()->subHours(23));

        $this->assertSame(0, $this->collector()->mark(now: $this->now)['considered'], '§8.8.9: the 24-hour floor was not applied');

        $this->assertSame(1, $this->collector()->mark(now: $this->now->copy()->addHours(2))['marked']);
    }

    /**
     * 🛑 A repeat mark must not refresh `marked_at`.
     *
     * The bug this prevents presents as "the collector runs every night and
     * reclaims nothing", because every night restarts the dwell and no
     * candidate ever reaches the sweep.
     */
    public function test_a_repeat_mark_does_not_restart_the_dwell(): void
    {
        $this->aBuild('cancelled', $this->now->copy()->subDays(30));

        $this->collector()->mark(now: $this->now);
        $first = GcCandidate::query()->firstOrFail()->marked_at;

        // Tonight's run, a day later. One row, same observation.
        $again = $this->collector()->mark(now: $this->now->copy()->addDay());

        $this->assertSame(1, GcCandidate::query()->count(), 'a second row was created for one build');
        $this->assertSame(1, $again['marked']);
        $this->assertTrue(
            $first->equalTo(GcCandidate::query()->firstOrFail()->marked_at),
            '§8.8.9: the dwell restarted, so nothing will ever be swept',
        );

        // And it is sweepable, which is the consequence the assertion protects.
        $this->assertSame(1, $this->collector()->sweep(now: $this->now->copy()->addDays(2))['swept']);
    }

    public function test_a_candidate_inside_the_dwell_is_not_yet_eligible(): void
    {
        $this->aBuild('cancelled', $this->now->copy()->subDays(30));
        $this->collector()->mark(now: $this->now);

        $swept = $this->collector()->sweep(now: $this->now->copy()->addHours(23));

        $this->assertSame(0, $swept['eligible'], '§8.8.9: the second look was taken too soon');
        $this->assertSame('marked', GcCandidate::query()->firstOrFail()->state);
    }

    // ------------------------------------------------------------- the grace

    /**
     * 🛑 The grace is a promise made at sweep time, read from the row.
     *
     * `DOCUP_QUARANTINE_GRACE_DAYS` can be lowered by somebody who has no idea
     * what is currently in quarantine. Recomputing the deadline from `swept_at`
     * plus the current setting would destroy objects an operator was still
     * inside the window for — and they would have no way to know it had
     * happened to them.
     */
    public function test_lowering_the_grace_does_not_shorten_a_grace_already_granted(): void
    {
        $this->aBuild('cancelled', $this->now->copy()->subDays(30));
        $this->collector()->mark(now: $this->now);

        $sweptAt = $this->now->copy()->addDays(2);
        $this->collector()->sweep(now: $sweptAt);

        $granted = GcCandidate::query()->firstOrFail()->grace_until;
        $this->assertNotNull($granted);
        $this->assertSame(14, (int) $sweptAt->diffInDays($granted), '§20.3: the default grace is 14 days');

        // Somebody drops it to the §20.3 minimum the next morning.
        config(['retention.classes.quarantined_objects.days' => 7]);

        $expired = $this->collector()->expire(now: $sweptAt->copy()->addDays(8));

        $this->assertSame(0, $expired['deleted'], '🛑 the stored grace was ignored and the bytes are gone');
        $this->assertSame('quarantined', GcCandidate::query()->firstOrFail()->state);
    }

    // ------------------------------------------------------- failed and preview

    /**
     * §8.8.9's exemption: no floor, no quarantine, deleted at terminal state.
     *
     * A failed build never reached §8.8.4's compare-and-swap, so neither
     * protection the general path buys has anything to protect.
     */
    public function test_a_failed_build_is_discarded_with_no_floor_and_no_quarantine(): void
    {
        $failed = $this->aBuild('failed', $this->now->copy()->subMinutes(5));
        $prefix = $this->store->prefixFor($this->raw($failed));

        $discarded = $this->collector()->discardFailed();

        $this->assertSame(1, $discarded['discarded']);
        $this->assertGreaterThan(0, $discarded['bytes']);
        $this->assertSame([], $this->store->list($prefix), '§20.3: a failed build kept its bytes');
        $this->assertSame(0, GcCandidate::query()->count(), 'a failed build was put through quarantine');
        $this->assertSame([], $this->store->list('quarantine'));
    }

    /**
     * 🛑 §8.22.8: two jobs deleting the same objects on two different numbers.
     *
     * Preview artifacts have their own deadline, measured from pull-request
     * close, and `docup:previews:purge` owns it.
     */
    public function test_a_preview_build_is_left_to_its_own_purge(): void
    {
        $base = $this->version;

        $this->version = new ProjectVersion;
        $this->version->forceFill([
            'organisation_id' => $this->organisation->id,
            'project_id' => $base->project_id,
            'slug' => 'pr-7',
            'kind' => 'preview',
            'language' => 'en',
            'publish_mode' => ProjectVersion::defaultPublishModeFor('preview'),
        ])->save();

        $build = $this->aBuild('success_unpublished', $this->now->copy()->subDays(90));
        $failed = $this->aBuild('failed', $this->now->copy()->subDays(90));

        DB::table('version_previews')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->getRawOriginal('id'),
            'project_id' => $this->version->getRawOriginal('project_id'),
            'project_version_id' => $this->version->getRawOriginal('id'),
            'base_version_id' => $base->getRawOriginal('id'),
            'provider' => 'github',
            'repository_full_name' => 'acme/docs',
            'number' => 7,
            'head_ref' => 'feature',
            'head_sha' => str_repeat('a', 40),
            'from_fork' => false,
            'state' => 'open',
            'created_at' => $this->now,
            'updated_at' => $this->now,
        ]);

        $this->assertSame(0, $this->collector()->mark(now: $this->now)['considered'], '§8.20.4: a preview build was considered');
        $this->assertSame(0, $this->collector()->discardFailed()['discarded'], '§8.20.4: a preview build was discarded here');
        $this->assertNotSame([], $this->store->list($this->store->prefixFor($this->raw($build))));
        $this->assertNotSame([], $this->store->list($this->store->prefixFor($this->raw($failed))));

        // A build whose version is gone is nobody's preview, and is collected
        // although the installation has one.
        DB::table('builds')->where('id', $this->raw($build))->update(['project_version_id' => null, 'state' => 'cancelled']);
        $this->assertSame(1, $this->collector()->mark(now: $this->now)['marked'], 'a build with no version was never collected');
    }

    // ------------------------------------------------------- report and audit

    /** §8.8.9: "a dry-run report MUST be producible" — and must change nothing. */
    public function test_a_dry_run_reports_without_marking_sweeping_or_deleting(): void
    {
        $build = $this->aBuild('cancelled', $this->now->copy()->subDays(30));
        $failed = $this->aBuild('failed', $this->now->copy()->subDays(30));

        $marked = $this->collector()->mark(dryRun: true, now: $this->now);

        $this->assertSame(1, $marked['marked']);
        $this->assertSame(0, GcCandidate::query()->count(), 'a dry run wrote a candidate row');

        $this->assertSame(1, $this->collector()->discardFailed(dryRun: true)['discarded']);
        $this->assertNotSame([], $this->store->list($this->store->prefixFor($this->raw($failed))), 'a dry run deleted bytes');

        // Marked for real, then a dry-run sweep.
        $this->collector()->mark(now: $this->now);
        $swept = $this->collector()->sweep(dryRun: true, now: $this->now->copy()->addDays(2));

        $this->assertSame(1, $swept['swept']);
        $this->assertNull($swept['sweep'], 'a dry run claimed a sweep id');
        $this->assertNotSame([], $this->store->list($this->store->prefixFor($this->raw($build))), 'a dry run moved bytes');
        $this->assertSame('marked', GcCandidate::query()->where('build_id', $this->raw($build))->firstOrFail()->state);
    }

    /** §8.8.9: "Every deletion MUST be audited." */
    public function test_the_sweep_and_the_destruction_are_both_audited(): void
    {
        $build = $this->aBuild('cancelled', $this->now->copy()->subDays(30));

        $this->collector()->mark(now: $this->now);
        $this->collector()->sweep(now: $this->now->copy()->addDays(2));

        $swept = $this->auditEvent('artifact.swept');

        $this->assertSame('cancelled_build', $swept->reason_code);
        $this->assertSame(Uuid::toText($this->raw($build)), Uuid::toText((string) $swept->subject_id));
        $this->assertSame('build', $swept->subject_type);

        /** @var array{objects: int, bytes: int, grace_until: string} $payload */
        $payload = json_decode((string) $swept->payload, true);

        $this->assertGreaterThan(0, $payload['objects'], 'the audited sweep moved no objects');
        $this->assertGreaterThan(0, $payload['bytes']);
        $this->assertArrayHasKey('grace_until', $payload, 'the event does not say when the bytes become irrecoverable');

        $grace = GcCandidate::query()->firstOrFail()->grace_until;
        $this->assertNotNull($grace);

        $this->collector()->expire(now: $grace->copy()->addMinute());

        $destroyed = $this->auditEvent('artifact.quarantine_expired');

        $this->assertSame('cancelled_build', $destroyed->reason_code);
        $this->assertSame(Uuid::toText($this->raw($build)), Uuid::toText((string) $destroyed->subject_id));
    }

    /**
     * 🛑 RM-441: the ceiling is a night's work, not the oldest builds for ever.
     * Two live builds are older than the dead one and there is room for one.
     * Every night the same live ones used the allowance up and the disk filled.
     */
    public function test_a_night_reaches_past_the_builds_it_must_keep_and_never_repeats_itself(): void
    {
        $this->publishManifestNaming($this->aBuild('published', $this->now->copy()->subDays(90)));
        $this->pinMountTo($this->aBuild('published', $this->now->copy()->subDays(89)));
        $first = $this->aBuild('cancelled', $this->now->copy()->subDays(60));
        $second = $this->aBuild('cancelled', $this->now->copy()->subDays(59));
        $collector = app()->makeWith(GarbageCollector::class, ['ceiling' => 1]);
        $at = $this->now->copy();

        for ($night = 0; $night < 40; $night++) {
            $collector->mark(now: $at);
            $collector->sweep(now: $at);
            $collector->expire(now: $at);
            $at->addDay();
        }

        foreach ([$first, $second] as $build) {
            $this->assertNotNull($build->refresh()->artifacts_removed_at);
            $this->assertSame([], $this->store->list($this->store->prefixFor($this->raw($build))));
        }

        $this->assertSame(2, DB::table('audit_events')->where('organisation_id', $this->organisation->id)->where('action', 'artifact.swept')->count(), 'a build was collected twice');
        $this->assertSame(0, GcCandidate::query()->count());
    }

    /** Failed builds that stored nothing do not use up the allowance either. */
    public function test_failed_builds_that_stored_nothing_are_looked_at_once(): void
    {
        $empty = $this->aBuild('failed', $this->now->copy()->subDays(9));
        $this->store->deletePrefix($this->store->prefixFor($this->raw($empty)));
        $left = $this->aBuild('failed', $this->now->copy()->subDays(8));
        $collector = app()->makeWith(GarbageCollector::class, ['ceiling' => 1]);

        $this->assertSame(0, $collector->discardFailed()['discarded']);
        $this->assertSame(1, $collector->discardFailed()['discarded']);
        $this->assertSame([], $this->store->list($this->store->prefixFor($this->raw($left))));
    }

    /** 🛑 RM-445: a build marked failed while a version serves it keeps its files. */
    public function test_a_failed_build_that_is_being_served_is_not_discarded(): void
    {
        $served = $this->aBuild('failed', $this->now->copy()->subDays(3));
        $this->publishManifestNaming($served);

        $this->assertSame(0, $this->collector()->discardFailed()['discarded']);
        $this->assertSame(0, app(ArtifactReaper::class)->discardIfFailed($served));
        $this->assertNotSame([], $this->store->list($this->store->prefixFor($this->raw($served))));
        $this->assertSame(0, DB::table('audit_events')->where('organisation_id', $this->organisation->id)->count());
    }

    // ------------------------------------------------------------------ helpers

    private function collector(): GarbageCollector
    {
        // Resolved fresh per call, because each phase is a separate process in
        // production and must not carry a cached liveness snapshot across.
        return app(GarbageCollector::class);
    }

    /**
     * The audit row, read through the table: §8.22.1 makes `audit_events`
     * append-only with a database trigger and gives it no Eloquent model.
     *
     * @return object{subject_type: string, subject_id: string, reason_code: string, payload: string}
     */
    private function auditEvent(string $action): object
    {
        $event = DB::table('audit_events')->where('action', $action)->orderByDesc('id')->first();

        $this->assertNotNull($event, '§8.8.9: no '.$action.' event was written');

        /** @var object{subject_type: string, subject_id: string, reason_code: string, payload: string} $event */
        return $event;
    }
}
