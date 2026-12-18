<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Organisations;

use App\Auth\Exceptions\RoleGrantRefused;
use App\Auth\InstallationOwners;
use App\Auth\OrganisationContext;
use App\Auth\Role;
use App\Models\Organisation;
use App\Models\User;
use App\Organisations\OrganisationFounding;
use App\Organisations\OrganisationRefused;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 🛑 An organisation and its first administrator, together or not at all
 * (§8.2.1, §12.1; RM-321).
 *
 * Every surface that creates an organisation goes through
 * {@see OrganisationFounding}: the dashboard, the session API and the CLI.
 * The session API used to create the organisation alone, which left an
 * owner holding an organisation nobody could enter.
 */
final class OrganisationFoundingTest extends TestCase
{
    use DatabaseTransactions;

    protected function tearDown(): void
    {
        app(OrganisationContext::class)->forget();

        parent::tearDown();
    }

    /** The administrator is seated, and the founder may name somebody else. */
    public function test_the_named_person_becomes_its_administrator(): void
    {
        $owner = $this->owner();
        $other = User::factory()->create();

        $organisation = app(OrganisationFounding::class)->found($owner, $other, 'f-'.bin2hex(random_bytes(3)), 'Founded');

        $this->assertSame([[$other->id, Role::OrgAdmin->value]], $this->roles($organisation));
        $this->assertNull(app(OrganisationContext::class)->current());
    }

    /** 🛑 A refused grant leaves no organisation behind. */
    public function test_a_refused_grant_creates_nothing(): void
    {
        $nobody = User::factory()->create();
        $slug = 'g-'.bin2hex(random_bytes(3));

        try {
            app(OrganisationFounding::class)->found($nobody, $nobody, $slug, 'Never');
            $this->fail('somebody without installation.organisation.create founded an organisation');
        } catch (RoleGrantRefused $refused) {
            $this->assertSame('role.may_not_grant', $refused->identifier());
        }

        $this->assertNull($this->find($slug));
    }

    /** A refused slug creates nothing and seats nobody. */
    public function test_a_refused_slug_creates_nothing(): void
    {
        $before = DB::table('role_assignments')->count();

        $this->expectException(OrganisationRefused::class);

        try {
            app(OrganisationFounding::class)->found($this->owner(), $this->owner(), 'Not A Slug', 'Bad');
        } finally {
            $this->assertSame($before + 2, DB::table('role_assignments')->count(), 'only the two owner grants this test made');
        }
    }

    /** 🛑 The session API seats its caller too, so the organisation it answers with is one they can enter. */
    public function test_the_session_api_makes_its_caller_the_administrator(): void
    {
        $owner = $this->owner();
        $slug = 'api-'.bin2hex(random_bytes(3));

        $id = $this->actingAs($owner)
            ->postJson('/api/v3/organisations', ['slug' => $slug, 'name' => 'By API'])
            ->assertCreated()
            ->json('data.id');

        $this->assertIsString($id);
        $organisation = $this->find($slug);
        $this->assertInstanceOf(Organisation::class, $organisation);
        $this->assertSame($id, Uuid::toText($organisation->id));
        $this->assertSame([[$owner->id, Role::OrgAdmin->value]], $this->roles($organisation));

        $this->actingAs($owner)->get('/o/'.$slug)->assertOk();
    }

    private function owner(): User
    {
        $owner = User::factory()->create();
        app(InstallationOwners::class)->grant($owner, 'test');

        return $owner;
    }

    /** @return list<array{0: string, 1: string}> */
    private function roles(Organisation $organisation): array
    {
        return array_values(DB::table('role_assignments')
            ->where('organisation_id', $organisation->id)
            ->get(['subject_id', 'role'])
            ->map(static fn (object $row): array => [(string) $row->subject_id, (string) $row->role])
            ->all());
    }

    private function find(string $slug): ?Organisation
    {
        $context = app(OrganisationContext::class);
        $context->spanAllOrganisations();

        try {
            return Organisation::query()->where('slug', $slug)->first();
        } finally {
            $context->forget();
        }
    }
}
