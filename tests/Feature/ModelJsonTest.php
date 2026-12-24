<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature;

use App\Auth\OrganisationContext;
use App\Models\ComponentVariable;
use App\Models\Organisation;
use App\Models\Project;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * 🛑 §9.1: a model with BINARY(16) keys turns into JSON.
 *
 * Only the primary key was taken out of the array, so a foreign key such as
 * organisation_id stayed raw bytes and toJson() failed on malformed UTF-8: a
 * model returned from a controller was a 500. ComponentVariable's own
 * toArray() skipped the trait altogether (RM-805, B34-5).
 */
final class ModelJsonTest extends TestCase
{
    use DatabaseTransactions;

    public function test_a_saved_project_turns_into_json_with_no_raw_id(): void
    {
        $context = app(OrganisationContext::class);
        $context->spanAllOrganisations();
        $organisation = Organisation::query()->create(['name' => 'Json Co', 'slug' => 'json-'.bin2hex(random_bytes(4))]);
        $context->for($organisation->id);
        $project = Project::query()->create(['slug' => 'json-'.bin2hex(random_bytes(3)), 'name' => 'Json', 'visibility' => 'public']);
        $context->forget();

        $decoded = json_decode($project->toJson(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame(Uuid::toText($project->id), $decoded['uuid']);
        $this->assertSame(Uuid::toText($organisation->id), $decoded['organisation_id']);
        $this->assertArrayNotHasKey('id', $decoded);
    }

    public function test_a_component_variable_turns_into_json_through_the_trait(): void
    {
        $variable = new ComponentVariable;
        $variable->forceFill([
            'id' => Uuid::v7(),
            'organisation_id' => Uuid::v7(),
            'component_id' => Uuid::v7(),
            'name' => 'API_BASE',
            'is_public' => true,
            'public_value' => 'https://api.example.test',
        ]);

        $decoded = json_decode($variable->toJson(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame(Uuid::toText($variable->id), $decoded['uuid']);
        $this->assertArrayNotHasKey('id', $decoded);
        $this->assertArrayNotHasKey('wrapped_key', $decoded, 'the sealed columns are still withheld');
    }
}
