<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Providers;

use App\Auth\ApiTokens;
use App\Auth\Capability;
use App\Auth\OrganisationContext;
use App\Auth\Providers\Bindings;
use App\Auth\Role;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\PendingCommand;
use Tests\TestCase;

/**
 * RM-372: bindings at §8.12.3's installation and organisation scopes.
 *
 * Every path that created a binding said `project`, and §8.12.17 allows LDAP,
 * mTLS and header trust at installation scope only, so none of the three could
 * be set up at all, and no organisation could sign its readers in to every
 * project with one identity provider. These hold that the command creates and
 * manages a binding at each scope, that the API manages an organisation's own,
 * and that each scope's routes reach that scope's bindings and no other's.
 */
final class BindingScopesTest extends TestCase
{
    use DatabaseTransactions;

    private OrganisationContext $context;

    private Organisation $organisation;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        // §8.12.4: header trust is off until the installation names it, so the list names it.
        Config::set('docup.auth.permitted_types', ['header_trust', 'password', 'shared_link']);
        $this->context = app(OrganisationContext::class);
        $this->context->spanAllOrganisations();

        $this->organisation = Organisation::query()->create([
            'name' => 'Scopes Co',
            'slug' => 'scopes-'.bin2hex(random_bytes(4)),
        ]);
        $this->context->for($this->organisation->id);
        $this->project = Project::query()->create(['slug' => 'scoped-'.bin2hex(random_bytes(3)), 'name' => 'Scoped', 'visibility' => 'members']);
        $this->context->forget();
    }

    protected function tearDown(): void
    {
        $this->context->forget();

        parent::tearDown();
    }

    /**
     * 🛑 A driver only the installation may have is created at installation
     * scope, and the lifecycle commands manage it, though it belongs to no
     * organisation. They refused it outright before.
     */
    public function test_the_command_creates_and_manages_an_installation_binding(): void
    {
        $this->auth('create', ['project' => 'installation', 'type' => 'header_trust', 'name' => 'Proxy', '--scope' => 'installation', '--config' => ['subject_format=email']])
            ->assertSuccessful();

        $row = DB::table('auth_provider_bindings')->where('name', 'Proxy')->sole();
        $this->assertSame('installation', $row->scope_type);
        $this->assertNull($row->scope_id);
        $this->assertNull($row->organisation_id);

        $id = Uuid::toText((string) $row->id);
        $this->auth('transition', ['binding' => $id, 'state' => 'verifying'])->assertSuccessful();
        $this->assertSame('verifying', DB::table('auth_provider_bindings')->where('id', $row->id)->value('state'));

        $this->auth('delete', ['binding' => $id])->assertSuccessful();
        $this->assertFalse(DB::table('auth_provider_bindings')->where('id', $row->id)->exists());
    }

    /** The widest scope is never chosen by accident: it takes the word installation where the project goes. */
    public function test_installation_scope_needs_the_word_installation(): void
    {
        $this->auth('create', ['project' => $this->project->slug, 'type' => 'header_trust', 'name' => 'Proxy', '--scope' => 'installation', '--config' => ['subject_format=email']])
            ->assertFailed();
        $this->auth('create', ['project' => 'installation', 'type' => 'header_trust', 'name' => 'Proxy', '--scope' => 'everywhere'])
            ->assertExitCode(2);

        $this->assertFalse(DB::table('auth_provider_bindings')->where('name', 'Proxy')->exists());
    }

    /** 🛑 §8.12.17 still holds: header trust is refused below installation scope. */
    public function test_an_installation_only_driver_is_still_refused_at_a_narrower_scope(): void
    {
        $this->auth('create', ['project' => $this->project->slug, 'type' => 'header_trust', 'name' => 'Proxy', '--config' => ['subject_format=email']])
            ->assertFailed();
        $this->auth('create', ['project' => $this->organisation->slug, 'type' => 'header_trust', 'name' => 'Proxy', '--scope' => 'organisation', '--config' => ['subject_format=email']])
            ->assertFailed();

        $this->assertFalse(DB::table('auth_provider_bindings')->where('name', 'Proxy')->exists());
    }

    /** The command creates an organisation-wide binding, and serving offers it to the organisation's projects. */
    public function test_the_command_creates_an_organisation_binding_its_projects_use(): void
    {
        $this->auth('create', ['project' => $this->organisation->slug, 'type' => 'password', 'name' => 'Everyone', '--scope' => 'organisation'])
            ->assertSuccessful();

        $row = DB::table('auth_provider_bindings')->where('name', 'Everyone')->sole();
        $this->assertSame('organisation', $row->scope_type);
        $this->assertSame($this->organisation->id, $row->scope_id);
        $this->assertSame($this->organisation->id, $row->organisation_id);

        // A draft is offered to nobody, so it is put into service first (RM-438).
        DB::table('auth_provider_bindings')->where('id', $row->id)->update(['state' => 'active']);

        $offered = array_map(
            static fn (array $binding): mixed => $binding['id'] ?? null,
            app(Bindings::class)->forProject($this->project->id, $this->organisation->id, 1),
        );
        $this->assertContains((string) $row->id, $offered, 'an organisation-wide binding applies to its projects');

        // §8.24.8: an active one is also how the organisation's people sign an AI application in.
        $this->assertSame(['Everyone'], array_column(app(Bindings::class)->forAgents($this->organisation->id), 'name'));
    }

    /** 🛑 The API manages the organisation's own bindings under `organisation.update`, through the shared lifecycle routes. */
    public function test_the_api_manages_an_organisations_own_bindings(): void
    {
        $token = $this->token([Capability::OrganisationView, Capability::OrganisationUpdate]);

        $id = (string) $this->withToken($token)->postJson('/api/v3/organisation/bindings', [
            'type' => 'shared_link',
            'name' => 'Partners',
        ])->assertCreated()->json('data.id');

        $this->withToken($token)->getJson('/api/v3/organisation/bindings')
            ->assertOk()
            ->assertJsonPath('data.0.id', $id);
        $this->withToken($token)->getJson('/api/v3/organisation/bindings/'.$id)->assertOk();
        $this->withToken($token)->postJson('/api/v3/organisation/bindings/'.$id.'/transition', ['state' => 'verifying'])
            ->assertOk()
            ->assertJsonPath('data.state', 'verifying');

        $row = DB::table('auth_provider_bindings')->where('id', Uuid::toBytes($id))->sole();
        $this->assertSame('organisation', $row->scope_type);
        $this->assertSame($this->organisation->id, $row->scope_id);

        $this->withToken($token)->deleteJson('/api/v3/organisation/bindings/'.$id)->assertNoContent();
        $this->assertFalse(DB::table('auth_provider_bindings')->where('id', Uuid::toBytes($id))->exists());
    }

    /** A token without `organisation.update` may list, and not create. */
    public function test_the_api_refuses_an_organisation_binding_to_a_token_that_may_not_update(): void
    {
        $token = $this->token([Capability::OrganisationView]);

        $this->withToken($token)->getJson('/api/v3/organisation/bindings')->assertOk();
        $this->withToken($token)->postJson('/api/v3/organisation/bindings', ['type' => 'shared_link', 'name' => 'Partners'])
            ->assertForbidden();
        $this->assertFalse(DB::table('auth_provider_bindings')->where('name', 'Partners')->exists());
    }

    /**
     * 🛑 Each scope's routes reach that scope's bindings only: a project's route
     * never reaches the organisation's binding, the organisation's route never
     * a project's, and another organisation's token never either. Each is 404.
     */
    public function test_each_scopes_routes_reach_only_that_scopes_bindings(): void
    {
        $bindings = app(Bindings::class);
        $organisationWide = Uuid::toText($bindings->create('organisation', $this->organisation->id, 'shared_link', 'Org link', organisationId: $this->organisation->id));
        $projectOnly = Uuid::toText($bindings->create('project', $this->project->id, 'shared_link', 'Project link', organisationId: $this->organisation->id));

        $token = $this->token([Capability::OrganisationView, Capability::OrganisationUpdate, Capability::ProjectView, Capability::ProjectVisibilityUpdate]);

        $this->withToken($token)->getJson('/api/v3/projects/'.$this->project->slug.'/bindings/'.$organisationWide)->assertNotFound();
        $this->withToken($token)->postJson('/api/v3/projects/'.$this->project->slug.'/bindings/'.$organisationWide.'/transition', ['state' => 'verifying'])->assertNotFound();
        $this->withToken($token)->getJson('/api/v3/organisation/bindings/'.$projectOnly)->assertNotFound();
        $this->withToken($token)->postJson('/api/v3/organisation/bindings/'.$projectOnly.'/probe')->assertNotFound();

        $this->context->spanAllOrganisations();
        $elsewhere = Organisation::query()->create(['name' => 'Elsewhere', 'slug' => 'elsewhere-'.bin2hex(random_bytes(4))]);
        $this->context->forget();
        $foreign = $this->token([Capability::OrganisationView, Capability::OrganisationUpdate], $elsewhere);

        $this->withToken($foreign)->getJson('/api/v3/organisation/bindings/'.$organisationWide)->assertNotFound();
        $this->withToken($foreign)->deleteJson('/api/v3/organisation/bindings/'.$organisationWide)->assertNotFound();
        $this->assertSame('draft', DB::table('auth_provider_bindings')->where('id', Uuid::toBytes($organisationWide))->value('state'));
    }

    /**
     * The command, run as the test runs it.
     *
     * Typed here because `artisan()` answers `PendingCommand|int` and §9.4's
     * level 8 refuses a method call on the union.
     *
     * @param  array<string, mixed>  $arguments
     */
    private function auth(string $command, array $arguments): PendingCommand
    {
        /** @var PendingCommand $pending */
        $pending = $this->artisan('docup:auth:'.$command, $arguments);

        return $pending;
    }

    /** @param  list<Capability>  $capabilities */
    private function token(array $capabilities, ?Organisation $organisation = null): string
    {
        $organisation ??= $this->organisation;
        $this->context->for($organisation->id);

        [, $plaintext] = app(ApiTokens::class)->mint(
            user: $this->ownerOf($organisation),
            organisation: $organisation,
            name: 'scopes-'.bin2hex(random_bytes(3)),
            capabilities: $capabilities,
        );

        $this->context->forget();

        return (string) $plaintext;
    }

    private function ownerOf(Organisation $organisation): User
    {
        $user = User::factory()->create();
        DB::table('role_assignments')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => $organisation->id,
            'subject_type' => 'user',
            'subject_id' => $user->id,
            'role' => Role::OrgAdmin->value,
            'scope_type' => 'organisation',
            'scope_id' => $organisation->id,
            'source' => 'manual',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $user;
    }
}
