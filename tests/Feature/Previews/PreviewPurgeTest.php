<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Previews;

use App\Artifacts\ArtifactStore;
use App\Artifacts\FilesystemArtifactStore;
use App\Auth\AccessLevel;
use App\Auth\OrganisationContext;
use App\Models\Build;
use App\Models\Component;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Models\VersionPreview;
use App\Previews\PreviewPurge;
use App\Previews\PreviewVersions;
use App\Support\Uuid;
use App\Versions\VersionOperations;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\PendingCommand;
use Tests\TestCase;

/**
 * §8.20.4: "Previews MUST expire after the pull request closes, with
 * artifacts deleted 7 days later."
 *
 * 🛑 The deadline was written by {@see PreviewVersions::close()} from the
 * first commit of this phase and **nothing read it**. A column holding a
 * date that no code compares against is a retention promise in the shape of
 * a schema, and §20.3 publishes this one as a number a tenant can hold the
 * installation to.
 */
final class PreviewPurgeTest extends TestCase
{
    use DatabaseTransactions;

    private Organisation $organisation;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();

        /*
         * 🛑 A faked disk, as every artifact-touching test uses — and this
         * test was written without it, passed locally, and failed CI with
         * `Unable to create a directory at /var/lib/docup/artifacts`.
         * `VersionLifecycleTest` already carries the same comment from the
         * same failure: the configured root is a path the application
         * container happens to have and a bare CI runner does not.
         * Recorded twice because reading it once was not enough.
         */
        Storage::fake('artifacts');

        app(OrganisationContext::class)->spanAllOrganisations();

        $this->organisation = Organisation::query()->create([
            'name' => 'Purge Co',
            'slug' => 'purge-'.bin2hex(random_bytes(4)),
        ]);

        app(OrganisationContext::class)->for($this->organisation->id);

