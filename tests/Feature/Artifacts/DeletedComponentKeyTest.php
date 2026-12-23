<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Artifacts;

use App\Artifacts\Publisher;
use App\Auth\OrganisationContext;
use App\Composition\CompositionRefused;
use App\Composition\CompositionRejection;
use App\Models\Component;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectVersion;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * 🛑 RM-582 (§8.7.1): a deleted component still holds its key until the
 * purge, and publishing under that key failed with a 500 for thirty days.
 * The project's own is brought back; another project's is refused by name.
 */
final class DeletedComponentKeyTest extends TestCase
{
    use DatabaseTransactions;

    private Project $project;

    private ProjectVersion $version;

    protected function setUp(): void
    {
        parent::setUp();

        $context = app(OrganisationContext::class);
        $context->spanAllOrganisations();
        $organisation = Organisation::query()->create(['name' => 'Key Co', 'slug' => 'key-'.bin2hex(random_bytes(4))]);
        $context->for($organisation->id);

        $this->project = Project::query()->create(['slug' => 'key-'.bin2hex(random_bytes(3)), 'name' => 'Docs', 'visibility' => 'public']);
        $this->version = new ProjectVersion;
        $this->version->forceFill([
            'organisation_id' => $organisation->id, 'project_id' => $this->project->id,
            'slug' => 'latest', 'kind' => 'channel', 'language' => 'en', 'visibility' => 'public',
        ])->save();
    }

    protected function tearDown(): void
    {
        app(OrganisationContext::class)->forget();

        parent::tearDown();
    }

    public function test_the_projects_own_deleted_component_is_brought_back(): void
    {
        $deleted = $this->deletedComponent($this->project->id);

        $component = $this->degenerateComponent();

        $this->assertSame($deleted->id, $component->id);
        $this->assertFalse($component->refresh()->trashed());
    }

    public function test_another_projects_deleted_component_is_refused_by_name(): void
    {
        $other = Project::query()->create(['slug' => 'other-'.bin2hex(random_bytes(3)), 'name' => 'Other', 'visibility' => 'public']);
        $this->deletedComponent($other->id);

        try {
            $this->degenerateComponent();
            $this->fail('a deleted component of another project was adopted');
        } catch (CompositionRefused $refused) {
            $this->assertSame(CompositionRejection::ComponentKeyTaken, $refused->rejection);
        }
    }

    private function deletedComponent(string $canonicalProjectId): Component
    {
        $component = new Component;
        $component->forceFill([
            'organisation_id' => $this->project->organisation_id,
            'key' => $this->project->slug,
            'name' => 'Docs',
            'min_access' => 'public',
            'canonical_project_id' => $canonicalProjectId,
        ])->save();
        $component->delete();

        return $component;
    }

    private function degenerateComponent(): Component
    {
        $publisher = app(Publisher::class);

        /** @var Component */
        return (new \ReflectionMethod($publisher, 'degenerateComponentFor'))->invoke($publisher, $this->version, null, false);
    }
}
