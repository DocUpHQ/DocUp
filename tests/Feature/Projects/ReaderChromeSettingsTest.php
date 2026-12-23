<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Projects;

use App\Artifacts\Publisher;
use App\Auth\ApiTokens;
use App\Auth\Capability;
use App\Auth\OrganisationContext;
use App\Auth\Role;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Models\User;
use App\Support\Uuid;
use App\Versions\VersionOrder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\ArchiveWriter;
use Tests\TestCase;

/**
 * 🛑 The per-project reader-chrome settings (RM-55 D1-03) and §8.6.5's
 * explicit version order (RM-111 A-12), over HTTP on both surfaces.
 *
 * A column set in tests with `forceFill` and by nothing else proves a
 * reader-side behaviour no operator can switch on, and every one of these
 * columns was once exactly that. These drive the API's project update and
 * the dashboard's screen and assert on what a reader's chrome receives.
 */
final class ReaderChromeSettingsTest extends TestCase
{
    use DatabaseTransactions;

    private OrganisationContext $context;

    private Organisation $organisation;

    private Project $project;

    /** @var array<string, ProjectVersion> */
    private array $versions = [];

    private string $host;

    private string $fixtures;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('artifacts');
        Storage::fake('branding');
        Cache::flush();

        $this->fixtures = sys_get_temp_dir().'/docup-reader-chrome-'.getmypid();

        if (! is_dir($this->fixtures)) {
            mkdir($this->fixtures, 0o755, true);
        }

        $this->context = app(OrganisationContext::class);
        $this->context->spanAllOrganisations();

        $slug = 'chrome-'.bin2hex(random_bytes(3));
        $this->host = $slug.'.'.$this->docsApex();

        $this->organisation = Organisation::query()->create([
            'name' => 'Chrome Co',
            'slug' => 'chrome-'.bin2hex(random_bytes(4)),
        ]);

        $this->context->for($this->organisation->id);

        $this->project = Project::query()->create([
            'slug' => $slug,
            'name' => 'Chrome Demo',
            'visibility' => 'public',
        ]);

        // Three release tags whose semver order is v10 > v2 > v1.
        foreach (['v1', 'v2', 'v10'] as $tag) {
            $version = new ProjectVersion;
            $version->forceFill([
                'organisation_id' => $this->organisation->id,
                'project_id' => $this->project->id,
                'slug' => $tag,
                'kind' => 'release',
                'language' => 'en',
                'visibility' => 'public',
                'ref_name' => $tag,
                'ref_kind' => 'tag',
            ])->save();

            $this->versions[$tag] = $version;
        }

        $this->project->forceFill(['default_version_id' => $this->versions['v1']->id])->save();

        $this->giveTheProjectADefaultSubdomain($slug);
        $this->publish($this->versions['v1'], ['html/index.html' => '<!doctype html><title>Home</title><p>Home</p>']);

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

    /** 🛑 D1-03: the API writes the settings and a reader's chrome receives them. */
    public function test_the_api_sets_reader_chrome_and_the_payload_carries_it(): void
    {
        // §8.15.12's documented default until the project chooses.
        $this->assertSame("input[type='search'], [role='search'] input", $this->addons()['search']['selector']);

        $this->withToken($this->token())
            ->patchJson($this->projectUrl(), [
                'chrome_mode' => 'api_only',
                'notify_old_version' => false,
                'addons_search_takeover' => true,
                'addons_search_selector' => '#docs-search input',
            ])
            ->assertOk()
            ->assertJsonPath('data.reader_chrome.mode', 'api_only')
            ->assertJsonPath('data.reader_chrome.notify_old_version', false)
            ->assertJsonPath('data.reader_chrome.search_takeover', true)
            ->assertJsonPath('data.reader_chrome.search_selector', '#docs-search input');

        // §8.15.12's takeover needs a search to offer in its place (RM-476).
        DB::table('projects')->where('id', $this->project->id)->update(['search_generation' => 1, 'search_policy_generation' => DB::raw('policy_generation'), 'search_indexed_at' => now()]);

        $payload = $this->addons();

        $this->assertSame('api_only', $payload['chrome_mode']);
        $this->assertTrue($payload['search']['takeover']);
        $this->assertSame('#docs-search input', $payload['search']['selector']);

        $this->assertSame(
            1,
            DB::table('audit_events')->where('action', 'project.updated')->where('subject_id', $this->project->id)->count(),
        );
    }

