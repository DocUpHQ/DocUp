<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Branding;

use App\Artifacts\Publisher;
use App\Auth\ApiTokens;
use App\Auth\Capability;
use App\Auth\OrganisationContext;
use App\Auth\Role;
use App\Branding\CascadeLevel;
use App\Branding\ThemeRevisions;
use App\Branding\TokenRefused;
use App\Branding\TokenRejection;
use App\Models\DomainMount;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Models\User;
use App\Projects\Projects;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Tests\Support\ArchiveWriter;
use Tests\TestCase;

/**
 * 🛑 §8.14.1's writable rungs above a project (RM-660): the organisation's
 * theme and locks, and the installation's theme that sign-in pages show.
 *
 * Before RM-660 only a project could be branded. The cascade read four rungs
 * and nothing wrote three of them, so the sign-in pages could show only
 * DocUp's defaults and no organisation could lock a colour. Each test here
 * goes through a real surface, the dashboard or API v3, and checks what a
 * reader or a sign-in page then receives.
 */
final class ThemeRungsTest extends TestCase
{
    use DatabaseTransactions;

    /** A colour no default theme uses, so its appearance can only be the theme's. */
    private const string ORGANISATION_PRIMARY = '#0f6b35';

    private OrganisationContext $context;

    private Organisation $organisation;

    private Project $project;

    private ProjectVersion $version;

    private string $host;

    private string $fixtures;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('artifacts');
        Storage::fake('branding');
        Storage::fake('theme-assets');
        Cache::flush();

        $this->fixtures = sys_get_temp_dir().'/docup-theme-rungs-'.getmypid();

        if (! is_dir($this->fixtures)) {
            mkdir($this->fixtures, 0o755, true);
        }

        $this->context = app(OrganisationContext::class);
        $this->context->spanAllOrganisations();

        $slug = 'rung-'.bin2hex(random_bytes(3));
        $this->host = $slug.'.'.$this->docsApex();

        $this->organisation = Organisation::query()->create([
            'name' => 'Rung Co',
            'slug' => 'rung-'.bin2hex(random_bytes(4)),
        ]);

        $this->context->for($this->organisation->id);

        $this->project = Project::query()->create([
            'slug' => $slug,
            'name' => 'Rung Demo',
            'visibility' => 'public',
        ]);

        $this->version = new ProjectVersion;
        $this->version->forceFill([
            'organisation_id' => $this->organisation->id,
            'project_id' => $this->project->id,
            'slug' => 'v1',
            'kind' => 'release',
            'language' => 'en',
            'visibility' => 'public',
            'ref_name' => 'v1',
            'ref_kind' => 'tag',
        ])->save();

        $this->project->forceFill(['default_version_id' => $this->version->id])->save();

        $this->giveTheProjectADefaultSubdomain($slug);
        $this->publish(['html/index.html' => '<!doctype html><title>Home</title><p>Home</p>']);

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
     * 🛑 An organisation theme drafted, previewed and published on the
     * dashboard reaches a reader of a project that has no theme of its own.
     */
    public function test_an_organisation_theme_reaches_its_projects_readers_through_the_dashboard(): void
    {
        $administrator = $this->userWithRole(Role::OrgAdmin);
        $screen = $this->appOrigin().'/o/'.$this->organisation->slug.'/theme';
        $before = $this->readerPrimary();

        $this->assertNotSame(self::ORGANISATION_PRIMARY, $before);

        $this->actingAs($administrator)->get($screen)
            ->assertOk()
            ->assertInertia(static fn (AssertableInertia $page): AssertableInertia => $page
                ->component('Organisations/Theme')
                ->where('preview', null)
                ->has('revisions', 0)
                ->where('versions', [])
                ->where('token_names', fn (mixed $names): bool => self::listed($names, 'color.brand.primary')));

        $saved = $this->actingAs($administrator)->post($screen, [
            'tokens' => (string) json_encode($this->organisationTokens()),
        ]);

        $saved->assertRedirect();
        $location = (string) $saved->headers->get('Location');
        $revision = $this->onlyRevisionAt(CascadeLevel::Organisation, (string) $this->organisation->id);

        $this->actingAs($administrator)->get($location)
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
                ->component('Organisations/Theme')
                ->where('preview.revision', $revision)
                ->where('preview.state', 'draft')
                ->where('preview.branding', fn (mixed $branding): bool => self::primaryOf($branding) === self::ORGANISATION_PRIMARY));

