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
use App\Http\Controllers\Projects\ThemeController;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Models\User;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\ViewErrorBag;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\ArchiveWriter;
use Tests\TestCase;

/**
 * 🛑 Phase 43's exit criterion for RM-19 (D1-01): "an operator brands a
 * project without writing code: draft → preview on one version → publish →
 * a reader sees it", through the dashboard **and** through API v3.
 *
 * The branding services once had no caller outside the tests, so every
 * branding test proved a service an installation could not reach. This
 * one drives the routes an operator drives and asserts on the payload a
 * reader's chrome receives, `/_/addons`, so the chain is proven from the
 * operator's request to the reader's response with nothing in between
 * assumed.
 */
final class ThemeJourneyTest extends TestCase
{
    use DatabaseTransactions;

    /** A colour no default theme uses, so its appearance can only be the draft's. */
    private const string DRAFT_PRIMARY = '#0f6b35';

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

        $this->fixtures = sys_get_temp_dir().'/docup-theme-journey-'.getmypid();

        if (! is_dir($this->fixtures)) {
            mkdir($this->fixtures, 0o755, true);
        }

        $this->context = app(OrganisationContext::class);
        $this->context->spanAllOrganisations();

        $slug = 'brand-'.bin2hex(random_bytes(3));
        $this->host = $slug.'.'.$this->docsApex();

        $this->organisation = Organisation::query()->create([
            'name' => 'Brand Co',
            'slug' => 'brand-'.bin2hex(random_bytes(4)),
        ]);

        $this->context->for($this->organisation->id);

