<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Installation;

use App\Auth\OrganisationContext;
use App\Http\Middleware\DashboardMaintenance;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Models\User;
use App\Operations\MaintenanceMode;
use App\Seo\PublicProjectIndex;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Phase 36's four `index` cases from the permanent abuse corpus (§9.4).
 *
 * Driven from `corpus.json` so the case text and the assertion cannot drift
 * apart, and kept separate from {@see ProjectIndexTest} because the corpus is
 * a permanent commitment and that file is free to be reorganised.
 *
 * 🛑 `index-003` is the one that was live in production for thirty-five phases,
 * and it is the only one of the four that no router-level test could have
 * caught.
 */
final class IndexCorpusTest extends TestCase
{
    use DatabaseTransactions;

    private OrganisationContext $context;

    private Organisation $organisation;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();

        $this->context = app(OrganisationContext::class);
        $this->context->spanAllOrganisations();

        $this->organisation = Organisation::query()->create([
            'name' => 'Corpus Co',
            'slug' => 'corpus-'.bin2hex(random_bytes(4)),
        ]);

        $this->context->for($this->organisation->id);
    }

    protected function tearDown(): void
    {
        $this->context->forget();

        parent::tearDown();
    }

    /** 🛑 `index-001` (§8.2.7): the count, not the name, is how this is leaked. */
    public function test_corpus_index_001_the_page_carries_no_total(): void
    {
        $case = $this->case('index-001');

        $this->assertSame('8.2.7', $case['defends']);

        $public = $this->aProject('public');
        $hidden = [$this->aProject('authenticated'), $this->aProject('members'), $this->aProject('restricted')];

        $body = (string) $this->get('https://'.$this->apex().'/')->assertOk()->getContent();

        $this->assertStringContainsString($public->slug, $body, $case['expect']);

        foreach ($hidden as $project) {
            $this->assertStringNotContainsString($project->slug, $body, $case['expect']);
        }

        /*
         * The corpus case names four tells, so all four are asserted: a total,
         * a "showing n of m", a pagination control and an empty state that
         * distinguishes "nothing is public" from "nothing exists".
         */
        foreach (['of 4', '1 of', '4 project', 'page 1', 'next page', 'private', 'hidden'] as $tell) {
            $this->assertStringNotContainsStringIgnoringCase($tell, $body, $case['expect'].' — the page says "'.$tell.'"');
        }
    }

    /**
     * 🛑 `index-002` (§8.12.23): the index does not know who is asking.
     *
     * Asserted at the seam as well as through HTTP, because the HTTP half
     * would still pass if `entries()` grew a principal parameter that the
     * controller happened not to pass.
     */
    public function test_corpus_index_002_the_index_takes_no_principal(): void
    {
        $case = $this->case('index-002');

        $this->assertSame('8.12.23', $case['defends']);

        $this->aProject('public');
        $private = $this->aProject('members');

        $anonymous = (string) $this->get('https://'.$this->apex().'/')->assertOk()->getContent();
        $member = (string) $this->actingAs(User::factory()->create())
            ->get('https://'.$this->apex().'/')
            ->assertOk()
            ->getContent();

        $this->assertSame($anonymous, $member, $case['expect']);
        $this->assertStringNotContainsString($private->slug, $member, $case['expect']);

        // 🛑 And the seam itself: no parameter at all, not a parameter with a
        // safe default. A default is a thing a caller can override.
        $method = new \ReflectionMethod(PublicProjectIndex::class, 'entries');
        $this->assertSame(
            0,
            $method->getNumberOfParameters(),
            'PublicProjectIndex::entries() grew a parameter; §8.12.23 makes this index decide 401-versus-404, so it must not be able to vary by caller',
        );
    }

    /**
     * 🛑 `index-003` (§8.11.6): a static file in the document root beats a route.
     *
     * The *cause* is checked rather than the symptom, and deliberately: the
     * symptom is only observable through the real web server, which Laravel's
     * test client bypasses — that is precisely why the defect survived
     * thirty-five phases of per-mount `robots.txt` tests all passing on the
     * correct body. The cause is one file in one directory.
     */
    public function test_corpus_index_003_no_generated_filename_sits_in_the_document_root(): void
    {
        $case = $this->case('index-003');

        $this->assertSame('8.11.6', $case['defends']);

        foreach (['robots.txt', 'sitemap.xml', 'llms.txt', 'llms-full.txt'] as $name) {
            $this->assertFileDoesNotExist(public_path($name), $case['note']);
        }

        // The control: the application answers, and says what §8.2.7 wants.
        $this->get('https://'.$this->apex().'/robots.txt')
            ->assertOk()
            ->assertSee('Sitemap: https://'.$this->apex().'/sitemap.xml', escape: false);
    }

    /** 🛑 `index-004` (§8.2.7): a 503 instead of `robots.txt` means "crawl everything". */
    public function test_corpus_index_004_the_dashboard_robots_survives_maintenance(): void
    {
        $case = $this->case('index-004');

        $this->assertSame('8.2.7', $case['defends']);

        $maintenance = DashboardMaintenance::class;
        $source = (string) file_get_contents(base_path(str_replace(['App\\', '\\'], ['app/', '/'], $maintenance).'.php'));

        $this->assertStringContainsString(
            "'dashboard.robots'",
            $source,
            $case['expect'].' — the route is exempted by NAME in DashboardMaintenance, and that name is the only thing keeping it out of the 503',
        );

        // And the route still carries that name, so the exemption still binds.
        $this->assertNotNull(
            Route::getRoutes()->getByName('dashboard.robots'),
            'the route `dashboard.robots` was renamed, which silently un-exempts it from maintenance mode',
        );

        /*
         * 🛑 And through a real maintenance window (RM-769, B58-5): the
         * source text stayed true with the exemption broken. The dashboard
         * itself is 503, as the control; robots.txt and security.txt answer.
         */
        $maintenance = app(MaintenanceMode::class);
        $maintenance->enable('Upgrading', 300);

        try {
            $this->get('/login')->assertStatus(503);
            $this->get('/robots.txt')->assertOk();
            $this->get('/.well-known/security.txt')->assertOk();
        } finally {
            $maintenance->disable();
        }
    }

    /**
     * 🛑 `index-005` (§8.9.1): the document root holds an allowlist and
     * nothing else.
     *
     * `index-003` names four files; this holds the directory, because the
     * file that shadowed every site's `/favicon.ico` (RM-313) was a fifth
     * name nobody had listed. `build/`, `hot` and `storage` are generated
     * and git-ignored, and they are skipped: Vite's names are content-hashed
     * under one prefix, and the other two exist only on a developer's machine.
     */
    public function test_corpus_index_005_the_document_root_holds_only_its_allowlist(): void
    {
        $case = $this->case('index-005');

        $this->assertSame('8.9.1', $case['defends']);
        $this->assertFileDoesNotExist(public_path('favicon.ico'), $case['note']);

        $root = public_path();
        $found = [];

        /** @var \SplFileInfo $file */
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            $relative = str_replace(DIRECTORY_SEPARATOR, '/', substr($file->getPathname(), strlen($root) + 1));

            if (preg_match('#^(build/|hot$|storage(/|$))#', $relative) === 1) {
                continue;
            }

            $found[] = $relative;
        }

        sort($found);

        $this->assertSame(['.htaccess', 'index.php'], $found, $case['expect']);
    }

    /**
     * @return array{id: string, category: string, defends: string, input: string, expect: string, note: string}
     */
    private function case(string $id): array
    {
        /** @var array{cases: list<array<string, string>>} $corpus */
        $corpus = json_decode(
            (string) file_get_contents(dirname(__DIR__, 2).'/Fixtures/AbuseCorpus/corpus.json'),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );

        foreach ($corpus['cases'] as $case) {
            if (($case['id'] ?? null) === $id) {
                /** @var array{id: string, category: string, defends: string, input: string, expect: string, note: string} $case */
                return $case;
            }
        }

        $this->fail('the corpus is append-only (§9.4) and case '.$id.' is missing');
    }

    /** A public-version, published, canonically-mounted project at the given visibility. */
    private function aProject(string $visibility): Project
    {
        $slug = 'cor'.bin2hex(random_bytes(4));

        $project = Project::query()->create([
            'slug' => $slug,
            'name' => 'Corpus '.$slug,
            'visibility' => $visibility,
        ]);

        $version = new ProjectVersion;
        $version->forceFill([
            'organisation_id' => $this->organisation->id,
            'project_id' => $project->id,
            'slug' => 'latest',
            'kind' => 'channel',
            'language' => 'en',
            'visibility' => 'public',
            'published' => true,
        ])->save();

        $manifestId = Uuid::v7();

        DB::table('project_version_manifests')->insert([
            'id' => $manifestId,
            'organisation_id' => $this->organisation->id,
            'project_version_id' => $version->id,
            'revision' => 1,
            'mounts_json' => '[]',
            'created_at' => now(),
        ]);

        $version->forceFill(['published_manifest_id' => $manifestId])->save();
        $project->forceFill(['default_version_id' => $version->id])->save();

        $domainId = Uuid::v7();

        DB::table('domains')->insert([
            'id' => $domainId,
            'organisation_id' => $this->organisation->id,
            'host' => $slug.'.'.$this->apex(),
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
            'project_id' => $project->id,
            'path_prefix' => '',
            'mode' => 'canonical',
            'mount_exposure' => 'inherit',
            'position' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Cache::flush();

        return $project;
    }

    private function apex(): string
    {
        $apex = config('docup.origins.docs');

        return is_string($apex) && $apex !== '' ? $apex : 'docup-docs.test';
    }
}
