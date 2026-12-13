<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Composition;

use App\Artifacts\Publisher;
use App\Auth\AccessLevel;
use App\Auth\ApiTokens;
use App\Auth\Capability;
use App\Auth\OrganisationContext;
use App\Auth\Role;
use App\Builds\RunnerArtifact;
use App\Composition\ComponentGrants;
use App\Composition\Components;
use App\Composition\CompositionRefused;
use App\Composition\CompositionRejection;
use App\Composition\Mounts;
use App\Models\Build;
use App\Models\Component;
use App\Models\ComponentMount;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Models\Team;
use App\Models\TeamMember;
use App\Models\User;
use App\Support\Uuid;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\AbuseCorpus;
use Tests\Support\ArchiveWriter;
use Tests\TestCase;

/**
 * 🛑 §8.7.8 at every entry point that writes a mount (B-03).
 *
 * > "Mounting a component a team does not own MUST require an explicit
 * > `component_grants` row. Mounting is not implicitly organisation-wide."
 *
 * {@see MountPolicyTest} proves the rule on `Mounts::attach()` itself. This
 * file proves it where a project admin actually reaches it:
 *
 *   - **the API**, `POST …/versions/{version}/mounts`, which calls `attach()`
 *     with the token's user;
 *   - **an upload**, which used to adopt any component whose key matched the
 *     project's slug — mounting it at the root, with no grant and no ceiling
 *     asked, and recording the upload as a build of it.
 *
 * The other writers need no case of their own. `docup:dogfood` mounts as the
 * system, which {@see MountPolicyTest::test_the_system_may_mount_an_organisation_owned_component()}
 * covers; a preview clones the mounts of a version of its own project; the
 * dashboard and both importers write no mount at all.
 */
final class OrganisationOwnedMountTest extends TestCase
{
    use DatabaseTransactions;

    private OrganisationContext $context;

    private Organisation $organisation;

    private Project $project;

    private ProjectVersion $version;

    private User $admin;

    private string $token;

    private string $fixtures;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('artifacts');

        $this->fixtures = sys_get_temp_dir().'/docup-grant-'.getmypid();

        if (! is_dir($this->fixtures)) {
            mkdir($this->fixtures, 0o755, true);
        }

        $this->context = app(OrganisationContext::class);
        $this->context->spanAllOrganisations();

        $this->organisation = Organisation::query()->create([
            'name' => 'Grant Co',
            'slug' => 'grant-'.bin2hex(random_bytes(4)),
        ]);

        $this->context->for($this->organisation->id);

        $this->project = Project::query()->create([
            'slug' => 'manual-'.bin2hex(random_bytes(3)),
            'name' => 'Manual',
            'visibility' => AccessLevel::Public->value,
        ]);

        $this->version = $this->versionCalled('latest');

        $this->context->spanAllOrganisations();

        $this->admin = User::query()->create([
            'name' => 'Admin',
            'email' => 'admin-'.bin2hex(random_bytes(4)).'@example.test',
            'password' => 'x',
        ]);

        /*
         * A project admin, and nothing more: no team, so no grant reaches
         * them. This is the population §8.7.7 names when it explains the
         * ceiling — "any project admin in the organisation" — and the one
         * B-03 let mount every component no team owned.
         */
        DB::table('role_assignments')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'subject_type' => 'user',
            'subject_id' => $this->admin->id,
            'scope_type' => 'project',
            'scope_id' => $this->project->id,
            'role' => Role::ProjectAdmin->value,
            'source' => 'manual',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->context->for($this->organisation->id);

        [, $plaintext] = app(ApiTokens::class)->mint(
            user: $this->admin,
            organisation: $this->organisation,
            name: 'mounter-'.bin2hex(random_bytes(3)),
            capabilities: [Capability::ProjectUpdate, Capability::ProjectVersionPublish],
        );

        $this->token = (string) $plaintext;

