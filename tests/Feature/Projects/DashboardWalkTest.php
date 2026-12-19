<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Projects;

use App\Auth\OrganisationContext;
use App\Auth\Role;
use App\Domains\AgreeingResolvers;
use App\Domains\DomainVerifier;
use App\Models\Organisation;
use App\Models\User;
use App\Serving\ArtifactHandoff;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\ArchiveWriter;
use Tests\Support\FakeDnsRecords;
use Tests\TestCase;

/**
 * 🛑 RM-319's exit criterion (§17 P48, D2), as one walk: **somebody with a
 * browser and no terminal creates a project, uploads a built site, makes it
 * readable and the default, and reads the page at the project's address;
 * then points a domain of their own at it and reads it there.**
 *
 * `Api\ExitCriterionWalkTest` proves the same end for a script holding a
 * token. This is that walk made with a session and the dashboard's routes
 * only, which is what the maintainer's review found missing: every step
 * existed and none could be reached from a page.
 *
 * 🛑 The DNS record the walk publishes is read off the Domains page, not
 * built here (§8.10.8): a test that wrote the record itself would prove the
 * verifier agrees with the test, not with what the page told the person to
 * publish.
 *
 * 🛑 What it does not prove is that bytes arrive: the application hands the
 * edge a header and there is no edge in a test process (§8.9.8). The CI
 * edge-driver jobs are for that. Everything up to the header is here, which
 * is all of the authorisation.
 */
final class DashboardWalkTest extends TestCase
{
    use DatabaseTransactions;

    private Organisation $organisation;

    private User $admin;

    private string $fixtures;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('artifacts');

        // The manifests are immutable and cached for ever (§10.4, §8.8.1), so
        // a second run in the same process would read the first's.
        Cache::flush();

        $this->fixtures = sys_get_temp_dir().'/docup-dashboard-walk-'.getmypid();

        if (! is_dir($this->fixtures)) {
            mkdir($this->fixtures, 0o755, true);
        }

        $context = app(OrganisationContext::class);
        $context->spanAllOrganisations();

        $this->organisation = Organisation::query()->create([
            'name' => 'Walk Co',
            'slug' => 'dwalk-'.bin2hex(random_bytes(4)),
        ]);

        $this->admin = User::factory()->create();