        $this->project = Project::query()->create([
            'slug' => $slug,
            'name' => 'Brand Demo',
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

    /** 🛑 The API half: draft → preview on v1 → publish → the reader sees it. */
    public function test_an_operator_brands_a_project_through_the_api(): void
    {
        $token = $this->tokenFor($this->administrator());
        $base = $this->appOrigin().'/api/v3/projects/'.Uuid::toText($this->project->id);

        $before = $this->readerPrimary();
        $this->assertNotSame(self::DRAFT_PRIMARY, $before);

        $revision = (string) $this->withToken($token)
            ->postJson($base.'/theme-revisions', ['tokens' => $this->draftTokens()])
            ->assertCreated()
            ->assertJsonPath('data.state', 'draft')
            ->json('data.id');

        // The preview on one version shows the draft...
        $preview = $this->withToken($token)
            ->getJson($base.'/theme-revisions/'.$revision.'/preview?version=v1')
            ->assertOk()
            ->assertJsonPath('data.version', 'v1')
            ->assertJsonPath('data.state', 'draft');

        $this->assertSame(self::DRAFT_PRIMARY, self::primaryOf($preview->json('data.branding')));

        // ...and a reader still receives what they received before.
        $this->assertSame($before, $this->readerPrimary());

        $this->withToken($token)
            ->postJson($base.'/theme-revisions/'.$revision.'/publish')
            ->assertOk()
            ->assertJsonPath('data.state', 'published');

        $this->assertSame(self::DRAFT_PRIMARY, $this->readerPrimary());
    }

    /** 🛑 The dashboard half, through the screen's own routes. */
    public function test_an_operator_brands_a_project_through_the_dashboard(): void
    {
        $administrator = $this->administrator();
        $before = $this->readerPrimary();

        $this->actingAs($administrator)->get($this->screen())
            ->assertOk()
            ->assertInertia(static fn (AssertableInertia $page): AssertableInertia => $page
                ->component('Projects/Theme')
                ->where('preview', null)
                ->has('revisions', 0));

        $saved = $this->actingAs($administrator)->post($this->screen(), [
            'tokens' => (string) json_encode($this->draftTokens()),
            'version' => 'v1',
        ]);

        $saved->assertRedirect();
        $location = (string) $saved->headers->get('Location');
        $this->assertStringContainsString('preview=', $location);
        $this->assertStringContainsString('version=v1', $location);

        $revision = $this->onlyRevisionId();

        $this->actingAs($administrator)->get($location)
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
                ->component('Projects/Theme')
                ->where('preview.revision', $revision)
                ->where('preview.version', 'v1')
                ->where('preview.state', 'draft')
                ->where('preview.branding', fn (mixed $branding): bool => self::primaryOf($branding) === self::DRAFT_PRIMARY));

        $this->assertSame($before, $this->readerPrimary(), 'a saved draft changed what a reader receives');

        $this->actingAs($administrator)
            ->post($this->screen().'/revisions/'.$revision.'/publish', [])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertSame(self::DRAFT_PRIMARY, $this->readerPrimary());
    }

    /**
     * 🛑 §8.14.5 on the dashboard: below 3:1 is refused with the reason, and
     * an override needs a reason before it publishes. `#979797` on the
     * default white page is 2.92:1 — ThemePublishTest's fixture.
     */
    public function test_the_dashboard_refuses_low_contrast_until_overridden_with_a_reason(): void
    {
        $administrator = $this->administrator();

        $this->actingAs($administrator)->post($this->screen(), [
            'tokens' => (string) json_encode(['color.text.primary' => ['light' => '#979797', 'dark' => '#e7eaf0']]),
        ])->assertRedirect();

        $revision = $this->onlyRevisionId();
        $publish = $this->screen().'/revisions/'.$revision.'/publish';

        $this->actingAs($administrator)->from($this->screen())->post($publish, [])
            ->assertSessionHasErrors('publish');

        $this->actingAs($administrator)->from($this->screen())->post($publish, ['override_contrast' => true])
            ->assertSessionHasErrors('reason');

        $this->assertSame('draft', $this->stateOf($revision));

        $this->actingAs($administrator)->from($this->screen())
            ->post($publish, ['override_contrast' => true, 'reason' => 'Brand guidelines, reviewed by accessibility'])
            ->assertSessionHasNoErrors();

        $this->assertSame('published', $this->stateOf($revision));
    }

    /** §8.14.6 on the dashboard: a draft is validated when it is saved. */
    public function test_the_dashboard_refuses_an_unknown_token_and_text_that_is_not_json(): void
    {
        $administrator = $this->administrator();

        $this->actingAs($administrator)->from($this->screen())
            ->post($this->screen(), ['tokens' => (string) json_encode(['color.not-a-token' => '#ffffff'])])
            ->assertSessionHasErrors('tokens');

        $this->actingAs($administrator)->from($this->screen())
            ->post($this->screen(), ['tokens' => '{not json'])
            ->assertSessionHasErrors('tokens');

        $this->assertSame(0, DB::table('theme_revisions')->where('scope_id', $this->project->id)->count());
    }

    /**
     * 🛑 The screen does not confirm the project exists to someone who may not
     * brand it: a 404 on every verb, as on the analytics screen.
     */
    public function test_a_member_without_project_update_gets_a_404_on_every_verb(): void
    {
        $auditor = $this->userWithRole(Role::OrgAuditor);

        $this->actingAs($auditor)->get($this->screen())->assertNotFound();
        $this->actingAs($auditor)->post($this->screen(), ['tokens' => '{}'])->assertNotFound();
        $this->actingAs($auditor)->post($this->screen().'/assets', [])->assertNotFound();
        $this->actingAs($auditor)->post($this->screen().'/revisions/'.Uuid::toText(Uuid::v7()).'/publish', [])
            ->assertNotFound();
    }

    /**
     * §8.14.11 on both surfaces: an upload is stored by content hash, its own
     * filename is discarded, and the SVG sanitiser's removals are reported.
     */
    public function test_an_asset_uploaded_on_either_surface_is_listed_by_its_hash(): void
    {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="8" height="8" onload="alert(1)"><rect width="8" height="8"/></svg>';

        $token = $this->tokenFor($this->administrator());
        $base = $this->appOrigin().'/api/v3/projects/'.Uuid::toText($this->project->id);

        $stored = $this->withToken($token)->post($base.'/theme-assets', [
            'file' => UploadedFile::fake()->createWithContent('../../etc/evil.svg', $svg),
            'kind' => 'logo',
            'label' => 'Logo',
        ], ['Accept' => 'application/json'])->assertCreated();

        $hash = (string) $stored->json('data.content_hash');
        $this->assertSame('image/svg+xml', $stored->json('data.media_type'));
        $this->assertNotSame([], $stored->json('data.removed'), 'the onload handler was not reported as removed');

        $this->withToken($token)->getJson($base.'/theme-assets')
            ->assertOk()
            ->assertJsonPath('data.0.content_hash', $hash)
            ->assertJsonMissingPath('data.0.removed');

        $this->actingAs($this->administrator())->from($this->screen())->post($this->screen().'/assets', [
            'file' => UploadedFile::fake()->createWithContent('favicon.svg', $svg),
            'kind' => 'logo',
            'label' => 'Same bytes',
        ])->assertSessionHasNoErrors()->assertSessionHas('status');

        $this->actingAs($this->administrator())->get($this->screen())
            ->assertInertia(static fn (AssertableInertia $page): AssertableInertia => $page
                ->where('assets.0.content_hash', $hash));
    }

    /**
     * 🛑 RM-661 (§8.14.3): a token edit on the Theme page keeps the live
     * revision's chrome, e-mail slots and locks. A draft from the page held
     * none of them, so publishing it deleted what the API had published.
     */
    public function test_a_dashboard_edit_keeps_the_live_chrome_email_and_locks(): void
    {
        $revisions = ThemeRevisions::make($this->project->organisation_id, $this->project->id);
        $live = $revisions->draft(
            level: CascadeLevel::Project,
            scopeId: $this->project->id,
            organisationId: $this->project->organisation_id,
            tokens: [],
            locks: ['color.brand.primary'],
            chrome: ['navigation' => [['label' => 'Guide', 'href' => '/en/v1/']], 'not_found' => ['heading' => 'Lost?', 'body' => 'Try the guide.']],
            email: ['greeting' => 'Hello from the team'],
        );
        $revisions->publish($live);

        $this->actingAs($this->administrator())->post($this->screen(), ['tokens' => (string) json_encode($this->draftTokens())])
            ->assertSessionHasNoErrors();

        $draft = DB::table('theme_revisions')->where('scope_id', $this->project->id)->where('state', 'draft')->first();
        $this->assertNotNull($draft);
        $this->assertSame(['color.brand.primary'], json_decode((string) $draft->locks, true), '🛑 the locks were dropped');
        $this->assertSame('Lost?', json_decode((string) $draft->chrome, true)['not_found']['heading'] ?? null, '🛑 the chrome was dropped');
        $this->assertSame('Hello from the team', json_decode((string) $draft->email, true)['greeting'] ?? null, '🛑 the e-mail slots were dropped');
    }

    /**
     * 🛑 The page lists the newest revisions and the live one, with only the
     * table's columns. It sent every revision ever saved, tokens and chrome
     * included, so it slowed with every save (RM-806, B21-15).
     */
    public function test_the_page_lists_the_newest_revisions_and_the_live_one(): void
    {
        $revisions = ThemeRevisions::make($this->project->organisation_id, $this->project->id);
        $draft = fn () => $revisions->draft(
            level: CascadeLevel::Project,
            scopeId: $this->project->id,
            organisationId: $this->project->organisation_id,
            tokens: [],
        );

        $revisions->publish($draft());

        for ($i = 0; $i < 59; $i++) {
            $draft();
        }

        $this->actingAs($this->administrator())->get($this->screen())
            ->assertOk()
            ->assertInertia(static fn (AssertableInertia $page): AssertableInertia => $page
                ->has('revisions', ThemeController::REVISIONS_SHOWN + 1)
                ->where('revisions_total', 60)
                ->where('revisions.0.revision_number', 60)
                ->where('revisions.'.ThemeController::REVISIONS_SHOWN.'.state', 'published')
                ->missing('revisions.0.tokens'));
    }

    /**
     * 🛑 RM-659 (§8.14.7): the value the dashboard gives after an upload is
     * one a token accepts. It said to use the content hash, which the
     * grammar refuses as unknown_asset, and showed the id nowhere.
     */
    public function test_the_value_the_upload_gives_is_accepted_by_a_token(): void
    {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="8" height="8"><rect width="8" height="8"/></svg>';
        $administrator = $this->administrator();

        $this->actingAs($administrator)->from($this->screen())->post($this->screen().'/assets', [
            'file' => UploadedFile::fake()->createWithContent('logo.svg', $svg),
            'kind' => 'logo',
            'label' => 'Logo',
        ])->assertSessionHasNoErrors();

        $status = session('status');
        $this->assertIsString($status);
        $this->assertSame(1, preg_match('/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/', $status, $match), 'the message names no asset id: '.$status);
        $value = $match[0] ?? '';

        $this->actingAs($administrator)->from($this->screen())
            ->post($this->screen(), ['tokens' => (string) json_encode(['asset.logo' => $value])])
            ->assertSessionHasNoErrors();

        $this->actingAs($administrator)->get($this->screen())
            ->assertInertia(static fn (AssertableInertia $page): AssertableInertia => $page->where('assets.0.id', $value));
    }

    /**
     * RM-380: an upload over its kind's cap is refused from its size, before
     * anything reads it, on both surfaces.
     *
     * PHP accepts a 1 GB body because a documentation archive needs one, and
     * both controllers read the upload into memory before the intake measured
     * it. The fake reports 2 MB and holds no bytes, so only a refusal made
     * from the size says `asset_too_large`: one made after reading would see
     * an empty file.
     */
    public function test_an_oversized_upload_is_refused_before_it_is_read(): void
    {
        $token = $this->tokenFor($this->administrator());
        $base = $this->appOrigin().'/api/v3/projects/'.Uuid::toText($this->project->id);

        $this->withToken($token)->post($base.'/theme-assets', [
            'file' => UploadedFile::fake()->create('logo.png', 2048),
            'kind' => 'logo',
            'label' => 'Too big',
        ], ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertSee('asset_too_large');

        $this->actingAs($this->administrator())->from($this->screen())->post($this->screen().'/assets', [
            'file' => UploadedFile::fake()->create('logo.png', 2048),
            'kind' => 'logo',
            'label' => 'Too big',
        ])->assertSessionHasErrors('file');

        $errors = session('errors');
        $this->assertInstanceOf(ViewErrorBag::class, $errors);
        $this->assertStringStartsWith('asset_too_large', $errors->first('file'));
    }

    // ------------------------------------------------------------------ helpers

    /** @return array<string, array{light: string, dark: string}> */
    private function draftTokens(): array
    {
        return ['color.brand.primary' => ['light' => self::DRAFT_PRIMARY, 'dark' => '#5bd98d']];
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

    /**
     * The light primary colour of a `branding` block. Read by key rather than
     * by a dotted path, because the token's own name contains dots.
     */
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

    private function screen(): string
    {
        return $this->appOrigin().'/o/'.$this->organisation->slug.'/projects/'.$this->project->slug.'/theme';
    }

    /**
     * 🛑 Absolute, because a test request's relative URL is resolved through
     * `url()`, whose root is the LAST request the kernel handled — and
     * {@see self::readerPrimary()} hands it the docs host. A relative
     * dashboard URL after a reader request is therefore a docs-host request,
     * which the serving layer answers with its 404, and the test would read
     * that as the screen refusing the operator.
     */
    private function appOrigin(): string
    {
        $url = config('app.url');

        return rtrim(is_string($url) && $url !== '' ? $url : 'http://localhost', '/');
    }

    private function onlyRevisionId(): string
    {
        $ids = DB::table('theme_revisions')->where('scope_id', $this->project->id)->pluck('id')->all();

        $this->assertCount(1, $ids);

        return Uuid::toText((string) $ids[0]);
    }

    private function stateOf(string $revision): string
    {
        return (string) DB::table('theme_revisions')->where('id', Uuid::toBytes($revision))->value('state');
    }

    private function administrator(): User
    {
        return $this->userWithRole(Role::OrgAdmin);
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

    private function tokenFor(User $user): string
    {
        $this->context->for($this->organisation->id);

        [, $plaintext] = app(ApiTokens::class)->mint(
            user: $user,
            organisation: $this->organisation,
            name: 'brand-'.bin2hex(random_bytes(3)),
            capabilities: [Capability::OrganisationView, Capability::ProjectView, Capability::ProjectUpdate],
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
