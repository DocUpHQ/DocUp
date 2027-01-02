<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Composition;

use App\Api\Presenter;
use App\Auth\AccessLevel;
use App\Auth\OrganisationContext;
use App\Composition\Components;
use App\Composition\CompositionSummary;
use App\Composition\Mounts;
use App\Composition\MountSuggestions;
use App\Config\ConfigParser;
use App\Models\Build;
use App\Models\BuildRequest;
use App\Models\Component;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * RM-824: §8.4.8's `suggested_mount_path`, recorded and offered, never applied.
 *
 * The key was parsed and checked, and nothing used it. These hold that a
 * trusted build records it on its component, that the component's API
 * resource and the project page offer it beside a mount placed elsewhere,
 * that a fork's or a pull request's configuration cannot write it, and that
 * it moves no mount: the administrator's path stands.
 */
final class MountSuggestionsTest extends TestCase
{
    use DatabaseTransactions;

    private Organisation $organisation;

    private Project $project;

    private Component $component;

    protected function setUp(): void
    {
        parent::setUp();

        app(OrganisationContext::class)->spanAllOrganisations();
        $this->organisation = Organisation::query()->create([
            'name' => 'Suggest Co',
            'slug' => 'suggest-'.bin2hex(random_bytes(4)),
        ]);
        app(OrganisationContext::class)->for($this->organisation->id);

        $this->project = Project::query()->create([
            'slug' => 'proj-'.bin2hex(random_bytes(3)),
            'name' => 'Project',
            'visibility' => 'public',
        ]);
        $this->component = (new Components)->register(
            organisationId: $this->organisation->id,
            key: 'comp-'.bin2hex(random_bytes(3)),
            name: 'Component',
            minAccess: AccessLevel::Public,
        );
    }

    protected function tearDown(): void
    {
        app(OrganisationContext::class)->forget();

        parent::tearDown();
    }

    /** A trusted build records it; the API and the project page offer it; the mount stays where it was put. */
    public function test_a_trusted_build_records_the_suggestion_and_no_mount_moves(): void
    {
        $latest = $this->version('latest', 'channel');
        $mount = app(Mounts::class)->attach(version: $latest, component: $this->component, mountPath: '');

        $this->record($latest, fromFork: false, yaml: "suggested_mount_path: reference\n");

        $this->assertSame('reference', $this->component->refresh()->suggested_mount_path);
        $this->assertSame('reference', Presenter::component($this->component)['suggested_mount_path']);
        $this->assertSame('', $mount->refresh()->mount_path, '🛑 the administrator\'s path stands');

        $rows = (new CompositionSummary)->forProject($this->project);
        $this->assertSame(['reference'], array_column($rows, 'suggested_mount_path'), 'offered beside the mount placed elsewhere');

        $mount->forceFill(['mount_path' => 'reference'])->save();
        $this->assertSame([null], array_column((new CompositionSummary)->forProject($this->project), 'suggested_mount_path'), 'not offered where it already is');
    }

    /** A later trusted build that drops the key drops the suggestion. */
    public function test_a_build_without_the_key_clears_it(): void
    {
        $latest = $this->version('latest', 'channel');

        $this->record($latest, fromFork: false, yaml: "suggested_mount_path: reference\n");
        $this->record($latest, fromFork: false, yaml: "formats: []\n");

        $this->assertNull($this->component->refresh()->suggested_mount_path);
    }

    /** 🛑 §8.5.10: neither a fork nor a pull request writes what every administrator is shown. */
    public function test_an_untrusted_build_records_nothing(): void
    {
        $this->record($this->version('latest', 'channel'), fromFork: false, yaml: "suggested_mount_path: reference\n");

        $this->record($this->version('latest-fork', 'channel'), fromFork: true, yaml: "suggested_mount_path: evil\n");
        $this->record($this->version('pr-7', 'preview'), fromFork: false, yaml: "suggested_mount_path: also-evil\n");

        $this->assertSame('reference', $this->component->refresh()->suggested_mount_path);
    }

    private function record(ProjectVersion $version, bool $fromFork, string $yaml): void
    {
        $request = new BuildRequest;
        $request->forceFill([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'project_version_id' => $version->id,
            'component_id' => $this->component->id,
            'trigger' => 'webhook',
            'state' => 'queued',
            'payload_truncated' => false,
            'from_fork' => $fromFork,
        ])->save();

        // Only what the recorder reads: the build's component, request and version.
        $build = (new Build)->forceFill(['component_id' => $this->component->id]);
        $build->setRelation('buildRequest', $request->refresh());
        $build->setRelation('projectVersion', $version);

        app(MountSuggestions::class)->record($build, ConfigParser::parse("version: 2\n".$yaml, '.docup.yaml'));
    }

    private function version(string $slug, string $kind): ProjectVersion
    {
        $version = new ProjectVersion;
        $version->forceFill([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'project_id' => $this->project->id,
            'slug' => $slug,
            'kind' => $kind,
            'language' => 'en',
            'active' => true,
            'listed' => $kind !== 'preview',
            'published' => false,
            'visibility' => AccessLevel::Public->value,
        ])->save();

        return $version;
    }
}