        DB::table('role_assignments')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'subject_type' => 'user',
            'subject_id' => $this->admin->id,
            'role' => Role::OrgAdmin->value,
            'scope_type' => 'organisation',
            'scope_id' => $this->organisation->id,
            'source' => 'manual',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $context->forget();
    }

    protected function tearDown(): void
    {
        app(OrganisationContext::class)->forget();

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

    public function test_a_person_creates_a_project_uploads_a_site_and_reads_it_at_its_address(): void
    {
        $slug = 'walk'.bin2hex(random_bytes(3));

        /*
         * 🛑 Whole addresses, on the dashboard's own host. A test request for
         * a bare path goes to whichever host the last request was for, and
         * this walk reads the documentation host in between: the dashboard
         * does not exist there (§8.9.4), so a bare path after such a read is
         * a 404 that says nothing about the dashboard.
         */
        $dashboard = 'http://'.(string) config('docup.origins.app');
        $org = $dashboard.'/o/'.$this->organisation->slug;
        $project = $org.'/projects/'.$slug;

        $this->actingAs($this->admin);

        // ---- the project, from the list's "New project"
        $this->get($org.'/projects')->assertOk()->assertInertia(
            fn (AssertableInertia $inertia): AssertableInertia => $inertia->where('can_create', true),
        );

        $this->post($org.'/projects', [
            'slug' => $slug,
            'name' => 'Handbook',
            'visibility' => 'public',
            'versioning_scheme' => 'lang_and_version',
        ])->assertRedirect($project);

        // The new project's page offers the three pages this walk uses.
        $this->get($project)->assertOk()->assertInertia(
            fn (AssertableInertia $inertia): AssertableInertia => $inertia
                ->where('nav.items.1.key', 'versions')
                ->where('nav.items.2.key', 'builds')
                ->where('nav.items.3.key', 'domains'),
        );

        // ---- a version, with nothing in it yet
        $this->post($project.'/versions', ['slug' => 'latest', 'kind' => 'channel', 'language' => 'en'])
            ->assertSessionHasNoErrors();

        $version = $this->versionRow($project, 'latest');
        $this->assertFalse($version['published']);
        $this->assertNull($version['url'], 'a version with nothing published has nothing to read');

        // ---- the built site (§8.19.6)
        $this->post($project.'/versions/'.$version['uuid'].'/uploads', ['archive' => $this->archive()])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status', __('dashboard.versions.upload_published', ['version' => 'latest']));

        // ---- readable by anyone, and the one the project's address leads to
        $this->put($project.'/versions/'.$version['uuid'].'/visibility', ['visibility' => 'public'])
            ->assertSessionHasNoErrors();
        $this->put($project.'/versions/'.$version['uuid'].'/default')->assertSessionHasNoErrors();

        $apex = config('docup.origins.docs');
        $this->assertIsString($apex);
        $home = $slug.'.'.$apex;

        $version = $this->versionRow($project, 'latest');
        $this->assertTrue($version['published']);
        $this->assertTrue($version['is_default']);
        $this->assertSame('public', $version['visibility']);
        $this->assertSame('https://'.$home.'/en/latest/', $version['url'], 'the page links to where the version is read');

        // ---- and the page, read at the address the Versions page gave
        $this->assertServes('http://'.$home.'/en/latest/');

        // ---- the build that upload made is on the Builds page, and opens
        $builds = $this->pageProp($project.'/builds', 'builds');
        $this->assertCount(1, $builds);
        $this->assertSame('published', $builds[0]['state']);
        $this->assertSame('latest', $builds[0]['version']);

        $this->get($dashboard.$builds[0]['href'])->assertOk()->assertInertia(
            fn (AssertableInertia $inertia): AssertableInertia => $inertia
                ->component('Projects/Build')
                ->where('build.id', $builds[0]['id'])
                ->where('build.state', 'published')
                ->where('build.files', 3)
                ->where('build.failure', null),
        );

        // ---- a domain of their own: added unproven, with the record to publish
        $host = 'docs.'.$slug.'.example';

        $this->post($project.'/domains', ['host' => $host])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status', __('dashboard.domains.added_pending', ['host' => $host]));

        $address = $this->addressRow($project, $host);
        $this->assertSame('pending', $address['state']);
        $this->assertSame('CNAME', $address['dns']['required'][0]['type']);
        $this->assertSame($host, $address['dns']['required'][0]['name']);

        // 🛑 §8.10.4: nothing is served before proof.
        $this->getExactly('http://'.$host.'/en/latest/')->assertNotFound();

        // Checked before the record exists: refused in words, and still pending.
        $this->bindResolvers([new FakeDnsRecords('alpha'), new FakeDnsRecords('beta')], $apex);
        $this->post($project.'/domains/'.$address['domain'].'/verify')->assertSessionHasErrors(['verify']);
        $this->assertSame('pending', $this->addressRow($project, $host)['state']);

        // The person publishes what the page showed, and checks again.
        $record = $address['dns']['required'][0];
        $this->bindResolvers([
            (new FakeDnsRecords('alpha'))->withCname($record['name'], $record['value']),
            (new FakeDnsRecords('beta'))->withCname($record['name'], $record['value']),
        ], $apex);

        $this->post($project.'/domains/'.$address['domain'].'/verify')
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status', __('dashboard.domains.verified', ['host' => $host]));

        $proved = $this->addressRow($project, $host);
        $this->assertContains($proved['state'], ['verified', 'active']);
        // RM-343: a proved domain is re-checked daily, so its records stay to hand; only the panel goes.
        $this->assertFalse($proved['waiting'], 'a proved domain is no longer waiting');
        $this->assertSame($record, $proved['dns']['required'][0], 'a proved domain keeps the records it must keep published');

        $this->assertServes('http://'.$host.'/en/latest/');

        // ---- and taken away again: the address stops, the project's own stays
        $this->delete($project.'/domains/mounts/'.$proved['mount'])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status', __('dashboard.domains.removed', ['host' => $host]));

        $this->getExactly('http://'.$host.'/en/latest/')->assertNotFound();
        $this->assertServes('http://'.$home.'/en/latest/');
    }

    /**
     * The page is handed to the edge: a 200 carrying the internal redirect to
     * the build's `index.html`.
     *
     * 🛑 §8.9.8: a header, not a body. Documentation bytes never traverse PHP,
     * and an assertion on the body here would assert the opposite of the
     * architecture.
     */
    private function assertServes(string $url): void
    {
        $page = $this->getExactly($url);
        $page->assertOk();

        $accel = (string) $page->headers->get('X-Accel-Redirect');

        $this->assertStringStartsWith(ArtifactHandoff::INTERNAL_PREFIX.'/builds/', $accel, $url);
        $this->assertStringEndsWith('/html/index.html', $accel, $url);
    }

    /**
     * A GET that preserves the path exactly, trailing slash included.
     * `$this->get()` trims it, and §8.9.7 makes `/en/latest/` and
     * `/en/latest` different requests.
     *
     * @return TestResponse<Response>
     */
    private function getExactly(string $url): TestResponse
    {
        return TestResponse::fromBaseResponse($this->app->handle(Request::create($url, 'GET')));
    }

    /** @param  list<FakeDnsRecords>  $resolvers */
    private function bindResolvers(array $resolvers, string $apex): void
    {
        $this->app->bind(
            DomainVerifier::class,
            static fn (): DomainVerifier => new DomainVerifier(new AgreeingResolvers($resolvers), $apex),
        );
    }

    /** @return array<string, mixed> one version as the Versions page is sent it */
    private function versionRow(string $project, string $slug): array
    {
        foreach ($this->pageProp($project.'/versions', 'versions') as $row) {
            if ($row['slug'] === $slug) {
                return $row;
            }
        }

        $this->fail('the Versions page does not list '.$slug);
    }

    /** @return array<string, mixed> one address as the Domains page is sent it */
    private function addressRow(string $project, string $host): array
    {
        foreach ($this->pageProp($project.'/domains', 'addresses') as $row) {
            if ($row['host'] === $host) {
                return $row;
            }
        }

        $this->fail('the Domains page does not list '.$host);
    }

    /** @return list<array<string, mixed>> */
    private function pageProp(string $url, string $prop): array
    {
        $value = [];

        $this->get($url)->assertOk()->assertInertia(
            static function (AssertableInertia $inertia) use (&$value, $prop): void {
                /** @var list<array<string, mixed>> $value */
                $value = $inertia->toArray()['props'][$prop];
            },
        );

        return $value;
    }

    private function archive(): UploadedFile
    {
        $path = (new ArchiveWriter)
            ->add('html/index.html', "<!doctype html><html><body>walk</body></html>\n")
            ->add('html/guide.html', "<!doctype html><p>guide</p>\n")
            ->add('html/assets/site.css', "body{color:#222}\n")
            ->toTarGz($this->fixtures.'/walk.tar.gz');

        return new UploadedFile($path, basename($path), 'application/gzip', test: true);
    }
}
