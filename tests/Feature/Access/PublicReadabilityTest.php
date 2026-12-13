<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Access;

use App\Access\ComponentCeiling;
use App\Access\PublicReadability;
use App\Auth\AccessLevel;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * 🛑 RM-212: a derived surface asks the kernel under the policy's own
 * generation, as the serving path does.
 *
 * `authz_epoch` moves on every change to who may read and
 * `policy_generation` only on a policy or rule write (§10.8), so after a
 * visibility change they differ. `PublicReadability` passed the epoch until
 * Phase 40. Nothing it decides today reads the value, which is why the test
 * reads the request rather than a decision: a decision would pass either way.
 */
final class PublicReadabilityTest extends TestCase
{
    use DatabaseTransactions;

    public function test_the_request_names_the_policy_generation_and_follows_a_policy_write(): void
    {
        $project = new Project;
        $project->forceFill([
            'id' => Uuid::v7(),
            'slug' => 'manual',
            'name' => 'Manual',
            'visibility' => AccessLevel::Public->value,
            // As they stand after a visibility change: the epoch moved alone.
            'authz_epoch' => 7,
            'policy_generation' => 3,
        ]);

        $version = new ProjectVersion;
        $version->forceFill([
            'id' => Uuid::v7(),
            'slug' => 'latest',
            'language' => 'en',
            'visibility' => AccessLevel::Public->value,
        ]);

        $readability = new PublicReadability;

        $this->assertSame(
            3,
            $readability->requestFor($project, $version, ComponentCeiling::none())->policyGeneration,
            '🛑 RM-212: the derived surface asked under the authorisation epoch, not the policy generation',
        );

        // A policy write moves the generation; the request follows it.
        $project->forceFill(['policy_generation' => 4]);

        $this->assertSame(4, $readability->requestFor($project, $version, ComponentCeiling::none())->policyGeneration);

        // And the decision itself is unchanged: an open project is readable.
        $this->assertTrue($readability->anonymousMayRead($project, $version, ComponentCeiling::none()));
    }
}
