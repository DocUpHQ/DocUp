<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Auth\ApiTokens;
use App\Auth\Capability;
use App\Auth\OrganisationContext;
use App\Auth\Role;
use App\Composition\MountPolicy;
use App\Http\Controllers\Api\VersionManifestController;
use App\Models\Component;
use App\Models\ComponentMount;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Models\ProjectVersionManifest;
use App\Models\Team;
use App\Models\User;
use App\Organisations\Teams;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * §8.19.1's floor, for teams and their membership, §8.7.8's component grants,
 * §8.2.5's collections and §8.8's manifests.
 *
 * 🛑 **Two of these tests are about a permission widening, not about a
 * resource.** Team membership is read by {@see MountPolicy::permitsActor()},
 * so a team write is an authorisation write wearing a bookkeeping coat: adding
 * a stranger to a team grants them mount permission on that team's components,
 * and deleting a team sets `components.owner_team_id` to NULL. Were a null
 * owner read as "every project admin may mount this", that deletion would
 * widen too; a team-less component needs a grant like any other (B-03). The
 * endpoints that would make either happen quietly are the ones worth a test.
 */
final class ResourceBreadthTest extends TestCase
{
    use DatabaseTransactions;

    private OrganisationContext $context;

    private User $operator;

    protected function setUp(): void
    {
        parent::setUp();

        $this->context = app(OrganisationContext::class);
        $this->context->spanAllOrganisations();

        $this->operator = User::query()->create([
            'name' => 'Operator',
            'email' => 'breadth-'.bin2hex(random_bytes(4)).'@example.test',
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

        $this->context->forget();
    }

    protected function tearDown(): void
    {
        $this->context->forget();

        parent::tearDown();
    }

    // ------------------------------------------------------------------- teams

    public function test_teams_and_their_membership_are_reachable_through_the_api(): void
    {
        [$organisation, $token] = $this->tenant();

        $team = $this->withToken($token)
            ->postJson('/api/v3/teams', ['name' => 'Platform', 'slug' => 'platform'])
            ->assertCreated()
            ->json('data');

        $this->assertIsArray($team);
        $this->assertSame('platform', $team['slug']);

        $this->withToken($token)
            ->patchJson('/api/v3/teams/'.$team['id'], ['name' => 'Platform Engineering'])
            ->assertOk()
            ->assertJsonPath('data.name', 'Platform Engineering');

        $this->withToken($token)
            ->getJson('/api/v3/teams')
            ->assertOk()
            ->assertJsonPath('data.0.slug', 'platform');

        $member = $this->memberOf($organisation);

        $added = $this->withToken($token)
            ->postJson('/api/v3/teams/'.$team['id'].'/members', [
                'user_id' => Uuid::toText($member->id),
            ])
            ->assertCreated()
            ->json('data');

        $this->assertIsArray($added);
        $this->assertSame($member->email, $added['email']);

        $this->withToken($token)
            ->getJson('/api/v3/teams/'.$team['id'].'/members')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', $member->name);

        $this->withToken($token)
            ->deleteJson('/api/v3/teams/'.$team['id'].'/members/'.$added['id'])
            ->assertNoContent();

        $this->withToken($token)
            ->deleteJson('/api/v3/teams/'.$team['id'])
            ->assertNoContent();

        $this->withToken($token)
            ->getJson('/api/v3/teams/'.$team['id'])
            ->assertNotFound();
    }

    /**
     * 🛑 The widening a team deletion would perform.
     *
     * `components.owner_team_id` is `ON DELETE SET NULL`. Were a null owner
     * read as the state every project admin may mount, deleting a team would
     * be a declassification primitive whose audit event says `team.deleted`.
     * A team-less component needs a grant like any other (B-03), and the
     * refusal stands regardless: an
     * ownership lost as a side effect is a change nobody decided.
     */
    public function test_a_team_that_owns_a_component_cannot_be_deleted(): void
    {
        [, $token] = $this->tenant();

        $team = $this->withToken($token)
            ->postJson('/api/v3/teams', ['name' => 'Owners', 'slug' => 'owners'])
            ->assertCreated()
            ->json('data');

        $this->assertIsArray($team);

        $component = $this->withToken($token)
            ->postJson('/api/v3/components', [
                'key' => 'guide',
                'name' => 'Guide',
                'owner_team' => $team['id'],
            ])
            ->assertCreated()
            ->json('data');

        $this->assertIsArray($component);
        $this->assertSame($team['id'], $component['owner_team_id']);

        $this->withToken($token)
            ->deleteJson('/api/v3/teams/'.$team['id'])
            ->assertStatus(422)
            ->assertJsonPath('error', 'team.still_owns_components');

        // Re-owned to the organisation deliberately, the deletion proceeds.
        $this->withToken($token)
            ->patchJson('/api/v3/components/'.$component['id'], ['owner_team' => null])
            ->assertOk();

        $this->withToken($token)
            ->deleteJson('/api/v3/teams/'.$team['id'])
            ->assertNoContent();
    }

    /**
     * 🛑 Users are installation-scoped, so a user id is not evidence of
     * belonging to this organisation — and membership is a mount permission.
     */
    public function test_a_user_with_no_role_in_the_organisation_cannot_be_added(): void
    {
        [, $token] = $this->tenant();

        $team = $this->withToken($token)
            ->postJson('/api/v3/teams', ['name' => 'Platform', 'slug' => 'platform'])
            ->assertCreated()
            ->json('data');

        $this->assertIsArray($team);

        $this->context->spanAllOrganisations();

        $stranger = User::query()->create([
            'name' => 'Stranger',
            'email' => 'stranger-'.bin2hex(random_bytes(4)).'@example.test',
            'password' => 'x',
        ]);

        $this->context->forget();

        /*
         * 🛑 404, as an id nobody has: a 422 naming the organisation told a
         * caller which ids belonged to people elsewhere on the installation
         * (RM-805, B19-12).
         */
        $stranger404 = $this->withToken($token)
            ->postJson('/api/v3/teams/'.$team['id'].'/members', [
                'user_id' => Uuid::toText($stranger->id),
            ])
            ->assertStatus(404);

        $unknown = $this->withToken($token)
            ->postJson('/api/v3/teams/'.$team['id'].'/members', [
                'user_id' => Uuid::toText(Uuid::v7()),
            ])
            ->assertStatus(404);

        $this->assertSame($unknown->json(), $stranger404->json(), 'the two answers can be told apart');
    }

    // ------------------------------------------------------- component grants

    /**
     * 🛑 The grant row is what {@see MountPolicy::permitsActor()} reads, and
     * this is the test that says so: the same actor, the same component, one
     * row apart.
     *
     * Without it the endpoint could write rows nothing consults, which is the
     * failure shape this phase has found six times — a control that is correct
     * everywhere it is called and is not called anywhere.
     */
    public function test_the_grant_row_is_what_permits_another_team_to_mount(): void
    {
        [$organisation, $token] = $this->tenant();

        $owners = $this->withToken($token)
            ->postJson('/api/v3/teams', ['name' => 'Owners', 'slug' => 'owners'])
            ->assertCreated()
            ->json('data');

        $consumers = $this->withToken($token)
            ->postJson('/api/v3/teams', ['name' => 'Consumers', 'slug' => 'consumers'])
            ->assertCreated()
            ->json('data');

        $this->assertIsArray($owners);
        $this->assertIsArray($consumers);

        $component = $this->withToken($token)
            ->postJson('/api/v3/components', [
                'key' => 'shared',
                'name' => 'Shared',
                'owner_team' => $owners['id'],
            ])
            ->assertCreated()
            ->json('data');

        $this->assertIsArray($component);

        $actor = $this->memberOf($organisation);

        $this->withToken($token)
            ->postJson('/api/v3/teams/'.$consumers['id'].'/members', [
                'user_id' => Uuid::toText($actor->id),
            ])
            ->assertCreated();

        $this->context->for($organisation->id);

        $resolved = Component::query()->whereKey(Uuid::toBytes((string) $component['id']))->firstOrFail();
        $policy = app(MountPolicy::class);

        $this->assertFalse(
            $policy->permitsActor($resolved, $actor->id),
            'a member of a team with no grant must not be permitted',
        );

        $this->context->forget();

        $grant = $this->withToken($token)
            ->postJson('/api/v3/components/'.$component['id'].'/grants', [
                'team_id' => $consumers['id'],
            ])
            ->assertCreated()
            ->json('data');

        $this->assertIsArray($grant);
        $this->assertSame('mount', $grant['capability']);

        $this->context->for($organisation->id);
        $this->assertTrue($policy->permitsActor($resolved, $actor->id));
        $this->context->forget();

        $this->withToken($token)
            ->deleteJson('/api/v3/components/'.$component['id'].'/grants/'.$grant['id'])
            ->assertNoContent();

        $this->context->for($organisation->id);
        $this->assertFalse($policy->permitsActor($resolved, $actor->id));
        $this->context->forget();
    }

    /**
     * 🛑 An organisation-owned component takes a grant, and the grant is what
     * lets a team mount it (§8.7.8, B-03).
     *
     * The tempting reading is the opposite — `composition.grant_pointless`,
     * on the grounds that every project admin may already mount a component
     * no team owns. §8.7.8 rules it out: "Mounting is not implicitly
     * organisation-wide". A grant to the team that owns the component is
     * still refused, because owning is the permission.
     */
    public function test_an_organisation_owned_component_takes_a_grant_and_needs_one(): void
    {
        [$organisation, $token] = $this->tenant();

        $team = $this->withToken($token)
            ->postJson('/api/v3/teams', ['name' => 'Consumers', 'slug' => 'consumers'])
            ->assertCreated()
            ->json('data');

        $this->assertIsArray($team);

        $component = $this->withToken($token)
            ->postJson('/api/v3/components', ['key' => 'open', 'name' => 'Open'])
            ->assertCreated()
            ->json('data');

        $this->assertIsArray($component);

        $actor = $this->memberOf($organisation);

        $this->withToken($token)
            ->postJson('/api/v3/teams/'.$team['id'].'/members', ['user_id' => Uuid::toText($actor->id)])
            ->assertCreated();

        $this->context->for($organisation->id);

        $resolved = Component::query()->whereKey(Uuid::toBytes((string) $component['id']))->firstOrFail();
        $policy = app(MountPolicy::class);

        $this->assertNull($resolved->owner_team_id, 'the fixture must be organisation-owned');
        $this->assertFalse(
            $policy->permitsActor($resolved, $actor->id),
            '🛑 §8.7.8: an organisation-owned component is not mountable without a grant',
        );

        $this->context->forget();

        $this->withToken($token)
            ->postJson('/api/v3/components/'.$component['id'].'/grants', ['team_id' => $team['id']])
            ->assertCreated();

        $this->context->for($organisation->id);
        $this->assertTrue($policy->permitsActor($resolved, $actor->id));
        $this->context->forget();

        $this->withToken($token)
            ->patchJson('/api/v3/components/'.$component['id'], ['owner_team' => $team['id']])
            ->assertOk();

        // Now owned by the grantee: owning is the permission.
        $this->withToken($token)
            ->postJson('/api/v3/components/'.$component['id'].'/grants', ['team_id' => $team['id']])
            ->assertStatus(422)
            ->assertJsonPath('error', 'composition.grant_to_owning_team');
    }

    /**
     * The shipped column is `enum('mount')` while §10's schema names `admin`
     * too, so the endpoint publishes what it can actually store rather than
     * letting MySQL truncate an operator's documented word into a 500.
     */
    public function test_a_capability_the_column_cannot_hold_is_refused_with_the_permitted_set(): void
    {
        [, $token] = $this->tenant();

        $team = $this->withToken($token)
            ->postJson('/api/v3/teams', ['name' => 'Consumers', 'slug' => 'consumers'])
            ->assertCreated()
            ->json('data');

        $owners = $this->withToken($token)
            ->postJson('/api/v3/teams', ['name' => 'Owners', 'slug' => 'owners'])
            ->assertCreated()
            ->json('data');

        $this->assertIsArray($team);
        $this->assertIsArray($owners);

        $component = $this->withToken($token)
            ->postJson('/api/v3/components', [
                'key' => 'shared',
                'name' => 'Shared',
                'owner_team' => $owners['id'],
            ])
            ->assertCreated()
            ->json('data');

        $this->assertIsArray($component);

        $this->withToken($token)
            ->postJson('/api/v3/components/'.$component['id'].'/grants', [
                'team_id' => $team['id'],
                'capability' => 'admin',
            ])
            ->assertStatus(422)
            ->assertJsonPath('error', 'composition.grant_capability_unknown');

        $this->withToken($token)
            ->getJson('/api/v3/components/'.$component['id'].'/grants')
            ->assertOk()
            ->assertJsonPath('capabilities', ['mount']);
    }

    // ------------------------------------------------------------- collections

    public function test_collections_present_projects_and_refuse_a_delete_that_would_orphan_them(): void
    {
        [, $token] = $this->tenant();

        /*
         * 🛑 §8.2.5's portal: the collection's prefixes hang beneath the
         * canonical mount of a parent project, so `attach()` refuses
         * `collection.parent_not_mounted` without one. A project is created
         * with that mount, its default subdomain (§8.10.2/2), so the portal
         * needs no other step. A collection whose members cannot be attached
         * is a resource that passes its own tests and serves nothing.
         */
        $portal = $this->withToken($token)
            ->postJson('/api/v3/projects', ['slug' => 'portal', 'name' => 'Portal'])
            ->assertCreated()
            ->json('data');

        $this->assertIsArray($portal);

        $collection = $this->withToken($token)
            ->postJson('/api/v3/collections', [
                'slug' => 'suite',
                'name' => 'The Suite',
                'parent_project' => $portal['id'],
            ])
            ->assertCreated()
            ->json('data');

        $this->assertIsArray($collection);
        $this->assertSame('projects', $collection['prefix_convention']);
        $this->assertSame($portal['id'], $collection['parent_project_id']);

        $project = $this->withToken($token)
            ->postJson('/api/v3/projects', ['slug' => 'widget', 'name' => 'Widget'])
            ->assertCreated()
            ->json('data');

        $this->assertIsArray($project);

        $member = $this->withToken($token)
            ->postJson('/api/v3/collections/'.$collection['id'].'/projects', [
                'project' => $project['id'],
                'alias' => 'widget',
            ])
            ->assertCreated()
            ->json('data');

        $this->assertIsArray($member);
        $this->assertSame('widget', $member['alias']);

        $this->withToken($token)
            ->getJson('/api/v3/collections/'.$collection['id'].'/projects')
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $this->withToken($token)
            ->deleteJson('/api/v3/collections/'.$collection['id'])
            ->assertStatus(422)
            ->assertJsonPath('error', 'collection.still_has_members');

        $this->withToken($token)
            ->deleteJson('/api/v3/collections/'.$collection['id'].'/projects/'.$member['id'])
            ->assertNoContent();

        $this->withToken($token)
            ->deleteJson('/api/v3/collections/'.$collection['id'])
            ->assertNoContent();
    }

    public function test_an_unknown_prefix_convention_is_refused_rather_than_truncated(): void
    {
        [, $token] = $this->tenant();

        /* RM-218: on create too, where it used to reach the ENUM and come back as a 500. */
        $this->withToken($token)
            ->postJson('/api/v3/collections', ['slug' => 'other', 'name' => 'Other', 'prefix_convention' => 'docs'])
            ->assertStatus(422)
            ->assertJsonPath('error', 'collection.convention_unknown');
        $this->assertDatabaseMissing('collections', ['slug' => 'other']);

        $collection = $this->withToken($token)
            ->postJson('/api/v3/collections', ['slug' => 'suite', 'name' => 'The Suite'])
            ->assertCreated()
            ->json('data');

        $this->assertIsArray($collection);

        $this->withToken($token)
            ->patchJson('/api/v3/collections/'.$collection['id'], ['prefix_convention' => 'docs'])
            ->assertStatus(422)
            ->assertJsonPath('error', 'collection.convention_unknown');

        $this->withToken($token)
            ->patchJson('/api/v3/collections/'.$collection['id'], ['prefix_convention' => 'alias'])
            ->assertOk()
            ->assertJsonPath('data.prefix_convention', 'alias');
    }

    // --------------------------------------------------------------- manifests

    /**
     * 🛑 §8.8.10's versions-per-project quota refuses a version the project
     * has no room for (RM-272).
     *
     * The quota was configured, documented and asserted by a direct test, and
     * no path that makes a version consulted it, so a full project took a
     * version like any other.
     */
    public function test_a_version_beyond_the_quota_is_refused_with_its_own_identifier(): void
    {
        [$organisation, $token] = $this->tenant();

        $slug = $this->withToken($token)
            ->postJson('/api/v3/projects', ['slug' => 'quota', 'name' => 'Quota'])
            ->assertCreated()
            ->json('data.slug');

        $this->assertIsString($slug);

        $this->withToken($token)
            ->postJson('/api/v3/projects/'.$slug.'/versions', ['slug' => 'v1'])
            ->assertCreated();

        $this->context->for($organisation->id);
        $project = Project::query()->where('slug', $slug)->firstOrFail();
        $held = ProjectVersion::query()->where('project_id', $project->id)->count();
        $this->context->forget();

        config(['artifacts.quotas.versions_per_project' => $held]);

        $this->withToken($token)
            ->postJson('/api/v3/projects/'.$slug.'/versions', ['slug' => 'v2'])
            ->assertStatus(422)
            ->assertJsonPath('error', 'version.quota_exceeded');

        $this->context->for($organisation->id);
        $this->assertSame($held, ProjectVersion::query()->where('project_id', $project->id)->count());
        $this->context->forget();

        // One more slot and the same request is taken: the refusal is the
        // quota's, not the request's.
        config(['artifacts.quotas.versions_per_project' => $held + 1]);

        $this->withToken($token)
            ->postJson('/api/v3/projects/'.$slug.'/versions', ['slug' => 'v2'])
            ->assertCreated();
    }

    /**
     * 🛑 Hidden versions are listed to a credential that may change versions,
     * and to no other. The list asked only for project.view, so a reader's
     * token saw the unreleased versions the dashboard hides from them
     * (RM-805, B19-15).
     */
    public function test_a_view_only_token_does_not_see_a_hidden_version(): void
    {
        [$organisation, $token] = $this->tenant();

        $this->withToken($token)->postJson('/api/v3/projects', ['slug' => 'secretive', 'name' => 'Secretive'])->assertCreated();
        $this->withToken($token)->postJson('/api/v3/projects/secretive/versions', ['slug' => 'v1'])->assertCreated();
        $this->withToken($token)->postJson('/api/v3/projects/secretive/versions', ['slug' => 'v2-preview', 'listed' => false])->assertCreated();

        $slugs = static fn (array $data): array => array_column($data, 'slug');

        $this->assertContains('v2-preview', $slugs((array) $this->withToken($token)->getJson('/api/v3/projects/secretive/versions')->json('data')));

        $reader = $this->mintFor($organisation, [Capability::OrganisationView, Capability::ProjectView]);
        $this->flushHeaders();

        $listed = $slugs((array) $this->withToken($reader)->getJson('/api/v3/projects/secretive/versions')->json('data'));
        $this->assertContains('v1', $listed);
        $this->assertNotContains('v2-preview', $listed, 'a view-only token listed a hidden version');
    }

    /**
     * A rollback reason longer than its column is a 422 naming the field,
     * not a database error answered as a 500 (RM-805, B20-7).
     */
    public function test_a_rollback_reason_over_255_characters_is_refused(): void
    {
        [$organisation, $token] = $this->tenant();
        $roller = $this->mintFor($organisation, [Capability::OrganisationView, Capability::ProjectView, Capability::ProjectCreate, Capability::ProjectUpdate, Capability::ProjectVersionRollback]);

        $this->withToken($roller)->postJson('/api/v3/projects', ['slug' => 'rolling', 'name' => 'Rolling'])->assertCreated();
        $this->withToken($roller)->postJson('/api/v3/projects/rolling/versions', ['slug' => 'v1'])->assertCreated();

        $this->withToken($roller)
            ->postJson('/api/v3/projects/rolling/versions/v1/rollback', ['reason' => str_repeat('x', 256)])
            ->assertStatus(422)
            ->assertJsonValidationErrors('reason');

        // And nothing to roll back to is still a conflict, with its identifier.
        $this->withToken($roller)
            ->postJson('/api/v3/projects/rolling/versions/v1/rollback', ['reason' => 'nothing published'])
            ->assertStatus(409)
            ->assertJsonPath('reason', 'version.nothing_to_roll_back');
    }

    /**
     * §8.8's manifests, newest first, and no write path — the reason is on
     * {@see VersionManifestController}.
     */
    public function test_manifests_are_listed_newest_first_and_have_no_write_path(): void
    {
        [$organisation, $token] = $this->tenant();

        $project = $this->withToken($token)
            ->postJson('/api/v3/projects', ['slug' => 'widget', 'name' => 'Widget'])
            ->assertCreated()
            ->json('data');

        $this->assertIsArray($project);

        $version = $this->withToken($token)
            ->postJson('/api/v3/projects/'.$project['slug'].'/versions', [
                'slug' => 'v1',
                'ref' => 'refs/tags/v1',
                'ref_kind' => 'tag',
            ])
            ->assertCreated()
            ->json('data');

        $this->assertIsArray($version);

        $this->context->for($organisation->id);

        $resolved = ProjectVersion::query()
            ->whereKey(Uuid::toBytes((string) $version['id']))
            ->firstOrFail();

        foreach ([1, 2] as $revision) {
            ProjectVersionManifest::query()->create([
                'organisation_id' => $organisation->id,
                'project_version_id' => $resolved->id,
                'revision' => $revision,
                'mounts_json' => ['revision' => $revision],
            ]);
        }

        $this->context->forget();

        $listed = $this->withToken($token)
            ->getJson('/api/v3/projects/'.$project['slug'].'/versions/v1/manifests')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.revision', 2)
            ->assertJsonPath('data.1.revision', 1)
            ->json('data');

        $this->assertIsArray($listed);
        $this->assertIsArray($listed[0]);

        $this->withToken($token)
            ->getJson('/api/v3/projects/'.$project['slug'].'/versions/v1/manifests/'.$listed[0]['id'])
            ->assertOk()
            ->assertJsonPath('data.mounts.revision', 2);

        // 405, not 404: the path exists and the verb does not.
        $this->withToken($token)
            ->patchJson(
                '/api/v3/projects/'.$project['slug'].'/versions/v1/manifests/'.$listed[0]['id'],
                ['revision' => 9],
            )
            ->assertStatus(405);
    }

    /**
     * 🛑 RM-563 (§8.7.6): an operator sets a composed version's layout
     * through the API, and a layout that would publish a broken menu is
     * refused item by item. Nothing could set one before, and the shape the
     * guide showed was skipped into an empty menu.
     */
    public function test_a_version_layout_is_set_through_the_api_and_checked(): void
    {
        [$organisation, $token] = $this->tenant();

        $project = $this->withToken($token)
            ->postJson('/api/v3/projects', ['slug' => 'layout', 'name' => 'Layout'])
            ->assertCreated()
            ->json('data');
        $this->assertIsArray($project);
        $version = $this->withToken($token)
            ->postJson('/api/v3/projects/'.$project['slug'].'/versions', ['slug' => 'v1'])
            ->assertCreated()
            ->json('data');
        $this->assertIsArray($version);

        $this->context->for($organisation->id);
        $versionId = Uuid::toBytes((string) $version['id']);

        foreach (['author' => true, 'reference' => false] as $key => $required) {
            $component = Component::query()->create(['key' => $key.'-'.bin2hex(random_bytes(3)), 'name' => $key, 'min_access' => 'public']);
            $keys[$key] = $component->key;
            $mount = new ComponentMount;
            $mount->forceFill([
                'organisation_id' => $organisation->id,
                'project_version_id' => $versionId,
                'component_id' => $component->id,
                'mount_path' => $key,
                'is_primary' => $key === 'author',
                'is_required' => $required,
                'min_access_snapshot' => 'public',
            ])->save();
        }

        $this->context->forget();
        $url = '/api/v3/projects/'.$project['slug'].'/versions/v1';

        // The shape the guide used to show, and a misspelt include: both refused, and nothing stored.
        $this->withToken($token)
            ->patchJson($url, ['layout' => [['Introduction' => 'index.html'], ['include' => 'autor']]])
            ->assertStatus(422)
            ->assertJsonPath('errors.layout', fn (array $problems): bool => count($problems) >= 3);

        $layout = [
            ['label' => 'Introduction', 'link' => 'index.html'],
            ['label' => 'Using it', 'children' => [['include' => $keys['author']]]],
        ];

        $this->withToken($token)
            ->patchJson($url, ['layout' => $layout])
            ->assertOk()
            // Equal, not identical: the JSON column orders an object's keys its own way.
            ->assertJsonPath('data.layout', fn (array $stored): bool => self::keySorted($stored) === self::keySorted($layout));

        $this->assertSame(1, DB::table('audit_events')->where('action', 'version.layout_set')->where('subject_id', $versionId)->count());

        $this->withToken($token)
            ->patchJson($url, ['layout' => null])
            ->assertOk()
            ->assertJsonPath('data.layout', null);
    }

    // -------------------------------------------------------------- capability

    public function test_a_token_without_the_team_capability_cannot_create_one(): void
    {
        [$organisation] = $this->tenant();

        $narrow = $this->mintFor($organisation, [Capability::OrganisationView]);

        $this->withToken($narrow)
            ->postJson('/api/v3/teams', ['name' => 'Platform', 'slug' => 'platform'])
            ->assertForbidden();

        $this->withToken($narrow)
            ->postJson('/api/v3/collections', ['slug' => 'suite', 'name' => 'The Suite'])
            ->assertForbidden();

        // The read half of the same surface is reachable, which is what makes
        // the refusal above a capability boundary rather than a broken route.
        $this->withToken($narrow)->getJson('/api/v3/teams')->assertOk();
        $this->withToken($narrow)->getJson('/api/v3/collections')->assertOk();
    }

    // ----------------------------------------------------------------- fixtures

    /**
     * An array with every object's keys in order, to compare two layouts as JSON compares them.
     *
     * @param  array<array-key, mixed>  $value
     * @return array<array-key, mixed>
     */
    private static function keySorted(array $value): array
    {
        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map(static fn (mixed $item): mixed => is_array($item) ? self::keySorted($item) : $item, $value);
    }

    /** @return array{0: Organisation, 1: string} */
    private function tenant(): array
    {
        $this->context->spanAllOrganisations();

        $organisation = Organisation::query()->create([
            'slug' => 'breadth-'.bin2hex(random_bytes(4)),
            'name' => 'Breadth Co',
            'default_timezone' => 'UTC',
        ]);

        $this->context->forget();

        return [$organisation, $this->mintFor($organisation)];
    }

    /**
     * A user who holds a role in this organisation, which is what
     * {@see Teams::addMember()} requires.
     */
    private function memberOf(Organisation $organisation): User
    {
        $this->context->spanAllOrganisations();

        $user = User::query()->create([
            'name' => 'Member',
            'email' => 'member-'.bin2hex(random_bytes(4)).'@example.test',
            'password' => 'x',
        ]);

        DB::table('role_assignments')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => $organisation->id,
            'subject_type' => 'user',
            'subject_id' => $user->id,
            'scope_type' => 'organisation',
            'scope_id' => $organisation->id,
            'role' => Role::OrgMember->value,
            'source' => 'manual',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->context->forget();

        return $user;
    }

    /** @param  list<Capability>|null  $capabilities */
    private function mintFor(Organisation $organisation, ?array $capabilities = null): string
    {
        $this->context->for($organisation->id);

        [, $plaintext] = app(ApiTokens::class)->mint(
            user: $this->operator,
            organisation: $organisation,
            name: 'breadth-'.bin2hex(random_bytes(3)),
            capabilities: $capabilities ?? [
                Capability::OrganisationView,
                Capability::OrganisationTeamManage,
                Capability::OrganisationCollectionManage,
                Capability::OrganisationComponentManage,
                Capability::OrganisationDomainManage,
                Capability::ProjectView,
                Capability::ProjectCreate,
                Capability::ProjectUpdate,
            ],
        );

        $this->context->forget();

        return (string) $plaintext;
    }
}
