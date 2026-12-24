<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Operations;

use App\Artifacts\Publisher;
use App\Auth\OrganisationContext;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Operations\MaintenanceMode;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\ArchiveWriter;
use Tests\TestCase;

/**
 * 🛑 §17 Phase 36's exit criterion: "maintenance mode takes the dashboard down
 * while documentation keeps serving."
 *
 * §15.3 calls it "achievable, valuable, and worth saying out loud", so it is
 * proven here the only way that means anything: a real published tree, fetched
 * over HTTP on a real documentation host, returning 200 at the same moment the
 * dashboard returns 503.
 *
 * The fixture is the one `Tests\Feature\Serving\DocumentServingTest` uses,
 * because the claim is about the WHOLE serving path and a shortcut that skipped
 * the resolver would be proving something else.
 */
final class MaintenanceModeTest extends TestCase
{
    use DatabaseTransactions;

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
        Cache::flush();

        $this->maintenance()->disable();

        $this->fixtures = sys_get_temp_dir().'/docup-maintenance-'.getmypid();

        if (! is_dir($this->fixtures)) {
            mkdir($this->fixtures, 0o755, true);
        }

        $this->context = app(OrganisationContext::class);
        $this->context->spanAllOrganisations();

        $slug = 'maint-'.bin2hex(random_bytes(3));
        $this->host = $slug.'.'.$this->docsApex();

        $this->organisation = Organisation::query()->create([
            'name' => 'Maintenance Co',
            'slug' => 'maint-'.bin2hex(random_bytes(4)),
        ]);

        $this->context->for($this->organisation->id);

        $this->project = Project::query()->create([
            'slug' => $slug,
            'name' => 'Maintenance Demo',
            'visibility' => 'public',
        ]);

        $this->version = new ProjectVersion;
        $this->version->forceFill([
            'organisation_id' => $this->organisation->id,
            'project_id' => $this->project->id,
            'slug' => 'latest',
            'kind' => 'channel',
            'language' => 'en',
            'visibility' => 'public',
        ])->save();

        $this->project->forceFill(['default_version_id' => $this->version->id])->save();