        $this->assertSame($before, $this->readerPrimary(), 'a saved draft changed what a reader receives');

        $this->actingAs($administrator)
            ->post($screen.'/revisions/'.$revision.'/publish', [])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertSame(self::ORGANISATION_PRIMARY, $this->readerPrimary());
    }

    /**
     * 🛑 The API half, at the token's own organisation: draft, read, preview,
     * publish and upload, and a lock published there refuses a project's
     * write to the locked token (§8.14.1).
     */
    public function test_an_organisation_theme_and_its_lock_through_the_api(): void
    {
        $token = $this->tokenFor($this->userWithRole(Role::OrgAdmin), [
            Capability::OrganisationView, Capability::OrganisationUpdate, Capability::ProjectView, Capability::ProjectUpdate,
        ]);
        $base = $this->appOrigin().'/api/v3/organisation';

        $revision = (string) $this->withToken($token)
            ->postJson($base.'/theme-revisions', [
                'tokens' => $this->organisationTokens(),
                'locks' => ['color.brand.primary'],
            ])
            ->assertCreated()
            ->assertJsonPath('data.state', 'draft')
            ->json('data.id');

        $this->withToken($token)->getJson($base.'/theme-revisions')->assertOk()->assertJsonCount(1, 'data');
        $this->withToken($token)->getJson($base.'/theme-revisions/'.$revision)->assertOk()->assertJsonPath('data.id', $revision);

        $preview = $this->withToken($token)->getJson($base.'/theme-revisions/'.$revision.'/preview')->assertOk();
        $this->assertSame(self::ORGANISATION_PRIMARY, self::primaryOf($preview->json('data.branding')));

        $this->withToken($token)
            ->postJson($base.'/theme-revisions/'.$revision.'/publish')
            ->assertOk()
            ->assertJsonPath('data.state', 'published');

        $this->assertSame(self::ORGANISATION_PRIMARY, $this->readerPrimary());

        // 🛑 The lock binds the project beneath it, through the project's own route.
        $this->withToken($token)
            ->postJson($this->appOrigin().'/api/v3/projects/'.Uuid::toText($this->project->id).'/theme-revisions', [
                'tokens' => ['color.brand.primary' => '#123456'],
            ])
            ->assertStatus(422)
            ->assertJsonPath('error', TokenRejection::PathLocked->value);

        $this->withToken($token)->post($base.'/theme-assets', [
            'file' => UploadedFile::fake()->createWithContent(
                'ignored-name.svg',
                '<svg xmlns="http://www.w3.org/2000/svg" width="8" height="8"><rect width="8" height="8"/></svg>',
            ),
            'kind' => 'logo',
            'label' => 'organisation logo',
        ], ['Accept' => 'application/json'])->assertCreated();

        $this->assertSame(1, DB::table('theme_assets')->where('scope_type', 'organisation')->where('scope_id', $this->organisation->id)->count());
    }

    /**
     * 🛑 Another organisation's revision is "not found" on this token's
     * routes: the rung is the token's organisation and nothing else.
     */
    public function test_another_organisations_revision_is_not_found(): void
    {
        $this->context->spanAllOrganisations();
        $other = Organisation::query()->create(['name' => 'Other Co', 'slug' => 'other-'.bin2hex(random_bytes(4))]);
        $theirs = ThemeRevisions::make((string) $other->id)->draft(
            level: CascadeLevel::Organisation,
            scopeId: (string) $other->id,
            organisationId: (string) $other->id,
            tokens: $this->organisationTokens(),
        );
        $this->context->forget();

        $token = $this->tokenFor($this->userWithRole(Role::OrgAdmin), [Capability::OrganisationView, Capability::OrganisationUpdate]);
        $base = $this->appOrigin().'/api/v3/organisation/theme-revisions/'.Uuid::toText($theirs->id);

        $this->withToken($token)->getJson($base)->assertNotFound();
        $this->withToken($token)->getJson($base.'/preview')->assertNotFound();
        $this->withToken($token)->postJson($base.'/publish')->assertNotFound();
        $this->assertSame('draft', (string) DB::table('theme_revisions')->where('id', $theirs->id)->value('state'));
    }

    /** A token that may only read the organisation may not draft its theme. */
    public function test_a_read_only_token_cannot_draft_the_organisation_theme(): void
    {
        $token = $this->tokenFor($this->userWithRole(Role::OrgAdmin), [Capability::OrganisationView]);

        $this->withToken($token)
            ->postJson($this->appOrigin().'/api/v3/organisation/theme-revisions', ['tokens' => $this->organisationTokens()])
            ->assertForbidden();

        $this->assertSame(0, DB::table('theme_revisions')->where('scope_type', 'organisation')->count());
    }

    /**
     * 🛑 §8.14.12: the installation theme, published on the installation's
     * screen, is what the sign-in page shows. Before RM-660 nothing could
     * write it, so the page could only ever show DocUp's defaults.
     */
    public function test_the_installation_theme_brands_the_sign_in_page(): void
    {
        $owner = $this->installationOwner();
        $screen = $this->appOrigin().'/installation/theme';

        $this->actingAs($owner)->get($screen)
            ->assertOk()
            ->assertInertia(static fn (AssertableInertia $page): AssertableInertia => $page
                ->component('Installation/Theme')
                ->has('revisions', 0));

        $this->actingAs($owner)->post($screen, [
            'tokens' => (string) json_encode(['brand.name' => 'Acme Hosting']),
        ])->assertRedirect()->assertSessionHasNoErrors();

        $revision = $this->onlyRevisionAt(CascadeLevel::Installation, null);

        $this->actingAs($owner)->post($screen.'/revisions/'.$revision.'/publish', [])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        auth()->logout();

        $login = $this->get($this->appOrigin().'/login');
        $login->assertOk();
        $this->assertStringContainsString('Acme Hosting', (string) $login->getContent());
    }

    /**
     * 🛑 Every verb of both screens is a 404 to someone without the rung's
     * capability, so neither screen confirms anything.
     */
    public function test_the_screens_are_404_without_their_capability(): void
    {
        $member = $this->userWithRole(Role::OrgMember);
        $fake = Uuid::toText(Uuid::v7());

        foreach ([$this->appOrigin().'/o/'.$this->organisation->slug.'/theme', $this->appOrigin().'/installation/theme'] as $screen) {
            $this->actingAs($member)->get($screen)->assertNotFound();
            $this->actingAs($member)->post($screen, ['tokens' => '{}'])->assertNotFound();
            $this->actingAs($member)->post($screen.'/assets', [])->assertNotFound();
            $this->actingAs($member)->post($screen.'/revisions/'.$fake.'/publish', [])->assertNotFound();
        }

        $this->assertSame(0, DB::table('theme_revisions')->whereIn('scope_type', ['organisation', 'installation'])->count());
    }

    /**
     * 🛑 §8.14.16: a project made after its organisation narrowed
     * `frame-ancestors` carries the narrowed value from its first response.
     * It read `'self'` until some theme was published again (RM-660).
     */
    public function test_a_new_project_inherits_its_organisations_frame_ancestors(): void
    {
        $revisions = ThemeRevisions::make((string) $this->organisation->id);
        $revisions->publish($revisions->draft(
            level: CascadeLevel::Organisation,
            scopeId: (string) $this->organisation->id,
            organisationId: (string) $this->organisation->id,
            tokens: ['security.frame-ancestors' => "'self' https://intranet.example.com"],
        ));

        $this->context->for($this->organisation->id);
        $made = app(Projects::class)->create((string) $this->organisation->id, 'later-'.bin2hex(random_bytes(3)), 'Later');
        $this->context->forget();

        $this->assertSame(
            "'self' https://intranet.example.com",
            DB::table('projects')->where('id', $made->id)->value('resolved_frame_ancestors'),
        );
    }

    /**
     * 🛑 A mount's revision is judged with its project's colours in the
     * cascade. The project's white text on a mount's pale page is below 3:1,
     * and was judged against the defaults' dark text instead, so it passed.
     */
    public function test_a_mount_revision_is_judged_with_its_projects_colours(): void
    {
        $project = ThemeRevisions::make((string) $this->organisation->id, (string) $this->project->id);
        $project->publish($project->draft(
            level: CascadeLevel::Project,
            scopeId: (string) $this->project->id,
            organisationId: (string) $this->organisation->id,
            tokens: [
                'color.text.primary' => ['light' => '#ffffff', 'dark' => '#ffffff'],
                'color.surface.page' => ['light' => '#000000', 'dark' => '#000000'],
            ],
        ), override: true, reason: 'fixture');

        // A request at this rung runs in its organisation, as the API's would.
        $this->context->for($this->organisation->id);
        $mount = DomainMount::query()->where('project_id', $this->project->id)->sole();

        $draft = $project->draft(
            level: CascadeLevel::Mount,
            scopeId: (string) $mount->id,
            organisationId: (string) $this->organisation->id,
            tokens: ['color.surface.page' => ['light' => '#f4f4f4', 'dark' => '#f4f4f4']],
        );

        $this->assertTrue($project->judge($draft)->refuses(), 'white text on a pale page was judged without the project');

        try {
            $project->publish($draft);
            $this->fail('the mount revision was published below 3:1');
        } catch (TokenRefused $refused) {
            $this->assertSame(TokenRejection::ContrastTooLow, $refused->rejection);
        }
    }

    // ------------------------------------------------------------- the fixtures

    /** @return array<string, mixed> */
    private function organisationTokens(): array
    {
        return ['color.brand.primary' => ['light' => self::ORGANISATION_PRIMARY, 'dark' => '#5bd98d']];
    }

    private static function listed(mixed $names, string $name): bool
    {
        $names = $names instanceof Collection ? $names->all() : $names;

        return is_array($names) && in_array($name, $names, true);
    }

    /** The primary colour a reader of v1 receives, from the chrome's own payload. */
    private function readerPrimary(): ?string
    {
        $response = TestResponse::fromBaseResponse(
            $this->app->handle(Request::create('http://'.$this->host.'/_/addons?path='.urlencode('/en/v1/'), 'GET')),
        );

        $response->assertOk();

        /** @var array<string, mixed> $payload */
        $payload = json_decode((string) $response->getContent(), true, 64, JSON_THROW_ON_ERROR);

        return self::primaryOf($payload['branding'] ?? null);
    }

    /** The light primary colour of a `branding` block, read by key: the token's name has dots. */
    private static function primaryOf(mixed $branding): ?string
    {
        $branding = $branding instanceof Collection ? $branding->toArray() : $branding;

        if (! is_array($branding)) {
            return null;
        }

        $tokens = $branding['theme']['tokens'] ?? null;
        $primary = is_array($tokens) ? ($tokens['color.brand.primary']['light'] ?? null) : null;

        return is_string($primary) ? $primary : null;
    }

    /** Absolute, for the reason ThemeJourneyTest::appOrigin() gives. */
    private function appOrigin(): string
    {
        $url = config('app.url');

        return rtrim(is_string($url) && $url !== '' ? $url : 'http://localhost', '/');
    }

    /** @param  string|null  $scopeId  raw 16 bytes; null at installation scope */
    private function onlyRevisionAt(CascadeLevel $level, ?string $scopeId): string
    {
        $ids = DB::table('theme_revisions')
            ->where('scope_type', $level->value)
            ->when($scopeId === null, static fn ($query) => $query->whereNull('scope_id'), static fn ($query) => $query->where('scope_id', $scopeId))
            ->pluck('id')
            ->all();

        $this->assertCount(1, $ids);

        return Uuid::toText((string) $ids[0]);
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

    private function installationOwner(): User
    {
        $user = User::factory()->create();

        DB::table('role_assignments')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => null,
            'subject_type' => 'user',
            'subject_id' => $user->id,
            'role' => Role::InstallationOwner->value,
            'scope_type' => 'installation',
            'scope_id' => null,
            'source' => 'manual',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $user;
    }

    /** @param  list<Capability>  $capabilities */
    private function tokenFor(User $user, array $capabilities): string
    {
        $this->context->for($this->organisation->id);

        [, $plaintext] = app(ApiTokens::class)->mint(
            user: $user,
            organisation: $this->organisation,
            name: 'rung-'.bin2hex(random_bytes(3)),
            capabilities: $capabilities,
        );

        $this->context->forget();

        return (string) $plaintext;
    }

    /** @param array<string, string> $files */
    private function publish(array $files): void
    {
        $writer = new ArchiveWriter;

        foreach ($files as $path => $contents) {
            $writer->add($path, $contents);
        }

        $archive = $writer->toTarGz($this->fixtures.'/'.bin2hex(random_bytes(4)).'.tar.gz');

        $this->version->refresh();

        /** @var Publisher $publisher */
        $publisher = app(Publisher::class);
        $publisher->publishUpload($this->version, $archive);
        $this->version->refresh();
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
