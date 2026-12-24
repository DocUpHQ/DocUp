<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\OpenApi;

use App\Artifacts\Publisher;
use App\Auth\ApiTokens;
use App\Auth\Capability;
use App\Auth\OrganisationContext;
use App\Auth\Role;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Models\User;
use App\Projects\ApiReferenceSettings;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\PendingCommand;
use Illuminate\Testing\TestResponse;
use Tests\Support\ArchiveWriter;
use Tests\TestCase;

/**
 * 🛑 §8.23.4: "The renderer — `redoc` (default) or `swagger_ui` — is
 * server-side state, set per project with a per-reference override keyed by
 * component and reference name, in the dashboard and the API (§8.19.1)."
 *
 * Both surfaces, one service: the dashboard's page and API v3's routes write
 * through {@see ApiReferenceSettings}, so each case here asserts what the
 * reader's loader would be told, and the audit row.
 */
final class ApiReferenceSettingsTest extends TestCase
{
    use DatabaseTransactions;

    private OrganisationContext $context;

    private Organisation $organisation;

    private Project $project;

    private User $administrator;

    private string $component;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('artifacts');
        Cache::flush();

        $this->context = app(OrganisationContext::class);
        $this->context->spanAllOrganisations();

        $this->organisation = Organisation::query()->create([
            'name' => 'Reference Co',
            'slug' => 'reference-'.bin2hex(random_bytes(4)),
        ]);

        $this->context->for($this->organisation->id);

        $this->project = Project::query()->create([
            'slug' => 'reference-'.bin2hex(random_bytes(3)),
            'name' => 'Reference Demo',
            'visibility' => 'public',
        ]);

        $version = new ProjectVersion;
        $version->forceFill([
            'organisation_id' => $this->organisation->id,
            'project_id' => $this->project->id,
            'slug' => 'latest',
            'kind' => 'channel',
            'language' => 'en',
            'visibility' => 'public',
        ])->save();

        $archive = (new ArchiveWriter)
            ->add('openapi/petstore.json', (string) file_get_contents(dirname(__DIR__, 2).'/Fixtures/openapi/swagger-2.0.json'))
            ->toTarGz(sys_get_temp_dir().'/docup-reference-settings-'.bin2hex(random_bytes(4)).'.tar.gz');

        $outcome = app(Publisher::class)->publishUpload($version, $archive);
        @unlink($archive);

        $this->component = Uuid::toText((string) $outcome->build?->component_id);
        $this->administrator = $this->userWithRole(Role::OrgAdmin);