        $this->giveTheProjectADefaultSubdomain($slug);
        $this->publish();
    }

    protected function tearDown(): void
    {
        $this->maintenance()->disable();
        $this->context->forget();

        foreach ((array) glob($this->fixtures.'/*') as $file) {
            if (is_string($file)) {
                unlink($file);
            }
        }

        if (is_dir($this->fixtures)) {
            rmdir($this->fixtures);
        }

        parent::tearDown();
    }

    /**
     * 🛑 The exit criterion, in one test.
     *
     * The dashboard is 503 and the documentation is 200, at the same time, on
     * the same installation, with the same flag file.
     */
    public function test_the_dashboard_is_down_while_documentation_keeps_serving(): void
    {
        $this->maintenance()->enable('Upgrading the schema', 600);

        $dashboard = $this->get('/login');
        $dashboard->assertStatus(503);
        $dashboard->assertSee('Upgrading the schema', false);

        $document = $this->getExactly('http://'.$this->host.'/en/latest/');

        $this->assertSame(200, $document->getStatusCode(), 'documentation stopped serving');
        $this->assertNotSame(
            '',
            (string) $document->headers->get('X-Accel-Redirect'),
            'the document was not handed off to the edge'
        );
    }

    /** With the flag gone, the dashboard answers again. */
    public function test_the_dashboard_returns_when_maintenance_ends(): void
    {
        $this->maintenance()->enable('brief', 60);
        $this->get('/login')->assertStatus(503);

        $this->assertTrue($this->maintenance()->disable());
        $this->get('/login')->assertStatus(200);
    }

    /**
     * 🛑 `no-store`, so a 503 does not outlive the window.
     *
     * A cached 503 keeps the dashboard "down" for whoever happened to ask
     * during maintenance, and clears by itself later — a failure that affects
     * some users, cannot be reproduced, and has no log line. §9.3.2 also
     * forbids a public cache directive on private content, and this is both.
     */
    public function test_the_503_is_never_cacheable(): void
    {
        $this->maintenance()->enable('Upgrading', 900);

        $response = $this->get('/login');

        $response->assertStatus(503);
        $response->assertHeader('Retry-After', '900');

        $cacheControl = (string) $response->headers->get('Cache-Control');

        $this->assertStringContainsString('no-store', $cacheControl);
        $this->assertStringNotContainsString('public', $cacheControl);
        $this->assertStringContainsString('noindex', $response->getContent() ?: '');
    }

    /**
     * 🛑 The health probes answer, or a planned window becomes a crash loop.
     *
     * A liveness probe that gets a 503 makes the orchestrator restart the
     * container in the middle of the migration maintenance mode was turned on
     * to cover. The self-test is also the instrument an operator uses during
     * the window to decide whether the upgrade worked.
     */
    public function test_the_health_probes_still_answer(): void
    {
        $this->maintenance()->enable('Upgrading', 300);

        $this->get('/_/health')->assertStatus(200);
        $this->get('/_/health/ready')->assertStatus(200);

        /*
         * 🛑 The self-test is asserted on its own body and on the absence of
         * the maintenance header, never on 200. It answers 503 on a perfectly
         * healthy installation that has not booted a runner since the spool
         * existed, because §8.5.12's "never run" is deliberately reported as a
         * failure. A 200 here would therefore be an assertion about the build
         * posture of whatever machine the suite runs on, not about maintenance
         * mode — and CI proved it: the baseline gate has builds enabled and no
         * runner, so the probe answered 503 and this test read an honest verdict
         * as interception.
         */
        $selfTest = $this->get('/_/health/self-test');

        $selfTest->assertHeaderMissing('X-DocUp-Maintenance');
        $this->assertArrayHasKey('sandbox_isolation', (array) $selfTest->json());
    }

    /**
     * 🛑 The write API goes down with the dashboard.
     *
     * §8.19.1's API publishes versions and rolls back pointers. Running either
     * against a schema mid-migration is the event maintenance mode exists to
     * prevent, so the API is refused too — and refused as JSON, because an
     * HTML error page arriving where an object was expected is a parse error
     * rather than a legible 503.
     */
    public function test_the_write_api_is_refused_as_json(): void
    {
        $this->maintenance()->enable('Upgrading', 120);

        $response = $this->getJson('/api/v3/projects');

        $response->assertStatus(503);
        $response->assertJsonPath('error', 'maintenance');
        $response->assertJsonPath('retry_after', 120);

        // 🛑 The build routes too, which kept reading tables mid-migration (RM-808, B22-8).
        $this->getJson('/api/v3/builds/'.Uuid::toText(Uuid::v7()).'/log')->assertStatus(503)->assertJsonPath('error', 'maintenance');
    }

    /**
     * 🛑 Every bearer-token `api/v3` route runs the same four first: proxy
     * trust, §8.14.16's headers, §8.9.5's host check and this maintenance
     * switch. The build routes ran only the first (RM-808, B22-8). The
     * session API in routes/web.php has the `web` group's own classes for
     * the same four, so it is not walked here.
     */
    public function test_every_api_route_runs_the_same_front(): void
    {
        $missing = [];
        $walked = 0;

        foreach (Route::getRoutes()->getRoutes() as $route) {
            $middleware = $route->gatherMiddleware();

            if (! str_starts_with($route->uri(), 'api/v3') || array_intersect(['api.token', 'api.token:optional'], $middleware) === []) {
                continue;
            }

            $walked++;

            foreach (['docup.trust_proxies', 'docup.security_headers', 'docup.dashboard_host', 'docup.maintenance'] as $required) {
                if (! in_array($required, $middleware, true)) {
                    $missing[] = $route->uri().' lacks '.$required;
                }
            }
        }

        $this->assertSame([], $missing);
        $this->assertGreaterThan(100, $walked, 'the walk found the token API');
    }

    /**
     * 🛑 The framework's own maintenance mode is not how this works.
     *
     * `php artisan down` writes `storage/framework/down` and Laravel's global
     * `PreventRequestsDuringMaintenance` 503s EVERY route, documentation
     * included. Reaching for the familiar command would turn every upgrade
     * into a documentation outage — and it would look like it worked, because
     * the dashboard would indeed be down. This asserts the product cannot drift
     * into it.
     */
    public function test_laravel_global_maintenance_mode_is_not_used(): void
    {
        $bootstrap = (string) file_get_contents(base_path('bootstrap/app.php'));

        /*
         * The registration, not the word: bootstrap/app.php NAMES this class in
         * a comment, to say why it is absent. A check that could not tell a
         * warning from a use would punish the comment.
         */
        $this->assertStringNotContainsString('PreventRequestsDuringMaintenance::class', $bootstrap);

        foreach (['app', 'routes', 'bootstrap'] as $directory) {
            foreach ($this->phpFiles(base_path($directory)) as $file) {
                $source = (string) file_get_contents($file);

                $this->assertStringNotContainsString(
                    "Artisan::call('down'",
                    $source,
                    basename($file)." uses Laravel's global maintenance mode, which would 503 documentation too (§15.3)"
                );
            }
        }

        $this->assertStringNotContainsString('/down', MaintenanceMode::FILE);
    }

    /**
     * 🛑 The flag is a FILE, and it works with no database and no cache.
     *
     * Maintenance mode covers a migration, so it has to be readable while the
     * schema is mid-change. A flag stored in the thing it is signalling about
     * is not a flag.
     */
    public function test_the_flag_needs_neither_the_database_nor_the_cache(): void
    {
        $this->maintenance()->enable('Upgrading', 300);

        $this->assertFileExists(MaintenanceMode::path());

        Cache::flush();
        DB::disconnect();

        $state = (new MaintenanceMode)->state();

        $this->assertIsArray($state);
        $this->assertSame('Upgrading', $state['reason']);
    }

    /**
     * 🛑 A corrupt flag file means maintenance is ON.
     *
     * Existence is the signal and the contents are only the explanation. The
     * alternative is a half-migrated schema serving a dashboard because a JSON
     * file lost its closing brace.
     */
    public function test_a_corrupt_flag_keeps_the_dashboard_down(): void
    {
        $this->maintenance()->enable('Upgrading', 300);
        file_put_contents(MaintenanceMode::path(), '{"reason": ');

        $state = $this->maintenance()->state();

        $this->assertIsArray($state);
        $this->assertSame(MaintenanceMode::UNREADABLE, $state['reason']);
        $this->get('/login')->assertStatus(503);
    }

    /**
     * 🛑 A mistyped state is an error, not a reassuring no-op.
     *
     * `docup:maintenance of` is an operator trying to bring the dashboard back.
     * Printing "the dashboard is up" and exiting zero is how it stays down.
     */
    public function test_a_mistyped_state_fails(): void
    {
        $this->maintenance()->enable('Upgrading', 300);

        $this->assertSame(1, Artisan::call('docup:maintenance', ['state' => 'of']));

        $this->assertTrue($this->maintenance()->active(), 'a typo brought the dashboard back');
    }

    /**
     * 🛑 Under --json the whole of standard output is JSON, on the warning
     * path too: the warning that the audit log did not take the switch was
     * printed ahead of the object, and a deployment's parser failed though
     * the switch had worked (RM-801, B25-14).
     */
    public function test_json_output_stays_json_when_the_audit_log_cannot_take_the_switch(): void
    {
        config(['docup.audit.key' => null]);
        $output = new BufferedOutput;

        $this->assertSame(0, Artisan::call('docup:maintenance', ['state' => 'on', '--json' => true], $output));

        $decoded = json_decode($output->fetch(), true);
        $this->assertIsArray($decoded, 'standard output was not one JSON value');
        $this->assertTrue($decoded['active']);
        $this->assertTrue($this->maintenance()->active());
    }

    private function maintenance(): MaintenanceMode
    {
        return app(MaintenanceMode::class);
    }

    /**
     * A GET that preserves the path exactly, trailing slash included.
     *
     * §8.9.7 makes `/en/latest/` and `/en/latest` different requests, and
     * Laravel's `get()` helper trims the slash — so a test using it would
     * assert the redirect and call it the document.
     */
    private function getExactly(string $url): Response
    {
        return $this->app->handle(Request::create($url, 'GET'));
    }

    private function docsApex(): string
    {
        $apex = config('docup.origins.docs');

        return is_string($apex) && $apex !== '' ? $apex : 'docup-docs.test';
    }

    /** Publish a small tree through the real §8.8 path. */
    private function publish(): void
    {
        $archive = (new ArchiveWriter)
            ->add('html/index.html', "<!doctype html><html><body>maintenance demo</body></html>\n")
            ->toTarGz($this->fixtures.'/tree.tar.gz');

        $this->context->for($this->organisation->id);

        /** @var Publisher $publisher */
        $publisher = app(Publisher::class);
        $publisher->publishUpload($this->version, $archive);

        $this->context->forget();
    }

    /** §8.10.2: the first mount for a project is `mode='canonical'`. */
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

        $this->context->forget();
    }

    /**
     * Every `.php` file under a directory.
     *
     * @return list<string>
     */
    private function phpFiles(string $directory): array
    {
        $found = [];
        $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory));

        foreach ($items as $item) {
            if ($item instanceof \SplFileInfo && $item->getExtension() === 'php') {
                $found[] = $item->getPathname();
            }
        }

        return $found;
    }
}
