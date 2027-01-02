<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Access;

use App\Auth\OrganisationContext;
use App\Auth\Role;
use App\Auth\SessionStamps;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * §8.12.3's installation-wide and organisation-wide sign-in methods on the
 * dashboard (RM-411), with their group mappings (RM-817).
 */
final class SignInMethodsPageTest extends TestCase
{
    use DatabaseTransactions;

    private OrganisationContext $context;

    private Organisation $organisation;

    private Organisation $other;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Cache::flush();
        $this->context = app(OrganisationContext::class);
        $this->context->spanAllOrganisations();

        $this->organisation = Organisation::query()->create(['name' => 'Methods Co', 'slug' => 'methods-'.bin2hex(random_bytes(4))]);
        $this->other = Organisation::query()->create(['name' => 'Other Co', 'slug' => 'other-'.bin2hex(random_bytes(4))]);
        $this->context->for($this->organisation->id);
        $this->project = Project::query()->create(['slug' => 'methods-'.bin2hex(random_bytes(3)), 'name' => 'Methods', 'visibility' => 'members']);
    }

    protected function tearDown(): void
    {
        $this->context->forget();

        parent::tearDown();
    }

    /**
     * The ticket's check, first half: an identity-provider administrator makes
     * a header-trust method, installation-only (§8.12.17), on the dashboard.
     */
    public function test_an_identity_provider_administrator_sets_up_an_installation_method(): void
    {
        // §8.12.17: off until the installation names them, and then offered here.
        config(['docup.auth.permitted_types' => ['header_trust', 'ldap']]);
        $admin = $this->installationUser(Role::InstallationSecurityAdmin);

        $this->as($admin)->get('/installation/sign-in-methods')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('SignInMethods/Index')
                ->where('scope', 'installation')
                ->where('types', fn ($types): bool => in_array('header_trust', $types->all(), true) && in_array('ldap', $types->all(), true)));

        $this->as($admin)->post('/installation/sign-in-methods', ['type' => 'header_trust', 'name' => 'Gateway', 'config' => '{"subject_format":"email"}'])->assertSessionHasNoErrors();

        $row = DB::table('auth_provider_bindings')->where('name', 'Gateway')->first();
        $this->assertNotNull($row);
        $this->assertSame('installation', $row->scope_type);
        $this->assertNull($row->organisation_id);

        $this->as($admin)->patch('/installation/sign-in-methods/'.Uuid::toText($row->id), ['state' => 'verifying'])->assertSessionHasNoErrors();
        $this->assertSame('verifying', DB::table('auth_provider_bindings')->where('id', $row->id)->value('state'));
    }

    /** 🛑 Nobody else reaches the installation page: an organisation administrator gets a 404. */
    public function test_the_installation_page_is_an_identity_provider_administrators_alone(): void
    {
        $orgAdmin = $this->organisationUser(Role::OrgAdmin);

        $this->as($orgAdmin)->get('/installation/sign-in-methods')->assertNotFound();
        $this->as($orgAdmin)->post('/installation/sign-in-methods', ['type' => 'header_trust', 'name' => 'Sneaky'])->assertNotFound();
        $this->assertFalse(DB::table('auth_provider_bindings')->where('name', 'Sneaky')->exists());
    }

    /**
     * The ticket's check, second half: an organisation administrator makes an
     * organisation-wide password method, and it is listed on each project's
     * Access page, read-only, with a link here.
     */
    public function test_an_organisation_administrator_sets_up_a_method_every_project_sees(): void
    {
        $admin = $this->organisationUser(Role::OrgAdmin);
        $url = '/o/'.$this->organisation->slug.'/sign-in-methods';

        $this->as($admin)->get($url)->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('SignInMethods/Index')
                ->where('scope', 'organisation')
                ->where('types', fn ($types): bool => in_array('password', $types->all(), true) && ! in_array('ldap', $types->all(), true)));

        $this->as($admin)->post($url, [
            'type' => 'password',
            'name' => 'Partners',
            'password' => 'Correct-Horse-9',
            'password_confirmation' => 'Correct-Horse-9',
        ])->assertSessionHasNoErrors();

        $row = DB::table('auth_provider_bindings')->where('name', 'Partners')->first();
        $this->assertNotNull($row);
        $this->assertSame('organisation', $row->scope_type);
        $this->assertSame($this->organisation->id, $row->organisation_id);

        $this->as($admin)->get('/o/'.$this->organisation->slug.'/projects/'.$this->project->slug.'/access')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Projects/Access')
                ->where('inheritedBindings.0.name', 'Partners')
                ->where('inheritedBindings.0.scope', 'organisation')
                ->where('inheritedBindings.0.href', $url));
    }

    /** 🛑 Another organisation's method is not found here, and the installation's is not changed from an organisation. */
    public function test_a_method_from_another_scope_is_not_found(): void
    {
        $this->context->for($this->other->id);
        $theirs = $this->createBinding('organisation', $this->other->id, 'Theirs');
        $installation = $this->createBinding('installation', null, 'Everyone');
        $this->context->for($this->organisation->id);

        $admin = $this->organisationUser(Role::OrgAdmin);
        $url = '/o/'.$this->organisation->slug.'/sign-in-methods/';

        $this->as($admin)->delete($url.Uuid::toText($theirs))->assertNotFound();
        $this->as($admin)->delete($url.Uuid::toText($installation))->assertNotFound();
        $this->assertTrue(DB::table('auth_provider_bindings')->where('id', $theirs)->exists());
        $this->assertTrue(DB::table('auth_provider_bindings')->where('id', $installation)->exists());
    }

    /** RM-817: an installation-wide method's reader group names its organisation; an organisation's maps for itself. */
    public function test_group_mappings_are_made_for_one_organisation(): void
    {
        $installation = $this->createBinding('installation', null, 'Directory');
        $security = $this->installationUser(Role::InstallationSecurityAdmin);
        $url = '/installation/sign-in-methods/'.Uuid::toText($installation).'/group-mappings';

        $this->as($security)->post($url, ['provider_group' => 'staff', 'reader_group' => 'staff'])->assertSessionHasErrors('organisation_id');
        $this->as($security)->post($url, ['provider_group' => 'staff', 'reader_group' => 'staff', 'organisation_id' => Uuid::toText($this->organisation->id)])->assertSessionHasNoErrors();
        $this->assertSame($this->organisation->id, DB::table('provider_group_mappings')->where('binding_id', $installation)->value('organisation_id'));

        $own = $this->createBinding('organisation', $this->organisation->id, 'Own');
        $admin = $this->organisationUser(Role::OrgAdmin);
        $ownUrl = '/o/'.$this->organisation->slug.'/sign-in-methods/'.Uuid::toText($own).'/group-mappings';

        $this->as($admin)->post($ownUrl, ['provider_group' => 'eng', 'reader_group' => 'eng', 'organisation_id' => Uuid::toText($this->other->id)])->assertSessionHasErrors('organisation_id');
        $this->as($admin)->post($ownUrl, ['provider_group' => 'eng', 'reader_group' => 'eng'])->assertSessionHasNoErrors();

        $mapping = (string) DB::table('provider_group_mappings')->where('binding_id', $own)->value('id');
        $this->as($admin)->delete($ownUrl.'/'.Uuid::toText($mapping))->assertSessionHasNoErrors();
        $this->assertFalse(DB::table('provider_group_mappings')->where('id', $mapping)->exists());
    }

    private function createBinding(string $scope, ?string $organisationId, string $name): string
    {
        $id = Uuid::v7();

        DB::table('auth_provider_bindings')->insert([
            'id' => $id,
            'organisation_id' => $organisationId,
            'scope_type' => $scope,
            'scope_id' => $organisationId,
            'type' => 'portal_session',
            'name' => $name,
            'state' => 'draft',
            'config' => '{}',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $id;
    }

    private function as(User $user): static
    {
        return $this->actingAs($user)->withSession(SessionStamps::fresh());
    }

    private function organisationUser(Role $role): User
    {
        $user = User::factory()->create();
        DB::table('role_assignments')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'subject_type' => 'user',
            'subject_id' => $user->id,
            'role' => $role->value,
            'scope_type' => 'organisation',
            'scope_id' => $this->organisation->id,
            'source' => 'manual',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $user;
    }

    private function installationUser(Role $role): User
    {
        $user = User::factory()->create();
        DB::table('role_assignments')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => null,
            'subject_type' => 'user',
            'subject_id' => $user->id,
            'role' => $role->value,
            'scope_type' => 'installation',
            'scope_id' => null,
            'source' => 'manual',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $user;
    }
}
