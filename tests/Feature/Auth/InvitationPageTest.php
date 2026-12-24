<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Auth\Invitations;
use App\Auth\OrganisationContext;
use App\Auth\Role;
use App\Auth\Scope;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * 🛑 §9.5.2: the invitation page names the role in words, in the reader's
 * language, and the project a project role is on.
 *
 * It sent the code, so somebody new to DocUp read "invited to Acme as
 * project_writer", in French too (RM-806, B38-11).
 */
final class InvitationPageTest extends TestCase
{
    use DatabaseTransactions;

    public function test_the_role_is_named_in_words_with_its_project(): void
    {
        $context = app(OrganisationContext::class);
        $context->spanAllOrganisations();

        $organisation = Organisation::query()->create(['name' => 'Acme', 'slug' => 'acme-'.bin2hex(random_bytes(3))]);
        $inviter = User::factory()->create();
        DB::table('role_assignments')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => $organisation->id,
            'subject_type' => 'user',
            'subject_id' => $inviter->id,
            'role' => Role::OrgAdmin->value,
            'scope_type' => 'organisation',
            'scope_id' => $organisation->id,
            'source' => 'manual',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $context->for($organisation->id);
        $project = Project::query()->create(['slug' => 'handbook', 'name' => 'Handbook', 'visibility' => 'public']);
        [, $code] = app(Invitations::class)->issue($organisation, 'new-'.bin2hex(random_bytes(3)).'@example.test', Role::ProjectWriter, $inviter, Scope::Project, $project->id);
        [, $member] = app(Invitations::class)->issue($organisation, 'member-'.bin2hex(random_bytes(3)).'@example.test', Role::OrgMember, $inviter);
        $context->forget();

        $this->get('/invitations/'.$code.'?locale=en')
            ->assertOk()
            ->assertInertia(static fn (AssertableInertia $page) => $page->where('role', 'Writer on Handbook'));

        $this->get('/invitations/'.$code.'?locale=fr')
            ->assertOk()
            ->assertInertia(static fn (AssertableInertia $page) => $page->where('role', 'Rédacteur sur Handbook'));

        $this->get('/invitations/'.$member.'?locale=en')
            ->assertOk()
            ->assertInertia(static fn (AssertableInertia $page) => $page->where('role', 'Member'));
    }
}