        // Forgotten before any request runs: the middleware must declare the
        // context itself.
        $this->context->forget();
    }

    protected function tearDown(): void
    {
        $this->context->forget();

        if (is_dir($this->fixtures)) {
            foreach ((array) glob($this->fixtures.'/*') as $file) {
                if (is_string($file)) {
                    @unlink($file);
                }
            }

            @rmdir($this->fixtures);
        }

        parent::tearDown();
    }

    /**
     * 🛑 The exit criterion over the API: "A project holding no grant cannot
     * mount an organisation-owned component."
     *
     * And the control in the same test, so the refusal is shown to be about
     * the grant: once a team the admin is in holds one, the same request
     * mounts.
     */
    public function test_the_api_refuses_an_organisation_owned_mount_without_a_grant(): void
    {
        $component = $this->organisationOwned('handbook-'.bin2hex(random_bytes(3)));

        $this->withToken($this->token)
            ->postJson($this->url('mounts'), ['component' => Uuid::toText($component->id)])
            ->assertStatus(422)
            ->assertJsonPath('error', AbuseCorpus::expect('composition-011'));

        $this->assertSame(0, $this->mountsOn($this->version), 'a refused mount must leave no row');

        $this->grantToATeamOf($this->admin, $component);

        $this->withToken($this->token)
            ->postJson($this->url('mounts'), ['component' => Uuid::toText($component->id)])
            ->assertCreated();

        $this->assertSame(1, $this->mountsOn($this->version));
    }

    /**
     * 🛑 An upload does not adopt an organisation-owned component merely
     * because its key is the project's slug.
     *
     * The slug is chosen by whoever creates the project, so naming a project
     * after a component was enough to mount it at the root and publish over
     * it. Refused before the ingest, so neither a mount nor a build of the
     * component is left behind — the build matters as much as the mount,
     * because every other consumer of the component selects its latest one.
     */
    public function test_an_upload_does_not_adopt_a_component_named_like_the_project(): void
    {
        $component = $this->organisationOwned($this->project->slug);

        $this->withToken($this->token)
            ->postJson($this->url('uploads'), ['archive' => $this->upload('adopted')])
            ->assertStatus(422)
            ->assertJsonPath('error', AbuseCorpus::expect('composition-011'));

        $this->assertSame(0, $this->mountsOn($this->version), 'a refused adoption must leave no mount');

        $this->context->for($this->organisation->id);
        $this->assertSame(
            0,
            Build::query()->where('component_id', $component->id)->count(),
            '🛑 a refused adoption must not record the upload as a build of the component',
        );
        $this->context->forget();

        // With a grant it is an ordinary mount, decided like any other.
        $this->grantToATeamOf($this->admin, $component);

        $this->withToken($this->token)
            ->postJson($this->url('uploads'), ['archive' => $this->upload('granted')])
            ->assertCreated();

        $this->assertSame(1, $this->mountsOn($this->version));
    }

    /**
     * The project's own degenerate component is still adopted by its next
     * version without a grant: the first upload created it, so it is mounted
     * on a version of this project, and that is what makes it the project's.
     *
     * Without this the fix would have made every project's second version
     * unpublishable by upload.
     */
    public function test_a_second_version_still_adopts_the_projects_own_component(): void
    {
        $this->withToken($this->token)
            ->postJson($this->url('uploads'), ['archive' => $this->upload('first')])
            ->assertCreated();

        $this->context->for($this->organisation->id);
        $second = $this->versionCalled('next');
        $this->context->forget();

        $this->withToken($this->token)
            ->postJson($this->url('uploads', $second), ['archive' => $this->upload('second')])
            ->assertCreated();

        $this->assertSame(1, $this->mountsOn($second));
    }

    /**
     * An automatic publish has nobody to hold a grant, so it never composes a
     * project with a component the project has never mounted.
     */
    public function test_an_automatic_publish_never_adopts_a_component_the_project_has_never_mounted(): void
    {
        $this->organisationOwned($this->project->slug);

        $this->context->for($this->organisation->id);

        try {
            app(Publisher::class)->publishUpload($this->version, $this->archive('automatic'));
            $this->fail('🛑 §8.7.8: an automatic publish adopted a component the project has never mounted');
        } catch (CompositionRefused $refused) {
            $this->assertSame(CompositionRejection::GrantMissing, $refused->rejection);
        }

        $this->context->forget();

        $this->assertSame(0, $this->mountsOn($this->version));
    }

    /**
     * 🛑 RM-211 (P40-F1): a mount grant lets a project read a component, not
     * write it.
     *
     * An upload is recorded as a build of the version's primary component,
     * and every mount of a component selects from its builds. So a project
     * that mounted a component another project also mounts wrote, with one
     * upload, what every other consumer published on its next selection.
     * Refused before the ingest, and nothing is left behind: a build of the
     * component would be the whole harm, mount or no mount.
     */
    public function test_an_upload_never_writes_a_component_another_project_mounts(): void
    {
        $component = $this->organisationOwned('handbook-'.bin2hex(random_bytes(3)));
        $this->mountedByAnotherProject($component);
        $this->grantToATeamOf($this->admin, $component);

        $this->withToken($this->token)
            ->postJson($this->url('mounts'), ['component' => Uuid::toText($component->id)])
            ->assertCreated();

        $this->withToken($this->token)
            ->postJson($this->url('uploads'), ['archive' => $this->upload('grantee')])
            ->assertStatus(422)
            ->assertJsonPath('error', AbuseCorpus::expect('composition-013'));

        $this->assertSame(0, $this->buildsOf($component), '🛑 a grantee\'s upload was recorded as a build of the shared component');
    }

    /**
     * And an upload with no actor, which is how `ChromeReingest` republishes a
     * version's own bytes under its project's chrome. It has no team, so it
     * never writes a component another project mounts: that project would
     * select a tree rendered with this one's chrome.
     */
    public function test_a_system_upload_never_writes_a_component_another_project_mounts(): void
    {
        $component = $this->organisationOwned('glossary-'.bin2hex(random_bytes(3)));
        $this->mountedByAnotherProject($component);

        $this->context->for($this->organisation->id);
        app(Mounts::class)->attach($this->version, $component, '', isPrimary: true, actorId: null);

        try {
            app(Publisher::class)->publishUpload($this->version, $this->archive('automatic-shared'));
            $this->fail('🛑 §8.7.8: an automatic publish wrote a component another project mounts');
        } catch (CompositionRefused $refused) {
            $this->assertSame(CompositionRejection::UploadIntoSharedComponent, $refused->rejection);
        }

        $this->context->forget();

        $this->assertSame(0, $this->buildsOf($component));
    }

    /**
     * The control for the exemption: the built-in runner builds the
     * component's own registered source, so its tree is recorded against a
     * component other projects mount. That is §8.7.9's "build once", and the
     * reason the check is on uploads only.
     */
    public function test_the_runner_still_builds_a_component_other_projects_mount(): void
    {
        $component = $this->organisationOwned('monorepo-'.bin2hex(random_bytes(3)));
        $this->mountedByAnotherProject($component);

        $this->context->for($this->organisation->id);
        app(Mounts::class)->attach($this->version, $component, '', isPrimary: true, actorId: null);
        app(Publisher::class)->publishFrom(new RunnerArtifact($this->archive('runner'), $this->version, null, []));
        $this->context->forget();

        $this->assertSame(1, $this->buildsOf($component));
    }

    /**
     * The component an upload created is its project's, and the project goes
     * on writing it after others mount it: sharing it is what their grants
     * are for, and the owner's next upload is what they subscribed to.
     */
    public function test_a_projects_own_component_is_still_written_after_another_project_mounts_it(): void
    {
        $this->withToken($this->token)
            ->postJson($this->url('uploads'), ['archive' => $this->upload('first')])
            ->assertCreated();

        $this->context->for($this->organisation->id);
        $own = Component::query()->where('key', $this->project->slug)->firstOrFail();
        $this->assertSame($this->project->id, $own->canonical_project_id, 'the upload that created it records whose it is');
        $this->context->forget();

        $this->mountedByAnotherProject($own);

        $this->withToken($this->token)
            ->postJson($this->url('uploads'), ['archive' => $this->upload('second')])
            ->assertCreated();

        $this->assertSame(2, $this->buildsOf($own));
    }

    /** The owning team writes its component wherever it is mounted (§8.7.8). */
    public function test_the_owning_team_writes_its_component_wherever_it_is_mounted(): void
    {
        $team = $this->teamOf($this->admin);

        $this->context->for($this->organisation->id);
        $component = (new Components)->register(
            organisationId: $this->organisation->id,
            key: 'owned-'.bin2hex(random_bytes(3)),
            name: 'Owned',
            minAccess: AccessLevel::Public,
            ownerTeamId: $team->id,
        );
        $this->context->forget();

        $this->mountedByAnotherProject($component);

        $this->withToken($this->token)
            ->postJson($this->url('mounts'), ['component' => Uuid::toText($component->id)])
            ->assertCreated();

        $this->withToken($this->token)
            ->postJson($this->url('uploads'), ['archive' => $this->upload('owner')])
            ->assertCreated();

        $this->assertSame(1, $this->buildsOf($component));
    }

    /**
     * 🛑 The upgrade gives every existing upload-made component its home, so a
     * project already sharing its own component keeps publishing it — and
     * gives a home to nothing the old code did not already call the
     * project's: not a team's component, and not one merely named like it.
     */
    public function test_the_upgrade_records_the_home_of_each_existing_upload_made_component(): void
    {
        $this->withToken($this->token)
            ->postJson($this->url('uploads'), ['archive' => $this->upload('before-the-upgrade')])
            ->assertCreated();

        $this->context->for($this->organisation->id);
        $own = Component::query()->where('key', $this->project->slug)->firstOrFail();
        $team = new Team;
        $team->forceFill([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'name' => 'Owners',
            'slug' => 'owners-'.bin2hex(random_bytes(3)),
        ])->save();
        $teamOwned = (new Components)->register(
            organisationId: $this->organisation->id,
            key: 'team-owned-'.bin2hex(random_bytes(3)),
            name: 'Team owned',
            ownerTeamId: $team->id,
        );
        $this->context->forget();

        // As every row stood before the release that writes the column.
        DB::table('components')->whereIn('id', [$own->id, $teamOwned->id])->update(['canonical_project_id' => null]);

        $migration = require base_path('database/migrations/2026_12_11_170000_backfill_component_home_projects.php');

        if (! $migration instanceof Migration || ! method_exists($migration, 'up')) {
            $this->fail('the backfill migration is not a migration with an up()');
        }

        $migration->up();

        $this->assertSame(
            $this->project->id,
            DB::table('components')->where('id', $own->id)->value('canonical_project_id'),
            '🛑 an upload-made component was left without its home, and its project could no longer publish it once shared',
        );
        $this->assertNull(
            DB::table('components')->where('id', $teamOwned->id)->value('canonical_project_id'),
            'a team-owned component was given a home project',
        );
    }

    // ----------------------------------------------------------------- helpers

    private function organisationOwned(string $key): Component
    {
        $this->context->for($this->organisation->id);

        $component = (new Components)->register(
            organisationId: $this->organisation->id,
            key: $key,
            name: 'Handbook',
            minAccess: AccessLevel::Public,
        );

        $this->context->forget();

        $this->assertNull($component->owner_team_id, 'the fixture must be organisation-owned');

        return $component;
    }

    /** A team holding the user, and a grant to it — the only way in now. */
    private function grantToATeamOf(User $user, Component $component): void
    {
        $this->context->for($this->organisation->id);

        $team = new Team;
        $team->forceFill([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'name' => 'Writers',
            'slug' => 'writers-'.bin2hex(random_bytes(3)),
        ])->save();

        $member = new TeamMember;
        $member->forceFill([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'team_id' => $team->id,
            'user_id' => $user->id,
        ])->save();

        (new ComponentGrants)->grant($component, Uuid::toText($team->id));

        $this->context->forget();
    }

    /**
     * A version of another project, with this component as its primary
     * mount: the consumer that an upload into the component would reach.
     * Mounted as the system, which needs no grant (§8.7.8's actor is a person).
     */
    private function mountedByAnotherProject(Component $component): void
    {
        $this->context->for($this->organisation->id);

        $other = Project::query()->create([
            'slug' => 'consumer-'.bin2hex(random_bytes(3)),
            'name' => 'Consumer',
            'visibility' => AccessLevel::Public->value,
        ]);

        $version = new ProjectVersion;
        $version->forceFill([
            'organisation_id' => $this->organisation->id,
            'project_id' => $other->id,
            'slug' => 'latest',
            'kind' => 'channel',
            'language' => 'en',
            'visibility' => AccessLevel::Public->value,
            'publish_mode' => ProjectVersion::defaultPublishModeFor('channel'),
        ])->save();

        app(Mounts::class)->attach($version, $component, '', isPrimary: true, actorId: null);

        $this->context->forget();
    }

    /** A team holding the user, with no grant: membership alone. */
    private function teamOf(User $user): Team
    {
        $this->context->for($this->organisation->id);

        $team = new Team;
        $team->forceFill([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'name' => 'Owners',
            'slug' => 'owners-'.bin2hex(random_bytes(3)),
        ])->save();

        $member = new TeamMember;
        $member->forceFill([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'team_id' => $team->id,
            'user_id' => $user->id,
        ])->save();

        $this->context->forget();

        return $team;
    }

    private function buildsOf(Component $component): int
    {
        $this->context->for($this->organisation->id);

        $count = Build::query()->where('component_id', $component->id)->count();

        $this->context->forget();

        return $count;
    }

    private function versionCalled(string $slug): ProjectVersion
    {
        $version = new ProjectVersion;
        $version->forceFill([
            'organisation_id' => $this->organisation->id,
            'project_id' => $this->project->id,
            'slug' => $slug,
            'kind' => 'channel',
            'language' => 'en',
            'visibility' => AccessLevel::Public->value,
            'publish_mode' => ProjectVersion::defaultPublishModeFor('channel'),
        ])->save();

        return $version;
    }

    private function mountsOn(ProjectVersion $version): int
    {
        $this->context->for($this->organisation->id);

        $count = ComponentMount::query()->where('project_version_id', $version->id)->count();

        $this->context->forget();

        return $count;
    }

    private function url(string $action, ?ProjectVersion $version = null): string
    {
        $version ??= $this->version;

        return "/api/v3/projects/{$this->project->slug}/versions/{$version->slug}/{$action}";
    }

    private function upload(string $marker): UploadedFile
    {
        $path = $this->archive($marker);

        return new UploadedFile($path, basename($path), 'application/gzip', test: true);
    }

    private function archive(string $marker): string
    {
        return (new ArchiveWriter)
            ->add('html/index.html', "<!doctype html><p>{$marker}</p>\n")
            ->toTarGz($this->fixtures.'/tree-'.$marker.'.tar.gz');
    }
}
