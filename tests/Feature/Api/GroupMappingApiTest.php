<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Auth\AccessLevel;
use App\Auth\ApiTokens;
use App\Auth\Capability;
use App\Auth\OrganisationContext;
use App\Auth\Providers\Bindings;
use App\Auth\Providers\Federation\ProvisioningMode;
use App\Auth\Providers\Federation\ReaderProvisioning;
use App\Auth\Role;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use App\Readers\ReaderSessions;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * §8.13.7's group mappings through the API (RM-817): the same rules as
 * `docup:auth:map-group`, on a project's or an organisation's own sign-in
 * method, and a reader group that counts in that organisation and no other.
 */
final class GroupMappingApiTest extends TestCase
{
    use DatabaseTransactions;

    private OrganisationContext $context;

    private User $operator;

    private Organisation $organisation;

    private Organisation $other;

    private Project $project;

    private Project $elsewhere;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        $this->context = app(OrganisationContext::class);
        $this->context->spanAllOrganisations();

        $this->operator = User::query()->create([
            'name' => 'Operator',
            'email' => 'mappings-'.bin2hex(random_bytes(4)).'@example.test',
            'password' => 'x',
        ]);

        DB::table('role_assignments')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => null,
            'subject_type' => 'user',
            'subject_id' => $this->operator->id,
            'scope_type' => 'installation',
            'scope_id' => null,
            'role' => Role::InstallationOwner->value,
            'source' => 'manual',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->organisation = Organisation::query()->create(['name' => 'Mapping Co', 'slug' => 'mapping-'.bin2hex(random_bytes(4))]);
        $this->other = Organisation::query()->create(['name' => 'Other Co', 'slug' => 'other-'.bin2hex(random_bytes(4))]);

        $this->context->for($this->organisation->id);
        $this->project = Project::query()->create(['name' => 'Ours', 'slug' => 'ours-'.bin2hex(random_bytes(3)), 'visibility' => 'members']);
        [, $token] = app(ApiTokens::class)->mint(
            user: $this->operator,
            organisation: $this->organisation,
            name: 'mappings',
            capabilities: [Capability::OrganisationView, Capability::OrganisationUpdate, Capability::ProjectView, Capability::ProjectVisibilityUpdate],
        );
        $this->token = (string) $token;

        $this->context->for($this->other->id);
        $this->elsewhere = Project::query()->create(['name' => 'Theirs', 'slug' => 'theirs-'.bin2hex(random_bytes(3)), 'visibility' => 'members']);