        $this->project = Project::query()->create([
            'slug' => 'docs-'.bin2hex(random_bytes(3)),
            'name' => 'Docs',
            'visibility' => 'public',
        ]);
    }

    protected function tearDown(): void
    {
        app(OrganisationContext::class)->forget();

        parent::tearDown();
    }

    /** 🛑 Seven days exactly: on day six nothing is purged. */
    public function test_a_preview_closed_six_days_ago_is_left_alone(): void
    {
        $preview = $this->closedPreview(Carbon::now()->subDays(6));

        $purged = app(PreviewPurge::class)->sweep();

        self::assertSame([], $purged);
        self::assertNull($preview->fresh()?->artifacts_purged_at);
    }

    /** 🛑 And on day eight it is. */
    public function test_a_preview_past_its_deadline_is_purged(): void
    {
        $preview = $this->closedPreview(Carbon::now()->subDays(8));
        $version = $preview->version;

        self::assertInstanceOf(ProjectVersion::class, $version);

        $purged = app(PreviewPurge::class)->sweep();

        self::assertCount(1, $purged);
        self::assertSame($preview->id, $purged[0]->id);
        self::assertNotNull($preview->fresh()?->artifacts_purged_at);

        /*
         * 🛑 `wiped_at` is what proves the artifacts went through §8.8.2's
         * one write path rather than being deleted beside it — this test
         * asserts the seam, not a flag it set itself.
         */
        self::assertNotNull($version->fresh()?->wiped_at);
    }

    /**
     * 🛑 The row survives the purge.
     *
     * §8.20.4 asks for the artifacts. Deleting the version would cascade
     * `version_previews` away through its foreign key, and with it the
     * record that this pull request ever had a preview — which the audit
     * trail references by id.
     */
    public function test_the_preview_record_survives_its_artifacts(): void
    {
        $preview = $this->closedPreview(Carbon::now()->subDays(8));

        app(PreviewPurge::class)->sweep();

        $fresh = $preview->fresh();

        self::assertInstanceOf(VersionPreview::class, $fresh);
        self::assertSame(41, $fresh->number);
        self::assertNotNull(ProjectVersion::query()->find($fresh->project_version_id));
    }

    /** A second sweep does not purge the same preview again. */
    public function test_a_purged_preview_is_not_swept_twice(): void
    {
        $this->closedPreview(Carbon::now()->subDays(8));

        self::assertCount(1, app(PreviewPurge::class)->sweep());
        self::assertSame([], app(PreviewPurge::class)->sweep());
    }

    /**
     * 🛑 An open preview is never purged, whatever its dates say.
     *
     * `rePoint()` clears both fields on a reopen, so a reopened pull request
     * has no deadline — but a row that somehow carried one while open must
     * not have its artifacts discarded underneath a reviewer who is reading
     * them.
     */
    public function test_an_open_preview_is_never_purged(): void
    {
        $preview = $this->closedPreview(Carbon::now()->subDays(8));

        $preview->forceFill(['state' => 'open'])->save();

        self::assertSame([], app(PreviewPurge::class)->sweep());
        self::assertNull($preview->fresh()?->artifacts_purged_at);
    }

    /**
     * 🛑 A preview whose version has been soft-deleted is still marked.
     *
     * Leaving `artifacts_purged_at` null would put it back in every
     * subsequent sweep for ever. The marker records that the deadline was
     * honoured, not that bytes were found.
     *
     * 🛑 **Soft-deleted, and this test first used `forceDelete()` — which
     * proves nothing.** `version_previews.project_version_id` is
     * `cascadeOnDelete`, so a hard delete takes the preview row with it and
     * the sweep correctly finds nothing. The reachable state is the soft
     * delete: §8.6.15's `delete_version` rule, or an operator, leaves the
     * version row trashed and the preview row intact, and the relation then
     * reads null.
     */
    public function test_a_preview_whose_version_vanished_is_still_marked(): void
    {
        $preview = $this->closedPreview(Carbon::now()->subDays(8));

        ProjectVersion::query()->where('id', $preview->project_version_id)->delete();

        self::assertCount(1, app(PreviewPurge::class)->sweep());
        self::assertNotNull($preview->fresh()?->artifacts_purged_at);
    }

    /**
     * 🛑 The sweep spans organisations.
     *
     * A sweep that ran inside one tenant's context would honour one tenant's
     * retention. §8.2.1's context throws rather than defaulting, so the
     * symptom would be an exception on a schedule — or, worse, a run that
     * quietly covered whichever organisation happened to be current.
     */
    public function test_the_sweep_covers_every_organisation(): void
    {
        $mine = $this->closedPreview(Carbon::now()->subDays(8));

        $other = Organisation::query()->create([
            'name' => 'Other Co',
            'slug' => 'other-'.bin2hex(random_bytes(4)),
        ]);

        app(OrganisationContext::class)->for($other->id);

        $theirProject = Project::query()->create([
            'slug' => 'theirs-'.bin2hex(random_bytes(3)),
            'name' => 'Theirs',
            'visibility' => 'public',
        ]);

        $theirs = $this->closedPreview(
            Carbon::now()->subDays(8),
            organisation: $other,
            project: $theirProject,
        );

        app(OrganisationContext::class)->for($this->organisation->id);

        $purged = app(PreviewPurge::class)->sweep();

        $ids = array_map(static fn (VersionPreview $p): string => $p->id, $purged);

        self::assertContains($mine->id, $ids);
        self::assertContains($theirs->id, $ids, 'a sweep that misses a tenant misses its retention');
    }

    /** The command reports what it did, including when it did nothing. */
    /**
     * 🛑 One preview that cannot be purged does not stop the rest. The sweep
     * ended at the first failure, and every night began with the same row
     * (RM-792, B18-14). The failure is reported and the command fails.
     */
    public function test_a_preview_that_cannot_be_purged_does_not_stop_the_next(): void
    {
        $stuck = $this->closedPreview(Carbon::now()->subDays(9));
        $other = Project::query()->create(['slug' => 'more-'.bin2hex(random_bytes(3)), 'name' => 'More', 'visibility' => 'public']);
        $next = $this->closedPreview(Carbon::now()->subDays(8), project: $other);

        $stuckBuild = (string) Build::query()->where('project_version_id', $stuck->project_version_id)->value('id');

        $this->app->instance(ArtifactStore::class, new class('artifacts', $stuckBuild) extends FilesystemArtifactStore
        {
            public function __construct(string $disk, private readonly string $refuse)
            {
                parent::__construct($disk);
            }

            public function driver(): string
            {
                return 'local';
            }

            public function deletePrefix(string $prefix): void
            {
                if ($prefix === $this->prefixFor($this->refuse)) {
                    throw new \RuntimeException('permission denied');
                }

                parent::deletePrefix($prefix);
            }

            protected function enforceImmutability(string $key): void {}
        });

        $result = app(PreviewPurge::class)->sweepReporting();

        self::assertSame([$next->id], array_map(static fn (VersionPreview $preview): string => $preview->id, $result['purged']));
        self::assertCount(1, $result['failed']);
        self::assertSame($stuck->id, $result['failed'][0]['preview']->id);
        self::assertSame('permission denied', $result['failed'][0]['error']);
        self::assertNull($stuck->fresh()?->artifacts_purged_at, 'a failed purge was marked done');

        /** @var PendingCommand $command */
        $command = $this->artisan('docup:previews:purge');
        $command->expectsOutputToContain('could not be purged: permission denied')->assertFailed();
    }

    /**
     * 🛑 An open preview with no delivery for the idle window is closed, and
     * its purge window starts. One whose `closed` delivery was missed stayed
     * public for ever (RM-792, B18-15). One with a recent delivery is left.
     */
    public function test_an_idle_open_preview_is_closed(): void
    {
        $idle = $this->closedPreview(Carbon::now()->subDays(40));
        $busy = $this->closedPreview(Carbon::now()->subDays(40), project: Project::query()->create(['slug' => 'busy-'.bin2hex(random_bytes(3)), 'name' => 'Busy', 'visibility' => 'public']));

        foreach ([[$idle, 31], [$busy, 2]] as [$preview, $daysAgo]) {
            DB::table('version_previews')->where('id', $preview->id)->update([
                'state' => 'open', 'closed_at' => null, 'artifacts_purge_after' => null, 'updated_at' => Carbon::now()->subDays($daysAgo),
            ]);
        }

        $closed = app(PreviewPurge::class)->closeIdle();

        self::assertSame([$idle->id], array_map(static fn (VersionPreview $preview): string => $preview->id, $closed));
        self::assertSame('closed', $idle->refresh()->state);
        self::assertNotNull($idle->refresh()->artifacts_purge_after);
        self::assertSame('open', $busy->refresh()->state);
    }

    public function test_the_command_reports_an_empty_sweep(): void
    {
        /** @var PendingCommand $command */
        $command = $this->artisan('docup:previews:purge');

        $command
            ->expectsOutputToContain('0 previews purged')
            ->assertSuccessful();
    }

    /**
     * A closed preview with one build whose artifacts exist.
     *
     * What the assertions read is `wiped_at`, which only
     * `VersionOperations::wipe()` writes — so the seam is asserted rather
     * than the bytes, and the test needs no fixture archive on the faked
     * disk.
     */
    private function closedPreview(
        Carbon $closedAt,
        ?Organisation $organisation = null,
        ?Project $project = null,
    ): VersionPreview {
        $organisation ??= $this->organisation;
        $project ??= $this->project;

        $base = new ProjectVersion;
        $base->forceFill([
            'id' => Uuid::v7(),
            'organisation_id' => $organisation->id,
            'project_id' => $project->id,
            'slug' => 'main',
            'kind' => 'channel',
            'language' => 'en',
            'active' => true,
            'listed' => true,
            'published' => false,
            'visibility' => AccessLevel::Public->value,
            'ref_name' => 'main',
            'ref_kind' => 'branch',
            'ref_commit_sha' => str_repeat('0', 40),
        ])->save();

        $version = new ProjectVersion;
        $version->forceFill([
            'id' => Uuid::v7(),
            'organisation_id' => $organisation->id,
            'project_id' => $project->id,
            'slug' => 'pr-41',
            'kind' => 'preview',
            'language' => 'en',
            'active' => false,
            'listed' => false,
            'published' => false,
            'visibility' => AccessLevel::Public->value,
            'ref_name' => 'feature/login',
            'ref_kind' => 'branch',
            'ref_commit_sha' => str_repeat('a', 40),
        ])->save();

        $component = new Component;
        $component->forceFill([
            'id' => Uuid::v7(),
            'organisation_id' => $organisation->id,
            'key' => 'docs-'.bin2hex(random_bytes(3)),
            'name' => 'Docs',
            'min_access' => AccessLevel::Public->value,
        ])->save();

        $build = new Build;
        $build->forceFill([
            'id' => Uuid::v7(),
            'organisation_id' => $organisation->id,
            'component_id' => $component->id,
            'project_version_id' => $version->id,
            'content_key' => hash('sha256', $version->id),
            'state' => 'success_unpublished',
            'kind' => 'preview',
            'log_capped' => false,
            'finished_at' => now(),
        ])->save();

        $preview = new VersionPreview;
        $preview->forceFill([
            'id' => Uuid::v7(),
            'organisation_id' => $organisation->id,
            'project_id' => $project->id,
            'project_version_id' => $version->id,
            'base_version_id' => $base->id,
            'provider' => 'github',
            'repository_full_name' => 'docup/docs',
            'number' => 41,
            'head_ref' => 'feature/login',
            'head_sha' => str_repeat('a', 40),
            'from_fork' => false,
            'state' => 'closed',
            'closed_at' => $closedAt,
            'artifacts_purge_after' => $closedAt->copy()->addDays(PreviewVersions::ARTIFACT_DAYS),
        ])->save();

        return $preview;
    }
}