        $this->context->forget();
    }

    protected function tearDown(): void
    {
        $this->context->forget();

        parent::tearDown();
    }

    public function test_the_page_lists_each_reference_and_the_viewer_that_draws_it(): void
    {
        $response = $this->actingAs($this->administrator)->get($this->url());
        $response->assertOk();

        $props = $this->props($response);

        $this->assertSame('redoc', $props['default_renderer'], 'ReDoc is the default (§8.23.4)');
        $this->assertSame(['redoc', 'swagger_ui'], $props['renderers']);
        $this->assertSame('petstore', $props['references'][0]['name']);
        $this->assertSame('Swagger 2.0 fixture', $props['references'][0]['title']);
        $this->assertSame(['latest'], $props['references'][0]['versions']);
        $this->assertNull($props['references'][0]['renderer']);
        $this->assertSame('redoc', $props['references'][0]['effective_renderer']);
        $this->assertContains('api-references', array_column($props['nav']['items'], 'key'));
    }

    public function test_the_project_default_and_an_override_are_written_and_audited(): void
    {
        $this->actingAs($this->administrator)->put($this->url(), ['renderer' => 'swagger_ui'])->assertRedirect();
        $this->assertSame('swagger_ui', $this->resolved());

        $this->actingAs($this->administrator)->put($this->url().'/'.$this->component.'/petstore', ['renderer' => 'redoc'])->assertRedirect();
        $this->assertSame('redoc', $this->resolved(), 'the override wins');

        $this->actingAs($this->administrator)->put($this->url().'/'.$this->component.'/petstore', ['renderer' => null])->assertRedirect();
        $this->assertSame('swagger_ui', $this->resolved(), 'a cleared override inherits the project default');

        $this->context->spanAllOrganisations();
        $audits = DB::table('audit_events')->where('action', 'project.api_reference_settings_updated')->where('subject_id', $this->project->id)->count();
        $this->context->forget();

        $this->assertSame(3, $audits, 'every write is audited (§8.22.4)');
    }

    /**
     * 🛑 A page view that stored the old settings after a change cannot keep
     * them. It read them before the change committed and wrote them after the
     * forget, with no expiry, so a removed origin stayed allowed (RM-794,
     * B07-16). The change moves to a new epoch, and the late write lands
     * under the old one.
     */
    public function test_a_late_write_of_the_old_settings_is_not_read(): void
    {
        $this->actingAs($this->administrator)->put($this->url(), ['renderer' => 'swagger_ui'])->assertRedirect();
        $this->assertSame('swagger_ui', $this->resolved());

        $key = new \ReflectionMethod(ApiReferenceSettings::class, 'cacheKey');
        $before = (string) $key->invoke(null, $this->project->id);
        $stale = Cache::get($before);

        $this->actingAs($this->administrator)->put($this->url(), ['renderer' => 'redoc'])->assertRedirect();

        // The slower page view stores what it read before the change.
        Cache::forever($before, $stale);

        $this->assertSame('redoc', $this->resolved(), 'the old settings were read back');
    }

    public function test_an_unknown_renderer_or_reference_is_refused(): void
    {
        $this->actingAs($this->administrator)->put($this->url(), ['renderer' => 'scalar'])->assertSessionHasErrors('renderer');
        $this->actingAs($this->administrator)->put($this->url().'/'.$this->component.'/missing', ['renderer' => 'redoc'])->assertNotFound();
        $this->actingAs($this->administrator)->put($this->url().'/'.Uuid::toText(Uuid::v7()).'/petstore', ['renderer' => 'redoc'])->assertNotFound();

        $this->assertSame('redoc', $this->resolved());
    }

    public function test_a_person_without_project_update_cannot_see_or_change_it(): void
    {
        $auditor = $this->userWithRole(Role::InstallationAuditor);

        $this->actingAs($auditor)->get($this->url())->assertNotFound();
        $this->actingAs($auditor)->put($this->url(), ['renderer' => 'swagger_ui'])->assertNotFound();

        $this->assertSame('redoc', $this->resolved());
    }

    /** §8.19.1's parity: the same setting through API v3. */
    public function test_the_api_reads_and_writes_the_same_setting(): void
    {
        $read = $this->withToken($this->token([Capability::ProjectView]))
            ->getJson('/api/v3/projects/'.$this->project->slug.'/api-references')
            ->assertOk();
        $this->assertSame('redoc', $read->json('data.default_renderer'));
        $this->assertSame('petstore', $read->json('data.references.0.name'));

        $this->withToken($this->token([Capability::ProjectView]))
            ->putJson('/api/v3/projects/'.$this->project->slug.'/api-references/renderer', ['renderer' => 'swagger_ui'])
            ->assertForbidden();

        $this->withToken($this->token([Capability::ProjectUpdate]))
            ->putJson('/api/v3/projects/'.$this->project->slug.'/api-references/renderer', ['renderer' => 'swagger_ui'])
            ->assertOk()
            ->assertJsonPath('data.default_renderer', 'swagger_ui');

        $this->withToken($this->token([Capability::ProjectUpdate]))
            ->putJson('/api/v3/projects/'.$this->project->slug.'/api-references/'.$this->component.'/petstore/renderer', ['renderer' => 'redoc'])
            ->assertOk()
            ->assertJsonPath('data.references.0.renderer', 'redoc');

        $this->assertSame('redoc', $this->resolved());
    }

    /** §8.23.7 through API v3 and the CLI: validated, and the installation's own origins refused. */
    public function test_try_it_out_is_set_through_the_api_and_the_cli(): void
    {
        $path = '/api/v3/projects/'.$this->project->slug.'/api-references/'.$this->component.'/petstore/try-it-out';

        $this->withToken($this->token([Capability::ProjectUpdate]))
            ->putJson($path, ['origins' => ['https://api.example.com']])
            ->assertOk()
            ->assertJsonPath('data.references.0.try_it_out_origins', ['https://api.example.com']);

        $dashboard = config('docup.origins.app');
        $this->assertIsString($dashboard);

        $this->withToken($this->token([Capability::ProjectUpdate]))
            ->putJson($path, ['origins' => ['https://'.$dashboard]])
            ->assertStatus(422)
            ->assertJsonPath('error', 'invalid_origins');

        $this->withToken($this->token([Capability::ProjectView]))
            ->putJson($path, ['origins' => []])
            ->assertForbidden();

        $key = (string) DB::table('components')->where('id', Uuid::toBytes($this->component))->value('key');
        $this->renderer([
            'project' => $this->organisation->slug.'/'.$this->project->slug,
            '--reference' => $key.'/petstore',
            '--try-it-out' => '',
            '--as' => (string) $this->administrator->email,
        ])->assertSuccessful();

        $this->assertSame([], app(ApiReferenceSettings::class)->resolve($this->project->id, Uuid::toBytes($this->component), 'petstore')['try_it_out_origins']);
    }

    /**
     * 🛑 A viewer and --try-it-out in one run are refused, and neither is
     * changed. The viewer was dropped while the command reported success
     * (RM-801, B25-19).
     */
    public function test_a_viewer_with_try_it_out_is_refused_and_changes_nothing(): void
    {
        $key = (string) DB::table('components')->where('id', Uuid::toBytes($this->component))->value('key');
        $settings = app(ApiReferenceSettings::class);
        $before = $settings->resolve($this->project->id, Uuid::toBytes($this->component), 'petstore');

        $this->renderer([
            'project' => $this->organisation->slug.'/'.$this->project->slug,
            'renderer' => 'swagger_ui',
            '--reference' => $key.'/petstore',
            '--try-it-out' => 'https://api.example.com',
            '--as' => (string) $this->administrator->email,
        ])->assertFailed()->run();

        $this->assertSame($before, $settings->resolve($this->project->id, Uuid::toBytes($this->component), 'petstore'));
    }

    /** The same setting from the host, through the same service and audit row. */
    public function test_the_cli_lists_and_sets_the_renderer(): void
    {
        $project = $this->organisation->slug.'/'.$this->project->slug;
        $email = (string) $this->administrator->email;

        $this->renderer(['project' => $project])
            ->expectsOutputToContain('Project default: redoc')
            ->assertSuccessful();

        $this->renderer(['project' => $project, 'renderer' => 'swagger_ui'])
            ->assertFailed();

        $this->renderer(['project' => $project, 'renderer' => 'swagger_ui', '--as' => $email])
            ->assertSuccessful();
        $this->assertSame('swagger_ui', $this->resolved());

        $key = (string) DB::table('components')->where('id', Uuid::toBytes($this->component))->value('key');

        $this->renderer(['project' => $project, 'renderer' => 'redoc', '--reference' => $key.'/petstore', '--as' => $email])
            ->assertSuccessful();
        $this->assertSame('redoc', $this->resolved());

        $this->renderer(['project' => $project, 'renderer' => 'inherit', '--reference' => $key.'/petstore', '--as' => $email])
            ->assertSuccessful();
        $this->assertSame('swagger_ui', $this->resolved());

        $this->renderer(['project' => $project, 'renderer' => 'scalar', '--as' => $email])
            ->assertFailed();
    }

    /** @param  array<string, string>  $parameters */
    private function renderer(array $parameters): PendingCommand
    {
        $command = $this->artisan('docup:api-references:renderer', $parameters);
        $this->assertInstanceOf(PendingCommand::class, $command);

        return $command;
    }

    private function resolved(): string
    {
        return app(ApiReferenceSettings::class)->resolve($this->project->id, Uuid::toBytes($this->component), 'petstore')['renderer'];
    }

    private function url(): string
    {
        return '/o/'.$this->organisation->slug.'/projects/'.$this->project->slug.'/api-references';
    }

    /**
     * @param  TestResponse<Response>  $response
     * @return array<string, mixed>
     */
    private function props(TestResponse $response): array
    {
        $page = $response->viewData('page');
        $this->assertIsArray($page);
        $this->assertIsArray($page['props']);

        return $page['props'];
    }

    /** @param  list<Capability>  $capabilities */
    private function token(array $capabilities): string
    {
        $this->context->for($this->organisation->id);

        [, $plaintext] = app(ApiTokens::class)->mint(
            user: $this->administrator,
            organisation: $this->organisation,
            name: 'reference-'.bin2hex(random_bytes(3)),
            capabilities: $capabilities,
        );

        $this->context->forget();

        return $plaintext;
    }

    private function userWithRole(Role $role): User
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