    /**
     * 🛑 The vocabularies and §8.15.12's selector grammar are refused by the
     * writer, with one identifier, and nothing is stored.
     *
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function refusals(): iterable
    {
        yield 'a pseudo-class selector' => [['addons_search_selector' => 'a:hover']];
        yield 'a selector with an escape' => [['addons_search_selector' => 'a\\:b']];
        yield 'a bare combinator' => [['addons_search_selector' => '>']];
        yield 'an unknown chrome mode' => [['chrome_mode' => 'overlay']];
        yield 'an unknown comparator' => [['version_comparator' => 'random']];
        yield 'an order naming a slug the project lacks' => [['version_order' => ['v1', 'v99']]];
    }

    /** @param  array<string, mixed>  $change */
    #[DataProvider('refusals')]
    public function test_a_setting_outside_its_vocabulary_is_refused(array $change): void
    {
        $before = DB::table('projects')->where('id', $this->project->id)->first();

        $this->withToken($this->token())
            ->patchJson($this->projectUrl(), $change)
            ->assertStatus(422)
            ->assertJsonPath('error', 'project.setting_refused');

        $this->assertEquals($before, DB::table('projects')->where('id', $this->project->id)->first());
    }

    /**
     * 🛑 A-12: an explicit order drives the flyout AND `stable`, as §8.6.4
     * requires of one comparator; and going back to semver re-derives
     * `stable` at once rather than at the next sync.
     */
    public function test_an_explicit_order_drives_the_flyout_and_stable_alike(): void
    {
        $token = $this->token();

        $this->withToken($token)->patchJson($this->projectUrl(), ['version_comparator' => 'semver'])->assertOk();
        $this->withToken($token)->patchJson($this->projectUrl(), ['version_order' => []])->assertOk();

        // Semver: v10 is the highest tag.
        $this->project->refresh();
        $this->assertSame(['v10', 'v2', 'v1'], $this->flyoutSlugs());

        $this->withToken($token)
            ->patchJson($this->projectUrl(), ['version_comparator' => 'custom', 'version_order' => ['v2', 'v1']])
            ->assertOk()
            ->assertJsonPath('data.version_ordering.comparator', 'custom')
            ->assertJsonPath('data.version_ordering.order', ['v2', 'v1']);

        $this->project->refresh();

        // Listed first in their listed order; the unlisted v10 below them.
        $this->assertSame(['v2', 'v1', 'v10'], $this->flyoutSlugs());
        $this->assertSame($this->versions['v2']->id, $this->project->resolved_stable_version_id);

        $this->withToken($token)->patchJson($this->projectUrl(), ['version_comparator' => 'semver'])->assertOk();

        $this->project->refresh();
        $this->assertSame($this->versions['v10']->id, $this->project->resolved_stable_version_id);
    }

    /** 🛑 D1-03 and A-12 on the dashboard, through the same writer. */
    public function test_the_dashboard_screen_reads_and_writes_the_settings(): void
    {
        $administrator = $this->userWithRole(Role::OrgAdmin);

        $this->actingAs($administrator)->get($this->screen())
            ->assertOk()
            ->assertInertia(static fn (AssertableInertia $page): AssertableInertia => $page
                ->component('Projects/ReaderChrome')
                ->where('settings.chrome_mode', 'injected')
                ->has('version_slugs', 3));

        $this->actingAs($administrator)->from($this->screen())->patch($this->screen(), [
            'chrome_mode' => 'off',
            'notify_old_version' => true,
            'notify_development_version' => false,
            'notify_pull_request' => false,
            'addons_search_takeover' => true,
            'addons_search_selector' => '',
            'version_comparator' => 'custom',
            'pin_channels_to_top' => false,
            'version_order' => ['v1', 'v10', 'v2'],
        ])->assertRedirect()->assertSessionHasNoErrors()->assertSessionHas('status');

        $stored = DB::table('projects')->where('id', $this->project->id)->first();
        $this->assertNotNull($stored);
        $this->assertSame('off', $stored->chrome_mode);
        $this->assertSame('custom', $stored->version_comparator);
        $this->assertSame(['v1', 'v10', 'v2'], json_decode((string) $stored->version_order, true));
        $this->assertNull($stored->addons_search_selector);

        // §8.15.12: with chrome off the takeover is off, whatever its switch says.
        $this->assertFalse($this->addons()['search']['takeover']);

        $this->actingAs($administrator)->from($this->screen())->patch($this->screen(), [
            'chrome_mode' => 'injected',
            'notify_old_version' => true,
            'notify_development_version' => true,
            'notify_pull_request' => true,
            'addons_search_takeover' => false,
            'addons_search_selector' => 'a:hover',
            'version_comparator' => 'semver',
            'pin_channels_to_top' => true,
            'version_order' => [],
        ])->assertSessionHasErrors('settings');
    }

