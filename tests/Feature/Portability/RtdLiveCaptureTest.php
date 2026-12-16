<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Portability;

use App\Artifacts\Publisher;
use App\Auth\AccessLevel;
use App\Auth\OrganisationContext;
use App\Domains\Domains;
use App\Egress\AddressGuard;
use App\Egress\EgressOptions;
use App\Egress\HardenedEgressClient;
use App\Egress\IpAddressClassifier;
use App\Models\Domain;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Portability\ImportOptions;
use App\Portability\ImportReport;
use App\Portability\PortabilityRefused;
use App\Portability\RtdApiSource;
use App\Portability\RtdArchiveSource;
use App\Portability\RtdImporter;
use App\Portability\RtdSource;
use App\Projects\Projects;
use App\Support\Origins;
use App\Versions\VersionOperations;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\ArchiveWriter;
use Tests\Support\FakeDnsResolver;
use Tests\Support\FakeTransport;
use Tests\TestCase;

/**
 * §17's criterion against what Read the Docs really answers: "Importing the
 * captured Read the Docs project reproduces its versions … and every imported
 * URL resolves" (RM-193).
 *
 * The fixture is a real public project, read with no token and anonymised
 * (tests/Fixtures/rtd-live/README.md). {@see RtdImportTest} covers what this
 * project does not have.
 */
final class RtdLiveCaptureTest extends TestCase
{
    use DatabaseTransactions;

    private const string CAPTURE = __DIR__.'/../../Fixtures/rtd-live';

    private const string API = 'https://app.readthedocs.org/api/v3/projects/northwind-docs/';

    private Organisation $organisation;

    private string $archive;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('artifacts');
        Cache::flush();
        $this->archive = sys_get_temp_dir().'/docup-rtd-'.bin2hex(random_bytes(6)).'.tar.gz';

