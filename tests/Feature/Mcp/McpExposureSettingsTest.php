<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Auth\ApiTokens;
use App\Auth\Capability;
use App\Auth\OrganisationContext;
use App\Auth\Role;
use App\Mcp\AgentAccess;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\PendingCommand;
use Tests\TestCase;

/**
 * 🛑 §8.24.1: "Agent access MUST be off until it is turned on at each level …
 * Exposure only narrows (§8.12.8). Every change is audited."
 */
final class McpExposureSettingsTest extends TestCase
{
    use DatabaseTransactions;

    private Organisation $organisation;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();

        $context = app(OrganisationContext::class);
        $context->spanAllOrganisations();

        $this->organisation = Organisation::query()->create(['name' => 'Exposure Co', 'slug' => 'exposure-'.bin2hex(random_bytes(3))]);
        $context->for($this->organisation->id);
        $this->project = Project::query()->create(['slug' => 'guide', 'name' => 'Guide', 'visibility' => 'public']);
        $context->forget();
    }

    public function test_everything_starts_closed(): void
    {
        $this->assertFalse(AgentAccess::installationEnabled(), 'the installation ships with MCP off');
        $this->assertFalse(AgentAccess::anonymousAllowed());

        $access = app(AgentAccess::class);
        $this->assertSame('off', $access->organisationAccess($this->organisation->fresh() ?? $this->organisation));
        $this->assertSame('inherit', $access->projectExposure($this->freshProject()));
    }

    /** The gate's whole table: three organisation choices by three project choices. */
    public function test_exposure_only_narrows_what_the_organisation_allows(): void
    {
        $table = [
            'off' => ['inherit' => false, 'exposed' => false, 'hidden' => false],
            'opt_in' => ['inherit' => false, 'exposed' => true, 'hidden' => false],
            'opt_out' => ['inherit' => true, 'exposed' => true, 'hidden' => false],
        ];

        foreach ($table as $organisation => $row) {
            foreach ($row as $project => $exposed) {
                $this->assertSame($exposed, AgentAccess::exposed($organisation, $project), $organisation.' × '.$project);
            }
        }
    }

    public function test_the_organisation_page_sets_access_for_an_administrator_audited(): void
    {
        $url = '/o/'.$this->organisation->slug.'/agents';

        $this->actingAs($this->userWith(Role::OrgMember))->get($url)->assertNotFound();
        $this->actingAs($this->userWith(Role::OrgMember))->put($url, ['agent_access' => 'opt_out'])->assertNotFound();

        $admin = $this->userWith(Role::OrgAdmin);
        $page = $this->actingAs($admin)->get($url);
        $page->assertOk();
        $this->assertSame('off', $page->viewData('page')['props']['access']['agent_access']);
        $this->assertStringEndsWith('/mcp/'.$this->organisation->slug, $page->viewData('page')['props']['access']['endpoint']);

        $this->actingAs($admin)->put($url, ['agent_access' => 'opt_in'])->assertRedirect();
        $this->actingAs($admin)->put($url, ['agent_access' => 'everyone'])->assertSessionHasErrors('agent_access');

        $this->assertSame('opt_in', DB::table('organisations')->where('id', $this->organisation->id)->value('agent_access'));
        $this->assertAudited('organisation.agent_access_updated', $this->organisation->id, 'off', 'opt_in');
    }

    public function test_the_project_page_sets_exposure_audited(): void
    {
        $url = '/o/'.$this->organisation->slug.'/projects/'.$this->project->slug.'/agents';
        $admin = $this->userWith(Role::OrgAdmin);

        $this->actingAs($admin)->put($url, ['agent_exposure' => 'exposed'])->assertRedirect();

        $this->assertSame('exposed', $this->freshProject()->getAttribute('agent_exposure'));
        $this->assertAudited('project.agent_exposure_updated', $this->project->id, 'inherit', 'exposed');

        $props = $this->actingAs($admin)->get($url)->viewData('page')['props'];
        $this->assertSame(['agent_exposure' => 'exposed', 'organisation_access' => 'off', 'exposed' => false], $props['exposure'], 'exposed, but the organisation and installation are off');
    }

    /** §8.19.1's parity: both levels through API v3. */
    public function test_the_api_reads_and_writes_both_levels(): void
    {
        $admin = $this->userWith(Role::OrgAdmin);

        $this->withToken($this->token($admin, [Capability::OrganisationView]))
            ->getJson('/api/v3/organisation/agent-access')
            ->assertOk()
            ->assertJsonPath('data.agent_access', 'off')
            ->assertJsonPath('data.installation.enabled', false);

        $this->withToken($this->token($admin, [Capability::OrganisationView]))
            ->putJson('/api/v3/organisation/agent-access', ['agent_access' => 'opt_out'])
            ->assertForbidden();

        $this->withToken($this->token($admin, [Capability::OrganisationUpdate]))
            ->putJson('/api/v3/organisation/agent-access', ['agent_access' => 'opt_out'])
            ->assertOk()
            ->assertJsonPath('data.agent_access', 'opt_out');

        config(['docup.mcp.enabled' => true]);

        $this->withToken($this->token($admin, [Capability::ProjectUpdate]))
            ->putJson('/api/v3/projects/'.$this->project->slug.'/agent-exposure', ['agent_exposure' => 'hidden'])
            ->assertOk()
            ->assertJsonPath('data.agent_exposure', 'hidden')
            ->assertJsonPath('data.exposed', false);

        $this->withToken($this->token($admin, [Capability::ProjectView]))
            ->getJson('/api/v3/projects/'.$this->project->slug.'/agent-exposure')
            ->assertOk()
            ->assertJsonPath('data.organisation_access', 'opt_out');
    }

    public function test_the_cli_shows_and_sets_both_levels(): void
    {
        $admin = $this->userWith(Role::OrgAdmin);

        /** @var PendingCommand $refused */
        $refused = $this->artisan('docup:agents', ['organisation' => $this->organisation->slug, '--access' => 'opt_in']);
        $refused->assertFailed()->run();

        /** @var PendingCommand $set */
        $set = $this->artisan('docup:agents', ['organisation' => $this->organisation->slug, '--access' => 'opt_in', '--as' => $admin->email]);
        $set->assertSuccessful()->run();
        $this->assertSame('opt_in', DB::table('organisations')->where('id', $this->organisation->id)->value('agent_access'));

        /** @var PendingCommand $exposure */
        $exposure = $this->artisan('docup:agents', ['organisation' => $this->organisation->slug, '--project' => 'guide', '--exposure' => 'exposed', '--as' => $admin->email, '--json' => true]);
        $exposure->expectsOutputToContain('"agent_exposure": "exposed"')->assertSuccessful()->run();
    }

    private function assertAudited(string $action, string $subjectId, string $before, string $after): void
    {
        $row = DB::table('audit_events')->where('action', $action)->where('subject_id', $subjectId)->first();

        $this->assertNotNull($row, $action.' is in the chain');
        $payload = json_decode((string) $row->payload, true);
        $this->assertEquals(['before' => $before, 'after' => $after], $payload, 'the chain stores keys sorted');
    }

    private function freshProject(): Project
    {
        return Project::withoutGlobalScopes()->findOrFail($this->project->id);
    }

    /** @param  list<Capability>  $capabilities */
    private function token(User $user, array $capabilities): string
    {
        $context = app(OrganisationContext::class);
        $context->for($this->organisation->id);

        [, $plaintext] = app(ApiTokens::class)->mint(
            user: $user,
            organisation: $this->organisation,
            name: 'agents-'.bin2hex(random_bytes(3)),
            capabilities: $capabilities,
        );

        $context->forget();

        return $plaintext;
    }

    private function userWith(Role $role): User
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
}