    /** The screen does not confirm the project exists to a member who may not change it. */
    public function test_a_member_without_project_update_gets_a_404(): void
    {
        $auditor = $this->userWithRole(Role::OrgAuditor);

        $this->actingAs($auditor)->get($this->screen())->assertNotFound();
        $this->actingAs($auditor)->patch($this->screen(), ['chrome_mode' => 'off'])->assertNotFound();
    }

    // ------------------------------------------------------------------ helpers

    /** @return list<string> */
    private function flyoutSlugs(): array
    {
        /** @var list<ProjectVersion> $versions */
        $versions = array_values(ProjectVersion::query()->where('project_id', $this->project->id)->get()->all());

        return array_map(
            static fn (ProjectVersion $version): string => (string) $version->slug,
            app(VersionOrder::class)->forDashboard($this->project, $versions),
        );
    }

    /** @return array<string, mixed> */
    private function addons(): array
    {
        $response = TestResponse::fromBaseResponse(
            $this->app->handle(Request::create('http://'.$this->host.'/_/addons?path='.urlencode('/en/v1/'), 'GET')),
        );

        $response->assertOk();

        /** @var array<string, mixed> $payload */
        $payload = json_decode((string) $response->getContent(), true, 64, JSON_THROW_ON_ERROR);

        return $payload;
    }

    private function projectUrl(): string
    {
        return $this->appOrigin().'/api/v3/projects/'.Uuid::toText($this->project->id);
    }

    private function screen(): string
    {
        return $this->appOrigin().'/o/'.$this->organisation->slug.'/projects/'.$this->project->slug.'/reader-chrome';
    }

    /** Absolute: a reader request moves `url()`'s root to the docs host (see ThemeJourneyTest). */
    private function appOrigin(): string
    {
        $url = config('app.url');

        return rtrim(is_string($url) && $url !== '' ? $url : 'http://localhost', '/');
    }

    private function token(): string
    {
        $user = $this->userWithRole(Role::OrgAdmin);

        $this->context->for($this->organisation->id);

        [, $plaintext] = app(ApiTokens::class)->mint(
            user: $user,
            organisation: $this->organisation,
            name: 'chrome-'.bin2hex(random_bytes(3)),
            capabilities: [Capability::OrganisationView, Capability::ProjectView, Capability::ProjectUpdate],
        );

        $this->context->forget();

        return (string) $plaintext;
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

    /** @param array<string, string> $files */
    private function publish(ProjectVersion $version, array $files): void
    {
        $writer = new ArchiveWriter;

        foreach ($files as $path => $contents) {
            $writer->add($path, $contents);
        }

        $archive = $writer->toTarGz($this->fixtures.'/'.bin2hex(random_bytes(4)).'.tar.gz');

        $version->refresh();

        /** @var Publisher $publisher */
        $publisher = app(Publisher::class);
        $publisher->publishUpload($version, $archive);
    }

    private function docsApex(): string
    {
        $apex = config('docup.origins.docs');

        return is_string($apex) && $apex !== '' ? $apex : 'docup-docs.test';
    }

    private function giveTheProjectADefaultSubdomain(string $slug): void
    {
        $domainId = Uuid::v7();

        DB::table('domains')->insert([
            'id' => $domainId,
            'organisation_id' => $this->organisation->id,
            'host' => $slug.'.'.$this->docsApex(),
            'kind' => 'default_subdomain',
            'state' => 'active',
            'verified_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('domain_mounts')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'domain_id' => $domainId,
            'project_id' => $this->project->id,
            'path_prefix' => '',
            'mode' => 'canonical',
            'mount_exposure' => 'inherit',
            'position' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
