<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Retention;

use App\Auth\OrganisationContext;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Models\ProjectVersionManifest;
use App\Retention\ManifestRevisions;
use App\Retention\RetentionSweep;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * §20.3's `manifest_revisions`: the last N of each version, and every older
 * one it serves or could roll back to (RM-293).
 */
final class ManifestRevisionsTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        app(OrganisationContext::class)->spanAllOrganisations();
        config()->set('retention.classes.manifest_revisions.revisions', 3);
    }

    public function test_only_the_last_revisions_of_a_version_are_kept(): void
    {
        $version = $this->version(revisions: 8, published: 8, previous: 7);

        $this->assertSame(5, $this->prune(dryRun: true));
        $this->assertSame(range(1, 8), $this->revisionsOf($version), 'a dry run deleted something');

        $this->assertSame(5, $this->prune());
        $this->assertSame([6, 7, 8], $this->revisionsOf($version));
        $this->assertSame(0, $this->prune(), 'a second run found something the first had kept');
    }

    /**
     * 🛑 §8.8.3, §8.8.5, §8.8.6: rolled back to revision 3 from 5, the version
     * serves 3, can still show 5, and its next rollback goes to 2.
     */
    public function test_what_a_version_serves_or_could_roll_back_to_outlives_the_count(): void
    {
        $version = $this->version(revisions: 12, published: 3, previous: 5);

        $this->assertSame(6, $this->prune());

        $this->assertSame([2, 3, 5, 10, 11, 12], $this->revisionsOf($version));
    }

    /** One version's revisions never count towards another's. */
    public function test_each_version_keeps_its_own(): void
    {
        $short = $this->version(revisions: 3, published: 3, previous: 2);
        $unpublished = $this->version(revisions: 4, published: null, previous: null);

        $this->assertSame(1, $this->prune());

        $this->assertSame([1, 2, 3], $this->revisionsOf($short));
        $this->assertSame([2, 3, 4], $this->revisionsOf($unpublished));
    }

    /** 🛑 The daily purge runs it, under the class §20.3 publishes. */
    public function test_the_daily_purge_sweeps_the_class(): void
    {
        $version = $this->version(revisions: 5, published: 5, previous: 4);

        $report = app(RetentionSweep::class)->run();

        $this->assertSame('manifest_revisions', $report['project_version_manifests']['class']);
        $this->assertFalse($report['project_version_manifests']['incomplete']);
        $this->assertSame([3, 4, 5], $this->revisionsOf($version));
    }

    private function prune(bool $dryRun = false): int
    {
        return app(ManifestRevisions::class)->prune($dryRun)['deleted'];
    }

    /** @return list<int> */
    private function revisionsOf(ProjectVersion $version): array
    {
        return array_values(array_map(
            static fn (mixed $revision): int => is_numeric($revision) ? (int) $revision : 0,
            DB::table('project_version_manifests')
                ->where('project_version_id', $version->id)
                ->orderBy('revision')
                ->pluck('revision')
                ->all(),
        ));
    }

    /** A version with this many revisions, pointing where a publish or a rollback left it. */
    private function version(int $revisions, ?int $published, ?int $previous): ProjectVersion
    {
        $slug = 'revisions-'.bin2hex(random_bytes(4));
        $organisation = Organisation::query()->create(['name' => 'Revisions', 'slug' => $slug]);
        $context = app(OrganisationContext::class);
        $context->for($organisation->id);

        $project = Project::query()->create(['name' => 'Revisions', 'slug' => $slug, 'visibility' => 'public']);
        $version = new ProjectVersion;
        $version->forceFill([
            'organisation_id' => $organisation->id,
            'project_id' => $project->id,
            'slug' => 'latest',
            'kind' => 'channel',
            'language' => 'en',
            'visibility' => 'public',
            'publish_mode' => ProjectVersion::defaultPublishModeFor('channel'),
        ])->save();

        $ids = [];

        foreach (range(1, $revisions) as $revision) {
            $manifest = new ProjectVersionManifest;
            $manifest->forceFill([
                'organisation_id' => $organisation->id,
                'project_version_id' => $version->id,
                'revision' => $revision,
                'mounts_json' => ['schema' => 'docup.version-manifest/2', 'mounts' => []],
            ])->save();
            $ids[$revision] = $manifest->id;
        }

        $version->forceFill([
            'published_manifest_id' => $published === null ? null : $ids[$published],
            'previous_manifest_id' => $previous === null ? null : $ids[$previous],
        ])->save();

        $context->spanAllOrganisations();

        return $version;
    }
}