        app(OrganisationContext::class)->spanAllOrganisations();
        $this->organisation = Organisation::query()->create([
            'name' => 'Northwind',
            'slug' => 'northwind-'.bin2hex(random_bytes(4)),
        ]);
        app(OrganisationContext::class)->for($this->organisation->id);
    }

    protected function tearDown(): void
    {
        app(OrganisationContext::class)->forget();

        if (is_file($this->archive)) {
            unlink($this->archive);
        }

        parent::tearDown();
    }

    /** @return iterable<string, array{0: bool}> */
    public static function sources(): iterable
    {
        yield 'the API, through the hardened client' => [true];
        yield 'the saved responses' => [false];
    }

    /**
     * 🛑 A project read with no token imports, and says what it could not see.
     * It used to stop: Read the Docs answers 401 for the redirects, and one
     * refusal abandoned the whole import.
     */
    #[DataProvider('sources')]
    public function test_a_real_project_read_without_a_token_imports_and_reports_the_missing_redirects(bool $live): void
    {
        $report = $this->import($live ? $this->api() : new RtdArchiveSource(self::CAPTURE));

        $this->assertSame(
            [[
                'rtd' => 'northwind-docs',
                'project' => 'northwind-docs',
                'versioning_scheme' => 'lang_and_version',
                'language' => 'en',
                'versions' => 2,
                'default_version' => 'latest',
                'repository' => 'https://github.com/northwind/northwind-docs.git',
            ]],
            $report->projects(),
        );
        $this->assertSame(
            ['latest' => true, 'master' => false],
            ProjectVersion::query()->where('project_id', $this->project()->id)->orderBy('slug')->pluck('active', 'slug')->all(),
        );

        $findings = implode("\n", array_column($report->findings(), 'detail'));
        $this->assertStringContainsString('redirects not imported', $findings);
        $this->assertStringContainsString('DOCUP_RTD_TOKEN', $findings);
        $this->assertStringContainsString('imported private', $findings);
    }

    /**
     * 🛑 Every URL Read the Docs was serving, requested: at the project's
     * address here and, once the domain is verified and mounted, at its own.
     * Nobody can read any of it until the operator opens it (§8.2.10).
     */
    public function test_every_url_the_project_served_still_resolves(): void
    {
        $this->import(new RtdArchiveSource(self::CAPTURE));
        $project = $this->project();
        $latest = 'https://northwind-docs.'.Origins::normalise((string) config('docup.origins.docs')).'/en/latest/';

        // The migration guide's three steps, in its order.
        $this->getExactly($latest)->assertNotFound();
        app(Projects::class)->setVisibility($project, AccessLevel::Public);
        $this->publishToEveryActiveVersion($project);
        $this->getExactly($latest)->assertNotFound();

        foreach (ProjectVersion::query()->where('project_id', $project->id)->get() as $version) {
            app(VersionOperations::class)->setVisibility($version, AccessLevel::Public);
        }

        $own = Domain::query()->where('host', 'docs.northwind.example')->firstOrFail();
        $own->forceFill(['state' => 'active', 'verified_at' => now()])->save();
        app(Domains::class)->mount($own, $project);

        $served = array_column(
            array_filter($this->captured('versions')['results'], static fn (array $version): bool => $version['active'] && $version['built']),
            'urls',
        );
        $this->assertNotSame([], $served);

        $apex = Origins::normalise((string) config('docup.origins.docs'));
        app(OrganisationContext::class)->forget();

        foreach ($served as $urls) {
            $path = (string) parse_url((string) $urls['documentation'], PHP_URL_PATH);

            foreach (['northwind-docs.'.$apex, 'docs.northwind.example'] as $host) {
                $this->getExactly("https://{$host}{$path}")->assertOk();
                $this->getExactly("https://{$host}{$path}index.html")->assertOk();
                // Read the Docs sends the root to the default version.
                $this->getExactly("https://{$host}/")->assertRedirectContains('/en/latest/');
            }
        }

        // And the version Read the Docs never built is not served either.
        $this->getExactly('https://docs.northwind.example/en/master/')->assertNotFound();
    }

    /** A token that is refused elsewhere than the redirects still stops the import. */
    public function test_a_refusal_for_anything_else_stops_the_import(): void
    {
        $this->expectException(PortabilityRefused::class);
        $this->expectExceptionMessage('portability.source_denied: /api/v3/projects/northwind-docs/versions/?limit=50 answered 403 (anonymous; set DOCUP_RTD_TOKEN)');

        $this->api(versions: 403)->versions('northwind-docs');
    }

    /** A server that fails over the redirects is not a server that hides them. */
    public function test_a_failure_reading_the_redirects_is_not_taken_for_a_refusal(): void
    {
        $this->expectException(PortabilityRefused::class);
        $this->expectExceptionMessage('portability.source_unreachable: /api/v3/projects/northwind-docs/redirects/?limit=50 answered 503');

        $this->api(redirects: 503)->redirects('northwind-docs');
    }

    /** 🛑 A saved error page is refused, and not read as a project with no versions. */
    public function test_a_saved_error_is_not_an_empty_list(): void
    {
        $directory = sys_get_temp_dir().'/docup-rtd-capture-'.bin2hex(random_bytes(6));
        mkdir($directory);
        file_put_contents($directory.'/northwind-docs.versions.json', '{"detail": "Not found."}');

        try {
            $this->expectException(PortabilityRefused::class);
            $this->expectExceptionMessage('holds no list of versions');

            (new RtdArchiveSource($directory))->versions('northwind-docs');
        } finally {
            unlink($directory.'/northwind-docs.versions.json');
            rmdir($directory);
        }
    }

    private function import(RtdSource $source): ImportReport
    {
        return app(RtdImporter::class)->import($this->organisation, 'northwind-docs', $source, new ImportOptions(dryRun: false));
    }

    /** The captured answers, at the addresses and with the statuses they came with. */
    private function api(int $versions = 200, int $redirects = 401): RtdApiSource
    {
        $transport = (new FakeTransport)->json(self::API, $this->captured('project'));

        foreach (['versions' => $versions, 'redirects' => $redirects, 'subprojects' => 200, 'translations' => 200] as $part => $status) {
            $transport->json(self::API.$part.'/?limit=50', $this->captured($part), $status);
        }

        return new RtdApiSource(
            client: new HardenedEgressClient(
                new AddressGuard((new FakeDnsResolver)->stable('app.readthedocs.org', ['93.184.216.34']), new IpAddressClassifier),
                $transport,
                new EgressOptions(allowedSchemes: ['https'], allowedPorts: [443], timeoutSeconds: 5, maxResponseBytes: 262144, enforceAddressPolicy: true),
            ),
            sleep: static fn (int $microseconds): null => null,
        );
    }

    /** @return array<string, mixed> */
    private function captured(string $part): array
    {
        $decoded = json_decode((string) file_get_contents(self::CAPTURE."/northwind-docs.{$part}.json"), true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($decoded);

        return $decoded;
    }

    private function project(): Project
    {
        return Project::query()->where('organisation_id', $this->organisation->id)->where('slug', 'northwind-docs')->firstOrFail();
    }

    /**
     * A GET with its trailing slash: `$this->get()` trims one, and §8.9.7
     * makes `/en/latest/` and `/en/latest` different requests.
     *
     * @return TestResponse<Response>
     */
    private function getExactly(string $url): TestResponse
    {
        return TestResponse::fromBaseResponse($this->app->handle(Request::create($url)));
    }

    private function publishToEveryActiveVersion(Project $project): void
    {
        (new ArchiveWriter)
            ->add('html/index.html', '<!doctype html><title>Home</title><p>Home</p>')
            ->toTarGz($this->archive);

        foreach (ProjectVersion::query()->where('project_id', $project->id)->where('active', true)->get() as $version) {
            app(Publisher::class)->publishUpload($version, $this->archive);
        }
    }
}