        $this->context->forget();
    }

    protected function tearDown(): void
    {
        $this->context->forget();

        parent::tearDown();
    }

    /**
     * 🛑 The ticket's check: a mapping made through the API makes a reader in
     * that group a member of this organisation, and of no other.
     */
    public function test_a_mapping_made_here_makes_a_member_of_this_organisation_only(): void
    {
        $binding = (string) $this->withToken($this->token)
            ->postJson('/api/v3/organisation/bindings', ['type' => 'shared_link', 'name' => 'staff link'])
            ->assertCreated()
            ->json('data.id');

        $this->withToken($this->token)
            ->postJson('/api/v3/organisation/bindings/'.$binding.'/group-mappings', ['provider_group' => 'eng', 'reader_group' => 'staff'])
            ->assertCreated()
            ->assertJsonPath('data.reader_group', 'staff')
            ->assertJsonPath('data.role', null)
            ->assertJsonPath('data.organisation_id', Uuid::toText($this->organisation->id));

        $this->withToken($this->token)
            ->getJson('/api/v3/organisation/bindings/'.$binding.'/group-mappings')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.provider_group', 'eng');

        $this->context->spanAllOrganisations();
        // In service, as after its test login: a disabled method vouches for nobody (§8.12.19), and its lifecycle is not under test here.
        DB::table('auth_provider_bindings')->where('id', Uuid::toBytes($binding))->update(['state' => 'active']);
        $row = (array) DB::table('auth_provider_bindings')->where('id', Uuid::toBytes($binding))->first();
        $identity = app(ReaderProvisioning::class)->provision(
            binding: app(Bindings::class)->contextFor($row),
            mode: ProvisioningMode::CreateReaderAndMapGroups,
            claims: ['sub' => 'reader-one', 'groups' => ['eng']],
            groupsClaim: 'groups',
        );
        $domainId = $this->domainFor($this->organisation);
        $session = app(ReaderSessions::class)->establish($this->project, $domainId, $identity, combinedEpoch: 0)['session'];

        $this->assertSame(AccessLevel::Members, app(ReaderSessions::class)->contextFor($session, $this->project)->level);
        $this->assertSame(
            AccessLevel::Authenticated,
            app(ReaderSessions::class)->contextFor($session, $this->elsewhere)->level,
            '🛑 a mapping made for one organisation made its reader a member of another',
        );
    }

    /** §8.12.5, through the API: a project's method maps no dashboard role. */
    public function test_a_projects_method_maps_no_dashboard_role(): void
    {
        $url = '/api/v3/projects/'.Uuid::toText($this->project->id).'/bindings';
        $binding = (string) $this->withToken($this->token)->postJson($url, ['type' => 'shared_link', 'name' => 'link'])->assertCreated()->json('data.id');

        $this->withToken($this->token)
            ->postJson($url.'/'.$binding.'/group-mappings', ['provider_group' => 'admins', 'role' => 'org_admin', 'scope' => 'organisation', 'scope_id' => Uuid::toText($this->organisation->id)])
            ->assertStatus(422);

        $this->withToken($this->token)->getJson($url.'/'.$binding.'/group-mappings')->assertOk()->assertJsonCount(0, 'data');
    }

    /** 🛑 A mapping is removed only through the method it belongs to. */
    public function test_another_methods_mapping_is_not_found_and_stays(): void
    {
        $url = '/api/v3/organisation/bindings';
        $first = (string) $this->withToken($this->token)->postJson($url, ['type' => 'shared_link', 'name' => 'first'])->json('data.id');
        $second = (string) $this->withToken($this->token)->postJson($url, ['type' => 'shared_link', 'name' => 'second'])->json('data.id');

        $mapping = (string) $this->withToken($this->token)
            ->postJson($url.'/'.$first.'/group-mappings', ['provider_group' => 'eng', 'reader_group' => 'staff'])
            ->json('data.id');

        $this->withToken($this->token)->deleteJson($url.'/'.$second.'/group-mappings/'.$mapping)->assertNotFound();
        $this->withToken($this->token)->getJson($url.'/'.$first.'/group-mappings')->assertJsonCount(1, 'data');

        $this->withToken($this->token)->deleteJson($url.'/'.$first.'/group-mappings/'.$mapping)->assertNoContent();
        $this->withToken($this->token)->getJson($url.'/'.$first.'/group-mappings')->assertJsonCount(0, 'data');
    }

    /** Exactly one of a reader group or a role. */
    public function test_a_mapping_names_one_target(): void
    {
        $url = '/api/v3/organisation/bindings';
        $binding = (string) $this->withToken($this->token)->postJson($url, ['type' => 'shared_link', 'name' => 'link'])->json('data.id');

        $this->withToken($this->token)->postJson($url.'/'.$binding.'/group-mappings', ['provider_group' => 'eng'])->assertStatus(422);
        $this->withToken($this->token)->postJson($url.'/'.$binding.'/group-mappings', ['provider_group' => 'eng', 'reader_group' => 'staff', 'role' => 'org_admin', 'scope' => 'organisation'])->assertStatus(422);
    }

    private function domainFor(Organisation $organisation): string
    {
        $id = Uuid::v7();

        DB::table('domains')->insert([
            'id' => $id,
            'organisation_id' => $organisation->id,
            'host' => 'mappings-'.bin2hex(random_bytes(4)).'.example.test',
            'kind' => 'custom',
            'state' => 'active',
            'tls_mode' => 'managed',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $id;
    }
}
