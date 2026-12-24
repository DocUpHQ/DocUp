<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Operations;

use App\Auth\OrganisationContext;
use App\Models\Organisation;
use App\Models\Project;
use App\Readers\Grants\Grant;
use App\Support\Invalidation;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 🛑 §15.2, §10.8, §8.12.15: a restore moves every epoch past the timeline it
 * replaced.
 *
 * It wrote back the epochs the backup held, lower than the live ones, so a
 * reader grant minted before the restore carried a higher epoch than any the
 * restored rows reached for a while: the verifier, which refuses only a grant
 * BELOW the current epoch, let a reader revoked after the restore keep reading
 * (RM-804, B32-0). The restore itself is the operations drill; this is the
 * arithmetic it now runs, against rows rewound as the dump rewinds them.
 */
final class RestoreEpochsTest extends TestCase
{
    use DatabaseTransactions;

    public function test_a_restored_project_is_ahead_of_every_grant_minted_before_the_restore(): void
    {
        $context = app(OrganisationContext::class);
        $context->spanAllOrganisations();

        $organisation = Organisation::query()->create(['name' => 'Restored', 'slug' => 'restored-'.bin2hex(random_bytes(4))]);
        $context->for($organisation->id);
        $project = Project::query()->create(['slug' => 'r-'.bin2hex(random_bytes(3)), 'name' => 'Restored', 'visibility' => 'members']);
        $context->forget();

        // The live timeline: a grant is minted at these epochs.
        DB::table('projects')->where('id', $project->id)->update(['authz_epoch' => 30, 'identity_epoch' => 5, 'permission_epoch' => 2]);
        $minted = Grant::combinedEpoch(30, 5, 2);

        $floors = Invalidation::restoreFloors();

        // The dump writes back the backup's lower values.
        DB::table('projects')->where('id', $project->id)->update(['authz_epoch' => 20, 'identity_epoch' => 5, 'permission_epoch' => 2]);

        Invalidation::advancePastRestore($floors);

        /** @var object{authz_epoch: int|string, identity_epoch: int|string, permission_epoch: int|string, routing_epoch: int|string} $row */
        $row = DB::table('projects')->where('id', $project->id)->first(['authz_epoch', 'identity_epoch', 'permission_epoch', 'routing_epoch']);

        $restored = Grant::combinedEpoch((int) $row->authz_epoch, (int) $row->identity_epoch, (int) $row->permission_epoch);

        $this->assertGreaterThan($minted, $restored, 'a grant from before the restore would still verify');
        $this->assertGreaterThan(30, (int) $row->authz_epoch, 'a policy cached under an old epoch could be read again');
        $this->assertGreaterThanOrEqual(Invalidation::RESTORE_STEP, (int) $row->routing_epoch);
    }
}
