<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Builds;

use App\Artifacts\ArtifactReaper;
use App\Artifacts\ArtifactStore;
use App\Auth\OrganisationContext;
use App\Builds\BuildPipeline;
use App\Builds\BuildTrigger;
use App\Builds\FailureCatalogue;
use App\Builds\Log\BuildLogArchive;
use App\Builds\ManualBuilds;
use App\Builds\Runner\Spool;
use App\Builds\Stage;
use App\Builds\WaitingRequests;
use App\Composition\Components;
use App\Composition\CompositionRejection;
use App\Composition\SelectorResolver;
use App\Credentials\CredentialKind;
use App\Credentials\CredentialVault;
use App\Egress\DnsResolver;
use App\Egress\Transport;
use App\Models\Build;
use App\Models\BuildRequest;
use App\Models\BuildSource;
use App\Models\BuildStep;
use App\Models\Component;
use App\Models\ComponentMount;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Models\Repository;
use App\Models\User;
use App\Models\VersionPreview;
use App\Serving\ManifestReader;
use App\Source\Provider;
use App\Source\RepositoryConnector;
use App\Support\Uuid;
use App\Versions\VersionOperations;
use App\Webhooks\IntegrationSecrets;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\AbuseCorpus;
use Tests\Support\FakeDnsResolver;
use Tests\Support\FakeRunner;
use Tests\Support\FakeTransport;
use Tests\TestCase;

/**
 * BuildPipeline::run() from the trigger to the published version, with a
 * stand-in runner answering the spool (§8.5.1, §8.5.6).
 *
 * EndToEndBuildTest does this against the real runner and a real repository,
 * and skips without them. The stages after the fetch are the pipeline's own
 * decisions — refuse an empty output, publish, record the outcome, reuse a
 * fragment — and they need no container to be checked, so they are checked
 * here in every run, the mutation job included (§9.4).
 */
final class PipelineThroughAFakeRunnerTest extends TestCase
{
    use DatabaseTransactions;

    private const CLONE_URL = 'https://github.com/acme/handbook';

    private const string REFERENCE_URL = 'https://github.com/acme/reference';

    private const COMMIT = 'a1b2c3d4e5f60718293a4b5c6d7e8f9001122334';

    private const string TOKEN = 'test-token-for-a-private-repository';

    /** §8.4.2's Read the Docs build keys, which DocUp accepts and does not act on (RM-369). */
    private const string RTD_BUILD_KEYS = "version: 2\nbuild:\n  os: ubuntu-24.04\n  tools:\n    python: \"3.12\"\n  apt_packages:\n    - graphviz\n";

    /** What the tag `v1.0` and the branch `my-change` name, apart from `main`. */
    private const string OTHER_COMMIT = 'f0e1d2c3b4a5968778695a4b3c2d1e0f11223344';

    private FakeRunner $runner;

    private FakeTransport $transport;

    private ProjectVersion $version;

    private Component $component;

    private Repository $repository;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('artifacts');

        config()->set('builds.enabled', true);
        config()->set('builds.spool', sys_get_temp_dir().'/docup-fake-runner-'.bin2hex(random_bytes(6)));

        $spool = Spool::fromConfig();
        $spool->ensure();
        $spool->writeSelfTest(true, 'supplied by '.self::class);
        $this->app->instance(Spool::class, $spool);

        // The Plan stage resolves the branch to a commit over the network
        // (RefResolver); this is the advertisement a git server would send.
        $this->transport = (new FakeTransport)->raw(
            self::CLONE_URL.'/info/refs?service=git-upload-pack',
            self::advertisement(self::COMMIT, 'main'),
            200,
            ['content-type' => ['application/x-git-upload-pack-advertisement']],
        );
        $this->app->instance(Transport::class, $this->transport);
        $this->app->instance(DnsResolver::class, (new FakeDnsResolver)->stable('github.com', ['140.82.112.3']));

        $context = app(OrganisationContext::class);
        $context->spanAllOrganisations();

        $organisation = Organisation::query()->create([
            'name' => 'Fake Runner Co',
            'slug' => 'fakerun-'.bin2hex(random_bytes(4)),
        ]);

        $context->for($organisation->id);

        $slug = 'fakerun-'.bin2hex(random_bytes(3));

        $project = Project::query()->create(['slug' => $slug, 'name' => 'Handbook', 'visibility' => 'public']);

        $this->version = new ProjectVersion;
        $this->version->forceFill([
            'organisation_id' => $organisation->id,
            'project_id' => $project->id,
            'slug' => 'latest',
            'kind' => 'channel',
            'language' => 'en',
            'visibility' => 'public',
        ])->save();

        $project->forceFill(['default_version_id' => $this->version->id])->save();

        $this->component = Component::query()->create(['key' => $slug, 'name' => 'Handbook', 'min_access' => 'public']);

        $mount = new ComponentMount;
        $mount->forceFill([
            'organisation_id' => $organisation->id,
            'project_version_id' => $this->version->id,
            'component_id' => $this->component->id,
            'mount_path' => '',
            'is_primary' => true,
            'min_access_snapshot' => 'public',
        ])->save();

        $connector = app(RepositoryConnector::class);
        $this->repository = $repository = $connector->connect(
            organisationId: $organisation->id,
            url: self::CLONE_URL,
            provider: Provider::GitHub,
            providerRepoId: '424242',
        );
        $repository->forceFill(['default_branch' => 'main'])->save();
        $connector->attach($repository, $this->component, '');

        $this->runner = (new FakeRunner($spool, self::COMMIT))->start();
    }

    protected function tearDown(): void
    {
        $this->runner->stop();

        app(OrganisationContext::class)->forget();

        parent::tearDown();
    }

    public function test_a_build_runs_every_stage_and_publishes_what_the_runner_exported(): void
    {
        [$request, $build] = $this->build();

        $this->assertSame('published', $build->state, $this->explain($build));
        $this->assertNotNull($build->finished_at, 'Finalise stamps the finish');

        $request->refresh();
        $this->assertSame('completed', $request->state);
        $this->assertSame($build->id, $request->build_id, 'the request names the build that settled it');

        [$states, $reasons] = $this->steps($build);

        foreach ([Stage::Admit, Stage::Plan, Stage::Fetch, Stage::ValidateConfig, Stage::Build,
            Stage::Collect, Stage::Store, Stage::Publish, Stage::Finalise] as $stage) {
            $this->assertSame('succeeded', $states[$stage->value] ?? null, $stage->value.' did not succeed');
        }

        // The inferred toolchain has nothing to install, so no environment job.
        $this->assertSame('skipped', $states[Stage::Environment->value] ?? null);
        $this->assertSame('skipped.nothing_to_install', $reasons[Stage::Environment->value] ?? null);
        $this->assertSame('skipped', $states[Stage::Compose->value] ?? null);
        $this->assertSame('skipped.single_component', $reasons[Stage::Compose->value] ?? null);
        $this->assertSame('skipped', $states[Stage::Index->value] ?? null);
        $this->assertSame('skipped.search_index_phase_29', $reasons[Stage::Index->value] ?? null);

        $log = $this->log($build);
        $this->assertStringContainsString('publish: ok', $log);
        $this->assertStringContainsString('published — the version now serves this build', $log);

        // The runner was asked for a build whose output directory comes back.
        $built = array_values(array_filter($this->runner->jobs(), static fn (array $job): bool => $job['stage'] === Stage::Build->value));
        $this->assertCount(1, $built);
        $this->assertTrue($built[0]['export']);

        // The edit links point at the repository the build came from, at the
        // ref it was built from (§8.5.15).
        $this->assertSame(self::CLONE_URL.'/edit/main/{path}', $built[0]['edit_url']);

        $this->version->refresh();
        $this->assertNotNull($this->version->published_manifest_id, 'publishing moved the version to this build');

        // §8.5.19: the build is remembered as a fragment later builds may reuse,
        // and linked to it as a miss.
        $fragment = DB::table('fragments')->where('build_id', $build->id)->first();
        $this->assertNotNull($fragment, 'the build was not remembered as a fragment');
        $this->assertTrue((bool) $fragment->cacheable);
        $this->assertSame(0, (int) $fragment->refcount);
        $this->assertSame(
            [0],
            DB::table('build_fragments')->where('build_id', $build->id)->pluck('was_hit')->map(static fn ($hit): int => (int) $hit)->all(),
        );
    }

    /**
     * 🛑 "A real push builds within 5 seconds": the build STARTS within five
     * seconds of the push (§17, RM-114).
     *
     * A signed push to the real route, through the real queue, taken by the
     * worker's own loop and built to the end. The worker sleeps between
     * looks at an empty queue, so a push can wait that long before anything
     * else happens. The shipped command names no other interval, so the
     * framework's is added to what is measured here.
     *
     * How long the build then takes is the toolchain's, and is not bounded.
     */
    #[Group('timing')]
    public function test_a_push_starts_a_build_within_five_seconds_and_publishes_it(): void
    {
        $queue = 'push-'.bin2hex(random_bytes(4));
        config(['queue.default' => 'database', 'queue.connections.database.queue' => $queue]);
        $this->version->forceFill(['active' => true, 'ref_name' => 'main', 'ref_kind' => 'branch'])->save();
        [$integration, $secret] = IntegrationSecrets::make()->provision($this->repository);

        $body = json_encode([
            'ref' => 'refs/heads/main',
            'before' => str_repeat('0', 40),
            'after' => self::COMMIT,
            'deleted' => false,
            'repository' => ['id' => 424242, 'full_name' => 'acme/handbook'],
            'commits' => [['id' => self::COMMIT, 'message' => 'docs: update', 'modified' => ['docs/index.md']]],
        ], JSON_THROW_ON_ERROR);

        $pushed = microtime(true);

        $this->call('POST', '/_/webhook/'.Uuid::toText($integration->id), server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, $secret->reveal()),
            'HTTP_X_GITHUB_DELIVERY' => 'push-to-build',
            'HTTP_X_GITHUB_EVENT' => 'push',
        ], content: $body)->assertStatus(202);

        $this->assertSame(1, DB::table('jobs')->where('queue', $queue)->count(), 'the push queued no build');

        Artisan::call('queue:work', ['connection' => 'database', '--tries' => 1, '--stop-when-empty' => true]);

        app(OrganisationContext::class)->spanAllOrganisations();
        $build = Build::query()->where('project_version_id', $this->version->id)->sole();
        $this->assertSame('published', $build->state, $this->explain($build));

        $started = BuildStep::query()->where('build_id', $build->id)->where('stage', Stage::Admit->value)->sole()->started_at;
        $this->assertNotNull($started);

        $compose = (string) file_get_contents(base_path('compose.yaml'));
        $this->assertStringContainsString('"queue:work", "--tries=1", "--max-time=3600"]', $compose, 'the worker command changed: check its --sleep here');
        $idle = (float) Artisan::all()['queue:work']->getDefinition()->getOption('sleep')->getDefault();

        $this->assertLessThan(5.0, (float) $started->format('U.u') - $pushed + $idle, '§17: a push starts a build within five seconds');
    }

    /**
     * A second component reading the same source at the same commit has its
     * own content key, so its own build, and the same fragment digest, so no
     * build container (§8.5.19, §8.7.9). The same component again would be
     * refused before a build as unchanged, which is a different path.
     */
    public function test_a_second_component_over_the_same_source_reuses_the_fragment(): void
    {
        // RM-552: a PDF as well, which a hit used to leave behind.
        $this->runner->pages([
            'html/index.html' => '<!doctype html><html><head><title>Built</title></head><body><p>FAKE-RUNNER-PAGE</p></body></html>',
            'pdf/handbook.pdf' => '%PDF-1.4 fake',
        ]);
        [, $first] = $this->build();
        $this->assertSame('published', $first->state, $this->explain($first));

        $before = count($this->runner->jobs());

        $other = Component::query()->create([
            'key' => 'again-'.bin2hex(random_bytes(3)),
            'name' => 'Handbook again',
            'min_access' => 'public',
        ]);
        app(Components::class)->attachSource($other, $this->repository, '', module: 'second');

        $two = new ProjectVersion;
        $two->forceFill([
            'organisation_id' => $this->version->organisation_id,
            'project_id' => $this->version->project_id,
            'slug' => 'two',
            'kind' => 'release',
            'language' => 'en',
            'visibility' => 'public',
        ])->save();

        [$request, $second] = $this->build($two, $other);

        $this->assertNotSame($first->id, $second->id);
        $this->assertSame('published', $second->state, $this->explain($second));
        $this->assertSame('completed', $request->refresh()->state);

        [$states, $reasons] = $this->steps($second);

        // 🛑 §8.5.19: a hit never reaches the build container at all.
        $this->assertSame('skipped', $states[Stage::Environment->value] ?? null);
        $this->assertSame('skipped.fragment_cache_hit', $reasons[Stage::Environment->value] ?? null);
        $this->assertSame('skipped', $states[Stage::Build->value] ?? null);
        $this->assertSame('skipped.fragment_cache_hit', $reasons[Stage::Build->value] ?? null);

        $later = array_slice($this->runner->jobs(), $before);
        $this->assertNotContains(Stage::Build->value, array_column($later, 'stage'), 'the hit still ran a build');

        $this->assertStringContainsString(
            'fragment cache hit: reusing build '.bin2hex($first->id).' (§8.5.19)',
            $this->log($second),
        );

        $this->assertSame(
            1,
            (int) DB::table('fragments')->where('build_id', $first->id)->value('refcount'),
            'the hit was not counted against the fragment it reused',
        );

        foreach ([Stage::Collect, Stage::Store, Stage::Publish, Stage::Finalise] as $stage) {
            $this->assertSame('succeeded', $states[$stage->value] ?? null, $stage->value.' must still run on a hit');
        }

        $two->refresh();
        $this->assertNotNull($two->published_manifest_id, 'the second version serves the reused bytes');

        // 🛑 RM-552: every format, and the page carries the new build's tags only.
        $store = app(ArtifactStore::class);
        $copied = array_map(static fn (string $key): string => substr($key, strlen($store->prefixFor($second->id)) + 1), $store->list($store->prefixFor($second->id)));
        $this->assertContains('pdf/document.pdf', $copied, '🛑 the hit dropped the PDF: '.implode(', ', $copied));
        $page = (string) $store->get($store->prefixFor($second->id).'/html/index.html');
        $this->assertSame(1, substr_count($page, '<meta name="docup"'), '🛑 the copied page carries the old build\'s tags as well');
        $this->assertStringContainsString('b='.Uuid::toText($second->id), $page);
    }

    /**
     * 🛑 RM-570 (§8.5.15): an archive the ingest refuses ends the build with
     * the ingest's own code and sentence. It was `infra.unexpected_error`, so
     * the author was told nothing they could act on, and no mail was sent.
     */
    public function test_an_archive_the_ingest_refuses_ends_with_its_own_code(): void
    {
        $this->runner->pages([
            'html/index.html' => '<!doctype html><html><head></head><body>x</body></html>',
            'pdf/one.pdf' => '%PDF-1.4 one',
            'pdf/two.pdf' => '%PDF-1.4 two',
        ]);

        $request = app(BuildTrigger::class)->record(version: $this->version, trigger: 'manual', componentId: $this->component->id);
        app(BuildPipeline::class)->run($request, waitSeconds: 20);
        $build = Build::query()->where('project_version_id', $this->version->id)->latest('id')->firstOrFail();

        $this->assertSame('failed', $build->state);
        $this->assertSame('contract.multiple_pdf_files', $build->failure_identifier, $this->explain($build));
        $this->assertStringContainsString('contract.multiple_pdf_files', $this->log($build));
    }

    /**
     * 🛑 RM-565 (§8.5.5): a build with no slot waits `queued`, and a cancel
     * pressed while it waits ends it before it reaches the runner.
     *
     * Builds were created `running`, and the dispatcher orders `queued`, so it
     * found nothing to order and admitted everything: the slot limits and the
     * fair profile changed nothing.
     */
    public function test_a_build_with_no_slot_waits_queued_and_can_be_cancelled(): void
    {
        config()->set('builds.admission.installation_slots', 1);

        $occupying = new Build;
        $occupying->forceFill([
            'organisation_id' => $this->version->organisation_id,
            'project_version_id' => $this->version->id,
            'component_id' => $this->component->id,
            'content_key' => bin2hex(random_bytes(32)),
            'state' => 'running',
            'kind' => 'preview',
            'started_at' => now(),
        ])->save();

        // A person presses cancel while the build waits: the first time the
        // dispatcher orders the queue, the waiting build is in it.
        $seen = [];
        DB::listen(function (QueryExecuted $query) use (&$seen): void {
            if ($seen === [] && str_contains($query->sql, '`state` = ?') && in_array('queued', $query->bindings, true) && str_contains($query->sql, 'order by `queued_at`')) {
                $seen = DB::table('builds')->where('project_version_id', $this->version->id)->where('state', 'queued')->pluck('id')->all();
                DB::table('builds')->whereIn('id', $seen)->update(['cancel_requested_at' => now()]);
            }
        });

        $request = app(BuildTrigger::class)->record(version: $this->version, trigger: 'manual', componentId: $this->component->id);
        app(BuildPipeline::class)->run($request, waitSeconds: 20);
        $build = Build::query()->where('project_version_id', $this->version->id)->where('kind', 'full')->latest('id')->firstOrFail();

        $this->assertSame([$build->id], $seen, '🛑 the build was not queued while it waited for a slot');
        $this->assertSame('cancelled.cancelled_by_request', $build->failure_identifier, $this->explain($build));
        $this->assertSame([], $this->runner->jobs(), 'a build with no slot reached the runner');
    }

    /**
     * 🛑 RM-572 (§8.5.4): a request that finds its version building is held,
     * not thrown away as superseded.
     */
    public function test_a_request_that_finds_its_version_building_is_held(): void
    {
        $inFlight = new Build;
        $inFlight->forceFill([
            'organisation_id' => $this->version->organisation_id,
            'project_version_id' => $this->version->id,
            'component_id' => $this->component->id,
            'content_key' => bin2hex(random_bytes(32)),
            'state' => 'running',
            'kind' => 'full',
            'started_at' => now(),
        ])->save();

        $request = app(BuildTrigger::class)->record(version: $this->version, trigger: 'webhook', componentId: $this->component->id);
        $this->assertNull(app(BuildPipeline::class)->run($request, waitSeconds: 20));

        $this->assertSame('queued', $request->refresh()->state, '🛑 a push that arrived during a build was thrown away');
        $this->assertSame(WaitingRequests::HELD, $request->outcome_identifier);
        $this->assertSame([], $this->runner->jobs());
    }

    /**
     * 🛑 RM-571 (§8.5.16): a fetch the container runtime refuses once is
     * tried again, and the build publishes. Infrastructure failures were
     * never retried, so a scheduled build failed for good on one refusal.
     */
    public function test_a_fetch_the_runtime_refuses_once_is_tried_again(): void
    {
        $this->runner->refusesFetches(1);

        [, $build] = $this->build();

        $this->assertSame('published', $build->state, $this->explain($build));
        $this->assertStringContainsString('fetch: infra.runtime_refused_the_container — trying again', $this->log($build));
    }

    /** A fetch the runtime keeps refusing fails after §8.5.16's three attempts, not one. */
    public function test_a_fetch_the_runtime_keeps_refusing_fails_after_three_attempts(): void
    {
        $this->runner->refusesFetches(10);

        $request = app(BuildTrigger::class)->record(version: $this->version, trigger: 'manual', componentId: $this->component->id);
        app(BuildPipeline::class)->run($request, waitSeconds: 20);
        $build = Build::query()->where('project_version_id', $this->version->id)->latest('id')->firstOrFail();

        $this->assertSame('infra.runtime_refused_the_container', $build->failure_identifier, $this->explain($build));
        $this->assertCount(3, array_filter(array_column($this->runner->jobs(), 'stage'), static fn (string $stage): bool => $stage === 'fetch'));
    }

    /**
     * 🛑 RM-564 (§8.5.18): a build that stops before the build stage still
     * asks the runner to remove its workspace. Only the build stage did, so
     * the checkout of a build that failed earlier stayed on the host.
     */
    public function test_a_build_that_stops_at_the_fetch_still_releases_its_workspace(): void
    {
        $this->runner->reportsNoCommit();

        $request = app(BuildTrigger::class)->record(version: $this->version, trigger: 'manual', componentId: $this->component->id);
        app(BuildPipeline::class)->run($request, waitSeconds: 20);
        $build = Build::query()->where('project_version_id', $this->version->id)->latest('id')->firstOrFail();

        $this->assertSame('failed', $build->state, $this->explain($build));
        $this->assertNotContains('build', array_column($this->runner->jobs(), 'stage'), 'the build stage ran');
        $this->assertContains(bin2hex($build->id), $this->runner->spool->releasesRequested(), '🛑 the workspace of a build that failed early was never released');
    }

    /**
     * 🛑 RM-583 (§8.3.5): a repository that opted in to submodules has its
     * checkout told to fetch them, and the probe, which checks out nothing,
     * is not. The opt-in was stored and never reached the fetcher.
     */
    public function test_an_opted_in_repository_has_its_submodules_fetched(): void
    {
        $this->repository->forceFill(['submodules_enabled' => true])->save();

        [, $build] = $this->build();

        $this->assertSame('published', $build->state, $this->explain($build));
        $fetches = array_values(array_filter($this->runner->jobs(), static fn (array $job): bool => $job['stage'] === 'fetch'));
        $this->assertCount(2, $fetches);
        $this->assertNotContains('DOCUP_SUBMODULES', $fetches[0]['environment'], 'the probe was told to fetch submodules');
        $this->assertContains('DOCUP_SUBMODULES', $fetches[1]['environment'], '🛑 the checkout was not told to fetch submodules');
    }

    /**
     * 🛑 RM-388, §8.7.11: a generator that writes its address into every page is
     * told the address, on the first build, with nothing declared anywhere. A
     * site built for `/` and served at `/en/latest/` has no styles.
     */
    public function test_a_generator_that_writes_its_address_is_told_it(): void
    {
        $this->runner->has(['package.json', 'docusaurus.config.js']);

        [, $build] = $this->build();

        $this->assertSame('published', $build->state, $this->explain($build));
        $this->assertSame('/en/latest/', $build->base_path);
        $this->assertSame(['/en/latest/'], $this->basePathsBuiltFor());
        $this->assertStringContainsString('served from: /en/latest/ (Docusaurus writes this into every page', $this->log($build));
    }

    /**
     * 🛑 RM-548 (§8.5.24): a build's provenance names the image that built
     * it. Every build said `docup/build-mkdocs`, whatever ran, so an auditor
     * searching for a compromised image's digest found the wrong builds.
     */
    public function test_the_provenance_names_the_image_that_ran(): void
    {
        config(['builds.images.node.reference' => 'docup/build-node:test', 'builds.images.node.digest' => 'sha256:'.str_repeat('a', 64)]);
        $this->runner->has(['package.json', 'docusaurus.config.js']);

        [, $build] = $this->build();

        $this->assertSame('published', $build->state, $this->explain($build));
        $store = app(ArtifactStore::class);
        /** @var array{image?: array{reference?: string, digest?: string}} $provenance */
        $provenance = json_decode((string) $store->get($store->prefixFor($build->id).'/provenance.json'), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame('docup/build-node:test', $provenance['image']['reference'] ?? null, '🛑 the provenance names another image');
        $this->assertSame('sha256:'.str_repeat('a', 64), $provenance['image']['digest'] ?? null);
    }

    /**
     * 🛑 §8.7.10: every other generator's build is told nothing about where it
     * goes, because one build serves every address that mounts it.
     */
    public function test_a_generator_with_relative_links_is_told_no_address(): void
    {
        [, $build] = $this->build();

        $this->assertNull($build->base_path);
        $this->assertSame([null], $this->basePathsBuiltFor());
        $this->assertStringNotContainsString('served from:', $this->log($build));
    }

    /**
     * 🛑 §8.7.9 and RM-388: two versions of one commit, at two addresses, are
     * two builds, and each version serves its own. The first build's pages sent
     * to the second version would load no styles.
     */
    public function test_two_addresses_of_one_commit_are_two_builds_and_each_version_serves_its_own(): void
    {
        $this->runner->has(['package.json', 'docusaurus.config.js']);
        $release = $this->versionMounting($this->version->project_id, 'v1');

        [, $latest] = $this->build();
        [$request, $tagged] = $this->build($release);

        $this->assertNotSame($latest->id, $tagged->id, 'the second address reused the first one\'s build');
        $this->assertNotSame('completed.reused_existing_build', $request->refresh()->outcome_identifier);
        $this->assertSame('/en/v1/', $tagged->base_path, $this->explain($tagged));
        $this->assertSame(['/en/latest/', '/en/v1/'], $this->basePathsBuiltFor(), 'the fragment cache answered for another address');

        // Published again, the first version keeps its own build, although the
        // other is newer and is of the same commit.
        $resolved = (new SelectorResolver)->resolve(
            ComponentMount::query()->where('project_version_id', $this->version->id)->sole(),
            $this->version,
        );
        $this->assertSame($latest->id, $resolved->build?->id);
    }

    /**
     * §8.7.9: the same address on another project's host is the same build, so
     * a component served as `/en/latest/` by two projects is still built once.
     */
    public function test_the_same_address_in_another_project_shares_the_build(): void
    {
        $this->runner->has(['package.json', 'docusaurus.config.js']);
        [, $first] = $this->build();

        $project = Project::query()->create(['slug' => 'twin-'.bin2hex(random_bytes(3)), 'name' => 'Twin', 'visibility' => 'public']);
        [$request, $second] = $this->build($this->versionMounting($project->id, 'latest'));

        $this->assertSame($first->id, $second->id);
        $this->assertSame('completed.reused_existing_build', $request->refresh()->outcome_identifier);
    }

    /**
     * 🛑 §8.5.2: a version whose address moved is built again, although nothing
     * in its repository changed. Answering `unchanged` would leave the site
     * without styles for ever, whatever anybody pressed.
     */
    public function test_a_version_whose_address_moved_is_built_again(): void
    {
        $this->runner->has(['package.json', 'docusaurus.config.js']);
        [, $first] = $this->build();

        $this->assertNull($this->buildAgain(), 'nothing changed, so nothing is built');

        $this->version->forceFill(['slug' => 'stable'])->save();
        $second = $this->buildAgain();

        $this->assertInstanceOf(Build::class, $second);
        $this->assertNotSame($first->id, $second->id);
        $this->assertSame('/en/stable/', $second->base_path, $this->explain($second));
    }

    /**
     * §8.7.11: `injected` on a generator that writes no address of its own
     * tells the build the same whole address, for a configuration that asks.
     */
    public function test_a_declared_injected_mount_is_told_the_whole_address(): void
    {
        ComponentMount::query()->where('project_version_id', $this->version->id)->sole()
            ->forceFill(['base_url_mode' => 'injected', 'mount_path' => 'guides'])->save();

        [, $build] = $this->build();

        $this->assertSame('/en/latest/guides/', $build->base_path, $this->explain($build));
        $this->assertSame(['/en/latest/guides/'], $this->basePathsBuiltFor());
    }

    /**
     * 🛑 §8.7.9: a commit whose build failed can be built again. The failed
     * build kept the key for ever, so "Build" answered `superseded` until
     * somebody pushed another commit, whatever had caused the failure.
     */
    public function test_a_failed_build_can_be_tried_again_at_the_same_commit(): void
    {
        $this->runner->exports('empty');
        [, $failed] = $this->build();
        $this->assertSame('failed', $failed->state);

        $this->runner->exports('tar');
        $again = $this->buildAgain();

        $this->assertInstanceOf(Build::class, $again, 'the failure refused every later build of the commit');
        $this->assertSame('published', $again->state, $this->explain($again));
        $this->assertSame($failed->commit_sha, $again->commit_sha);
    }

    /**
     * 🛑 §8.6.7: a wiped version comes back when it is built. Its last build's
     * row still says `published`, so the short-circuit, the reuse and the
     * fragment cache would each answer with files that are not there.
     */
    public function test_a_wiped_version_can_be_built_again(): void
    {
        [, $first] = $this->build();
        $this->assertSame(1, app(VersionOperations::class)->wipe($this->version->refresh()));

        $again = $this->buildAgain();

        $this->assertInstanceOf(Build::class, $again);
        $this->assertNotSame($first->id, $again->id, 'a build with no files was published');
        $this->assertSame('published', $again->state, $this->explain($again));
        $this->assertTrue(app(ArtifactReaper::class)->holdsAnything($again));
        $this->assertNotNull($this->version->refresh()->published_manifest_id);
    }

    /**
     * 🛑 §8.7.9: one component's build is every project's that mounts it.
     * Wiping, or deleting, the version that happened to cause it took the
     * pages away from the others.
     */
    public function test_wiping_a_version_leaves_the_files_another_project_serves(): void
    {
        $twin = Project::query()->create(['slug' => 'twin-'.bin2hex(random_bytes(3)), 'name' => 'Twin', 'visibility' => 'public']);
        $served = $this->versionMounting($twin->id, 'latest');
        [, $first] = $this->build();
        [, $second] = $this->build($served);
        $this->assertSame($first->id, $second->id, 'the premise: the two projects share the build');

        $versions = app(VersionOperations::class);
        $this->assertSame(0, $versions->delete($this->version->refresh()));
        $this->assertTrue(app(ArtifactReaper::class)->holdsAnything($first), 'the other project lost its pages');
        $this->assertNotNull($served->refresh()->published_manifest_id);

        // And once nothing serves it, they go.
        DB::table('builds')->where('id', $first->id)->update(['project_version_id' => $served->id]);
        $this->assertSame(1, $versions->wipe($served));
        $this->assertFalse(app(ArtifactReaper::class)->holdsAnything($first));
    }

    /**
     * @return iterable<string, array{'empty'|'missing'}>
     */
    public static function noOutput(): iterable
    {
        yield 'no archive at all' => ['missing'];
        yield 'an empty archive' => ['empty'];
    }

    /** @param  'empty'|'missing'  $how */
    #[DataProvider('noOutput')]
    public function test_a_build_whose_output_directory_came_back_empty_fails_at_collect(string $how): void
    {
        $this->runner->exports($how);

        [$request, $build] = $this->build();

        $this->assertSame('failed', $build->state);

        [$states, $reasons] = $this->steps($build);

        $this->assertSame('succeeded', $states[Stage::Build->value] ?? null, 'the build itself succeeded');
        $this->assertSame('failed', $states[Stage::Collect->value] ?? null);
        $this->assertStringContainsString('no_output_directory', (string) ($reasons[Stage::Collect->value] ?? ''));
        $this->assertNotSame('succeeded', $states[Stage::Publish->value] ?? null, 'nothing was published');

        $this->version->refresh();
        $this->assertNull($this->version->published_manifest_id);
        $this->assertNotSame('completed', $request->refresh()->state);
    }

    /**
     * 🛑 §8.4.12's `project_bound` is refused at Plan, not built as `agnostic` (RM-270).
     *
     * The pipeline digests and injects only the agnostic set, so a component
     * stored as `project_bound` used to be built without the four project
     * variables it asked for, and nobody was told (§4.3/1).
     */
    public function test_a_project_bound_component_is_refused_before_anything_runs(): void
    {
        $this->component->forceFill(['build_context_mode' => 'project_bound'])->save();

        [$request, $build] = $this->build();

        $this->assertSame('failed', $build->state, $this->explain($build));

        [$states, $reasons] = $this->steps($build);

        $this->assertSame('failed', $states[Stage::Plan->value] ?? null);
        $this->assertStringContainsString('project_bound_unavailable', (string) ($reasons[Stage::Plan->value] ?? ''));
        $this->assertNotSame('succeeded', $states[Stage::Fetch->value] ?? null, 'nothing was fetched');
        $this->assertNotSame('succeeded', $states[Stage::Build->value] ?? null, 'nothing was built');
        $this->assertStringContainsString('build_context_mode: project_bound', $this->log($build));

        $this->version->refresh();
        $this->assertNull($this->version->published_manifest_id);
    }

    /**
     * A source whose repository was deleted is refused before a build, in
     * each of SPEC 8.7.12's two modes, and with each mode's own identifier:
     * the remedy differs ("attach a repository" against "mount something").
     *
     * @return iterable<string, array{string, string}>
     */
    public static function modes(): iterable
    {
        yield 'one component, one source' => ['mount', 'rejected.no_repository_attached'];
        yield 'single pass' => ['single_pass', CompositionRejection::SinglePassNoSources->value];
    }

    #[DataProvider('modes')]
    public function test_a_deleted_repository_is_refused_before_any_build(string $policy, string $outcome): void
    {
        $this->version->project?->forceFill(['merge_policy' => $policy])->save();

        // Soft-deleted, as an operator's removal leaves it: the source row is
        // still active, and only its repository is gone.
        $this->repository->delete();

        $request = app(BuildTrigger::class)->record(
            version: $this->version,
            trigger: 'manual',
            componentId: $this->component->id,
        );

        $this->assertNull(app(BuildPipeline::class)->run($request, waitSeconds: 20));

        $request->refresh();
        $this->assertSame('rejected', $request->state);
        $this->assertSame($outcome, $request->outcome_identifier);
        $this->assertSame([], $this->runner->jobs(), 'nothing reached the runner');
    }

    /**
     * 🛑 RM-228: a reuse that the pin refuses says so. publishReused()
     * ignored the publish outcome and recorded `reused_existing_build`, so
     * a pinned version read as if it had just started serving the build.
     */
    public function test_a_pinned_version_reusing_a_build_records_the_pin(): void
    {
        [, $first] = $this->build();

        $project = Project::query()->create(['slug' => 'pinned-'.bin2hex(random_bytes(3)), 'name' => 'Pinned', 'visibility' => 'public']);
        $pinned = new ProjectVersion;
        $pinned->forceFill([
            'organisation_id' => $this->version->organisation_id,
            'project_id' => $project->id,
            'slug' => 'latest',
            'kind' => 'channel',
            'language' => 'en',
            'visibility' => 'public',
            'pinned' => true,
        ])->save();

        $mount = new ComponentMount;
        $mount->forceFill([
            'organisation_id' => $this->version->organisation_id,
            'project_version_id' => $pinned->id,
            'component_id' => $this->component->id,
            'mount_path' => '',
            'is_primary' => true,
            'min_access_snapshot' => 'public',
        ])->save();

        [$request, $reused] = $this->build($pinned);

        $this->assertSame($first->id, $reused->id, 'the second version built again instead of reusing');
        $this->assertSame('completed.reused_existing_build.pinned', $request->refresh()->outcome_identifier);
        $this->assertNull($pinned->refresh()->published_manifest_id, 'the pin did not hold');

        $audit = DB::table('audit_events')->where('action', 'build.reused')->where('subject_id', $first->id)->sole();
        $payload = json_decode((string) $audit->payload, true);
        $this->assertIsArray($payload);
        $this->assertFalse($payload['published']);
        $this->assertSame('pinned', $payload['refusal']);
    }

    /**
     * 🛑 A person's Build now on a pinned version publishes a reused build as
     * it would publish a new one, and the audit names that person. The reuse
     * forgot who asked, so the pin refused it and the system was the actor
     * (RM-791, B13-22).
     */
    public function test_a_reused_build_is_published_on_the_authority_of_who_asked(): void
    {
        [, $first] = $this->build();

        $person = User::query()->create(['name' => 'Asker', 'email' => 'ask-'.bin2hex(random_bytes(4)).'@example.test', 'password' => 'x']);
        $project = Project::query()->create(['slug' => 'asked-'.bin2hex(random_bytes(3)), 'name' => 'Asked', 'visibility' => 'public']);
        $pinned = new ProjectVersion;
        $pinned->forceFill([
            'organisation_id' => $this->version->organisation_id,
            'project_id' => $project->id,
            'slug' => 'latest',
            'kind' => 'channel',
            'language' => 'en',
            'visibility' => 'public',
            'pinned' => true,
        ])->save();

        $mount = new ComponentMount;
        $mount->forceFill([
            'organisation_id' => $this->version->organisation_id,
            'project_version_id' => $pinned->id,
            'component_id' => $this->component->id,
            'mount_path' => '',
            'is_primary' => true,
            'min_access_snapshot' => 'public',
        ])->save();

        $request = app(BuildTrigger::class)->record(version: $pinned, trigger: 'manual', componentId: $this->component->id, actorId: $person->id);
        $reused = app(BuildPipeline::class)->run($request, waitSeconds: 20);

        $this->assertInstanceOf(Build::class, $reused);
        $this->assertSame($first->id, $reused->id, 'the second version built again instead of reusing');
        $this->assertSame('completed.reused_existing_build', $request->refresh()->outcome_identifier);
        $this->assertNotNull($pinned->refresh()->published_manifest_id, 'a person\'s Build now was refused by the pin');

        $audit = DB::table('audit_events')->where('action', 'build.reused')->where('subject_id', $first->id)->sole();
        $this->assertSame('user', $audit->actor_type);
        $this->assertSame($person->id, $audit->actor_id);
    }

    /**
     * 🛑 §8.3.1: "public and private repositories". The plan, which pins the
     * branch before anything is fetched, reads the repository with the same
     * login the fetch does. It used to ask anonymously, and a private
     * repository was refused there (RM-286).
     *
     * On Bitbucket, which unlike GitHub refuses a token sent with any other
     * username.
     */
    public function test_a_private_repository_is_planned_and_fetched_with_its_login(): void
    {
        // No default branch recorded, so the plan has to ask for that too.
        $this->makePrivate(['default_branch' => null]);

        [, $build] = $this->build();

        $this->assertSame('published', $build->state, $this->explain($build));

        $asked = array_column($this->transport->requests, 'headers');
        $this->assertCount(2, $asked, 'the default branch, then its commit');

        foreach ($asked as $headers) {
            $this->assertSame('Basic '.base64_encode('x-token-auth:'.self::TOKEN), $headers['Authorization'] ?? null);
        }

        $this->assertSame(['x-token-auth'], $this->gitUsernames());
    }

    /**
     * 🛑 §8.5.10: a pull request's build receives "no secrets at all". Planning
     * runs none of its code, and follows the same rule, so there is one answer
     * to whether such a build ever used the credential.
     */
    public function test_a_pull_requests_build_reads_nothing_with_the_credential(): void
    {
        $this->makePrivate();
        $this->version->forceFill(['kind' => 'preview'])->save();
        $this->previewRow('github', fromFork: false);
        $this->repository->credential?->forceFill(['last_used_at' => null])->save();

        $request = app(BuildTrigger::class)->record(
            version: $this->version,
            trigger: 'manual',
            componentId: $this->component->id,
        );
        app(BuildPipeline::class)->run($request, waitSeconds: 20);

        $this->assertNotSame([], $this->transport->requests);

        foreach ($this->transport->requests as $sent) {
            $this->assertArrayNotHasKey('Authorization', $sent['headers']);
        }

        $this->assertSame([null], $this->gitUsernames());
        $this->assertNull($this->repository->refresh()->credential?->last_used_at, 'the vault was never opened');
    }

    /**
     * 🛑 RM-406: a version made from a tag is built from the tag. It was
     * built from the default branch, so every version of a project served
     * `main` whatever it was for.
     */
    public function test_a_version_made_from_a_tag_is_built_from_the_tag(): void
    {
        $this->advertise(['refs/heads/main' => self::COMMIT, 'refs/tags/v1.0' => self::OTHER_COMMIT]);
        $this->fetchesCommit(self::OTHER_COMMIT);
        $this->version->forceFill(['ref_name' => 'v1.0', 'ref_kind' => 'tag'])->save();

        [, $build] = $this->build();

        $source = BuildSource::query()->where('build_id', $build->id)->sole();
        $this->assertSame('v1.0', $source->ref);
        $this->assertSame(self::OTHER_COMMIT, $source->commit_sha);
        $this->assertStringContainsString(
            'at v1.0 (the version\'s own tag), commit '.self::OTHER_COMMIT,
            $this->log($build),
            'the build log says which ref it built, and why',
        );
    }

    /** A version with no ref of its own, such as `latest`, is still built from the default branch. */
    public function test_a_version_without_a_ref_is_built_from_the_default_branch(): void
    {
        $this->advertise(['refs/heads/main' => self::COMMIT, 'refs/tags/v1.0' => self::OTHER_COMMIT]);

        [, $build] = $this->build();

        $this->assertSame('main', BuildSource::query()->where('build_id', $build->id)->sole()->ref);
        $this->assertStringContainsString('at main (the repository\'s default branch)', $this->log($build));
    }

    /**
     * 🛑 RM-406: a preview is built from the pull request's head, which its
     * mount pins by commit (§8.20.1). An abbreviated commit, as Bitbucket
     * Cloud sends, is enough.
     */
    public function test_a_preview_is_built_from_the_pull_requests_head(): void
    {
        $this->advertise(['refs/heads/main' => self::COMMIT, 'refs/heads/my-change' => self::OTHER_COMMIT]);
        $this->fetchesCommit(self::OTHER_COMMIT);
        $this->previewOf('my-change', substr(self::OTHER_COMMIT, 0, 12));

        [, $build] = $this->build();

        $source = BuildSource::query()->where('build_id', $build->id)->sole();
        $this->assertSame('my-change', $source->ref);
        $this->assertSame(self::OTHER_COMMIT, $source->commit_sha);
        $this->assertSame('preview', $build->kind, '🛑 §8.20.1: what keeps it out of a live version');
    }

    /**
     * 🛑 RM-604 (§8.20.1): a mount the pull request does not touch follows
     * its base version's ref, not the pull request's branch. A primary
     * repository was asked for the branch of a pull request in another
     * repository, did not have it, and a sound pull request was marked failed.
     */
    public function test_a_previews_untouched_mount_follows_its_base_ref(): void
    {
        $this->advertise(['refs/heads/main' => self::COMMIT]);

        $base = $this->version->replicate();
        $base->forceFill(['id' => Uuid::v7(), 'slug' => 'latest-base', 'kind' => 'channel', 'ref_name' => 'main', 'ref_kind' => 'branch'])->save();
        $this->version->forceFill(['kind' => 'preview', 'ref_name' => 'feature/login', 'ref_kind' => 'branch'])->save();
        $this->version->project?->forceFill(['fork_builds_enabled' => true])->save();
        (new VersionPreview)->forceFill([
            'id' => Uuid::v7(), 'organisation_id' => $this->version->organisation_id, 'project_id' => $this->version->project_id,
            'project_version_id' => $this->version->id, 'base_version_id' => $base->id, 'provider' => 'github',
            'repository_full_name' => 'acme/other', 'number' => 41, 'head_ref' => 'feature/login',
            'head_sha' => self::OTHER_COMMIT, 'from_fork' => false, 'state' => 'open',
        ])->save();

        [, $build] = $this->build();

        $this->assertSame('main', BuildSource::query()->where('build_id', $build->id)->sole()->ref, '🛑 the untouched mount was asked for the pull request\'s branch');
    }

    /**
     * 🛑 §8.20.1: a head branch that names another commit here is refused,
     * not built. On a fork's pull request the name is the contributor's to
     * choose, and the base repository's own branch of that name is content
     * the contributor never wrote.
     */
    public function test_a_preview_whose_branch_here_names_another_commit_is_refused(): void
    {
        $this->advertise(['refs/heads/main' => self::COMMIT, 'refs/heads/develop' => self::COMMIT]);
        $this->previewOf('develop', self::OTHER_COMMIT);

        $request = app(BuildTrigger::class)->record(version: $this->version, trigger: 'manual', componentId: $this->component->id);

        $this->assertNull(app(BuildPipeline::class)->run($request, waitSeconds: 20));
        $this->assertSame('source.pinned_commit_not_at_ref', $request->refresh()->outcome_identifier);
        $this->assertSame([], $this->runner->jobs(), 'nothing was fetched');
    }

    /**
     * 🛑 RM-452, §8.5.10: a stranger's pull request is not built until somebody
     * says that strangers' pull requests may be. By the webhook, as it arrives.
     */
    public function test_a_pull_request_from_a_fork_is_refused_by_default(): void
    {
        config(['queue.default' => 'sync']);
        Http::fake();
        $this->version->forceFill(['active' => true, 'ref_name' => 'main', 'ref_kind' => 'branch'])->save();
        [$integration, $secret] = IntegrationSecrets::make()->provision($this->repository);

        $body = json_encode([
            'action' => 'opened',
            'number' => 7,
            'repository' => ['id' => 424242, 'full_name' => 'acme/handbook'],
            'pull_request' => [
                'title' => 'Improve the docs',
                'head' => ['ref' => 'main', 'sha' => self::OTHER_COMMIT, 'repo' => ['id' => 999, 'fork' => true]],
                'base' => ['ref' => 'main'],
            ],
        ], JSON_THROW_ON_ERROR);

        $this->call('POST', '/_/webhook/'.Uuid::toText($integration->id), server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, $secret->reveal()),
            'HTTP_X_GITHUB_DELIVERY' => 'fork-opened',
            'HTTP_X_GITHUB_EVENT' => 'pull_request',
        ], content: $body)->assertStatus(202);

        app(OrganisationContext::class)->spanAllOrganisations();
        $preview = VersionPreview::query()->where('project_id', $this->version->project_id)->sole();
        $this->assertTrue($preview->from_fork, 'the premise: the delivery says so');

        $request = BuildRequest::query()->where('project_version_id', $preview->project_version_id)->sole();
        $this->assertSame(AbuseCorpus::expect('preview-026'), $request->outcome_identifier);
        $this->assertSame([], $this->runner->jobs(), '🛑 nothing of theirs was fetched');

        // "Build now" on the same preview asks the same question.
        $version = ProjectVersion::query()->findOrFail($preview->project_version_id);
        $again = app(ManualBuilds::class)->start($version, 'manual', null);
        $this->assertSame('rejected.fork_builds_disabled', $again->refresh()->outcome_identifier);
    }

    /**
     * 🛑 RM-460: a signed or annotated tag is an object of its own, which points at
     * the commit. The fetch checks out the commit, so a build pinned to the object
     * always failed as if the tag had moved.
     */
    public function test_an_annotated_tag_is_built_from_the_commit_it_points_at(): void
    {
        $this->advertise([
            'refs/heads/main' => self::COMMIT,
            'refs/tags/v2.0' => str_repeat('7', 40),
            'refs/tags/v2.0^{}' => self::OTHER_COMMIT,
        ]);
        $this->fetchesCommit(self::OTHER_COMMIT);
        $this->version->forceFill(['ref_name' => 'v2.0', 'ref_kind' => 'tag'])->save();

        [, $build] = $this->build();

        $this->assertSame('published', $build->state, $this->explain($build));
        $this->assertSame(self::OTHER_COMMIT, BuildSource::query()->where('build_id', $build->id)->sole()->commit_sha);
    }

    /**
     * 🛑 RM-453: an error between two stages ended the job and left the build
     * running, and a version may have one running build.
     */
    public function test_an_error_outside_every_stage_ends_the_build_and_the_next_one_runs(): void
    {
        $broken = true;
        Event::listen('eloquent.updated: '.BuildStep::class, static function (BuildStep $step) use (&$broken): void {
            if ($broken && $step->stage === Stage::Compose) {
                $broken = false;

                throw new \RuntimeException('the database went away');
            }
        });

        [$request, $build] = $this->build();

        $this->assertSame('failed', $build->state, $this->explain($build));
        $this->assertSame('infra.unexpected_error', $request->refresh()->outcome_identifier);

        [, $next] = $this->build();
        $this->assertSame('published', $next->state, '🛑 the version could not be built again');
    }

    /** 🛑 RM-453: the hold on a step is renewed for as long as the runner works on it. */
    public function test_a_step_that_outlives_its_lease_keeps_it(): void
    {
        config(['builds.lease_seconds' => 2, 'builds.lease_renew_seconds' => 1]);
        $this->runner->takes(2600);

        [, $build] = $this->build();
        $this->assertSame('published', $build->state, $this->explain($build));

        $renewals = DB::table('build_steps')->where('build_id', $build->id)->where('stage', Stage::Build->value)->value('lease_renewals');
        $this->assertGreaterThanOrEqual(2, $renewals);
    }

    /**
     * 🛑 RM-455: a site of two repositories, from nothing. Both are built, the
     * first to end waits for the other, and one publish shows both. Then a push to
     * the second repository builds that one and changes nothing else.
     */
    public function test_every_component_of_a_site_is_built_and_published(): void
    {
        $reference = $this->mountASecondRepository();

        $first = $this->build();
        $this->assertSame('success_unpublished', $first[1]->state, $this->explain($first[1]));
        $this->assertSame('completed', $first[0]->refresh()->state);
        $this->assertStringContainsString('another component of this site has no build', $this->log($first[1]));
        $this->assertNull($this->version->refresh()->published_manifest_id);

        [, $second] = $this->build($this->version, $reference);
        $this->assertSame('published', $second->state, $this->explain($second));
        $this->assertSame($reference->id, $second->component_id, '🛑 recorded as the primary component\'s');
        $this->assertSame(['' => $first[1]->uuid, 'reference' => $second->uuid], $this->served());

        /*
         * Nothing has changed in the first, so asking for it runs no container
         * and publishes nothing: it is the build the site serves (RM-545 reads
         * that from the served manifest, so the first's own state no longer
         * decides it).
         */
        $before = count($this->runner->jobs());
        $this->assertNull($this->buildAgain());
        $this->assertSame('unchanged', BuildRequest::query()->latest('id')->value('state'));
        $this->assertCount($before, $this->runner->jobs());
        $this->assertSame(['' => $first[1]->uuid, 'reference' => $second->uuid], $this->served());

        $this->advertiseAt(self::REFERENCE_URL, ['refs/heads/main' => self::OTHER_COMMIT]);
        $this->runner->hasCommit(self::REFERENCE_URL, self::OTHER_COMMIT);
        [, $third] = $this->build($this->version, $reference);
        $this->assertSame(['' => $first[1]->uuid, 'reference' => $third->uuid], $this->served());
    }

    /**
     * 🛑 §8.8.4: two components of one site that finish at the same time. The
     * second read the pointer before the first moved it, and was left out.
     */
    public function test_two_components_that_finish_together_are_both_published(): void
    {
        $reference = $this->mountASecondRepository(required: false);
        $stale = ProjectVersion::query()->findOrFail($this->version->id);

        [, $first] = $this->build();
        $this->assertSame('published', $first->state, $this->explain($first));

        $second = $this->buildAsItWas($stale, $reference);
        $this->assertSame('published', $second->state, $this->explain($second));
        $this->assertSame(['' => $first->uuid, 'reference' => $second->uuid], $this->served());

        // The same component twice is a race with an older and a newer side, and is still refused.
        $this->advertiseAt(self::REFERENCE_URL, ['refs/heads/main' => self::OTHER_COMMIT]);
        $this->runner->hasCommit(self::REFERENCE_URL, self::OTHER_COMMIT);
        $late = $this->buildAsItWas($stale, $reference);
        $this->assertSame('success_unpublished', $late->state, $this->explain($late));
    }

    /** §8.7.14: two components that write one path fail the build, and the log names them. */
    public function test_a_site_whose_parts_collide_says_so_in_the_log(): void
    {
        $reference = $this->mountASecondRepository();
        $this->runner->pages(['html/index.html' => '<!doctype html><title>A</title>', 'html/reference/index.html' => '<!doctype html><title>B</title>']);
        ComponentMount::query()->where('component_id', $reference->id)->update(['shadowing_override' => true]);

        $this->build();
        [$request, $build] = $this->build($this->version, $reference);

        $this->assertSame('failed', $build->state);
        $this->assertSame('conflict.composition_refused', $request->refresh()->outcome_identifier);
        $this->assertStringContainsString('reference/index.html', $this->log($build));
        $this->assertStringNotContainsString('No description is recorded', FailureCatalogue::message('conflict.composition_refused'));
    }

    /**
     * 🛑 RM-445: the pointer has moved and readers are on the build when a later
     * step fails. It was marked failed and its files deleted, so every page of
     * the live site was gone.
     */
    public function test_a_step_that_fails_after_the_publish_does_not_take_the_site_down(): void
    {
        $saves = 0;
        Build::updating(static function (Build $build) use (&$saves): void {
            if ($build->state === 'published' && ++$saves === 2) {
                throw new \RuntimeException('the database went away');
            }
        });

        [$request, $build] = $this->build();

        $this->assertSame('published', $build->state, $this->explain($build));
        $this->assertSame('completed', $request->refresh()->state);
        $this->assertTrue(app(ArtifactReaper::class)->holdsAnything($build));
        $this->assertNull($build->artifacts_removed_at);
        $this->assertStringContainsString('the build is stored and stands; a step after it failed: infra.unexpected_error', $this->log($build));
    }

    /** @return iterable<string, array{string, string}> */
    public static function pullRequestRefs(): iterable
    {
        yield 'GitHub' => ['github', 'refs/pull/7/head'];
        yield 'Gitea' => ['gitea', 'refs/pull/7/head'];
        yield 'Forgejo' => ['forgejo', 'refs/pull/7/head'];
        yield 'GitLab' => ['gitlab', 'refs/merge-requests/7/head'];
        yield 'Bitbucket Server' => ['bitbucket_server', 'refs/pull-requests/7/from'];
    }

    /**
     * 🛑 RM-409: a fork's pull request is built from the ref its provider keeps
     * the head under. Its branch is in the fork, so the base repository has
     * no branch of that name, and the build used to stop at
     * `source.ref_not_found`.
     */
    #[DataProvider('pullRequestRefs')]
    public function test_a_forks_preview_is_built_from_the_providers_pull_request_ref(string $provider, string $ref): void
    {
        $this->advertise(['refs/heads/main' => self::COMMIT, $ref => self::OTHER_COMMIT]);
        $this->fetchesCommit(self::OTHER_COMMIT);
        $this->previewOf('their-change', self::OTHER_COMMIT);
        $this->previewRow($provider, fromFork: true);

        [, $build] = $this->build();

        $source = BuildSource::query()->where('build_id', $build->id)->sole();
        $this->assertSame($ref, $source->ref);
        $this->assertSame(self::OTHER_COMMIT, $source->commit_sha);
        $this->assertStringContainsString('at '.$ref.' (the pull request\'s head', $this->log($build));
    }

    /**
     * 🛑 RM-409: the pull request ref wins over a branch of the same name in
     * the base repository, which is content the contributor never wrote.
     */
    public function test_the_pull_request_ref_wins_over_a_base_branch_of_the_same_name(): void
    {
        $this->advertise(['refs/heads/main' => self::COMMIT, 'refs/heads/develop' => self::COMMIT, 'refs/pull/7/head' => self::OTHER_COMMIT]);
        $this->fetchesCommit(self::OTHER_COMMIT);
        $this->previewOf('develop', self::OTHER_COMMIT);
        $this->previewRow('github', fromFork: true);

        [, $build] = $this->build();

        $this->assertSame('refs/pull/7/head', BuildSource::query()->where('build_id', $build->id)->sole()->ref);
    }

    /**
     * Bitbucket Cloud keeps no pull request ref, so its preview is built from
     * the head branch: a same-repository pull request builds as before.
     */
    public function test_a_provider_with_no_pull_request_ref_builds_from_the_head_branch(): void
    {
        $this->advertise(['refs/heads/main' => self::COMMIT, 'refs/heads/my-change' => self::OTHER_COMMIT]);
        $this->fetchesCommit(self::OTHER_COMMIT);
        $this->previewOf('my-change', self::OTHER_COMMIT);
        $this->previewRow('bitbucket_cloud', fromFork: false);

        [, $build] = $this->build();

        $this->assertSame('my-change', BuildSource::query()->where('build_id', $build->id)->sole()->ref);
    }

    /**
     * 🛑 A repository whose host redirects is named as moved. A renamed
     * repository answers 301, and the plan called it unreachable, which told
     * nobody to change its address (RM-793, B15-5).
     */
    public function test_a_redirecting_repository_is_named_as_moved(): void
    {
        $this->transport->raw(self::CLONE_URL.'/info/refs?service=git-upload-pack', '', 301, ['location' => ['https://github.com/acme/renamed.git/info/refs']]);

        $request = app(BuildTrigger::class)->record(version: $this->version, trigger: 'manual', componentId: $this->component->id);
        app(BuildPipeline::class)->run($request, waitSeconds: 20);

        $this->assertSame('source.remote_redirected', $request->refresh()->outcome_identifier);
        $this->assertTrue(FailureCatalogue::has('source.remote_redirected'));
    }

    /** @param  array<string, string>  $refs  full ref name => commit, `refs/heads/main` the default */
    private function advertise(array $refs): void
    {
        $this->transport->raw(
            self::CLONE_URL.'/info/refs?service=git-upload-pack',
            self::advertisementOf($refs),
            200,
            ['content-type' => ['application/x-git-upload-pack-advertisement']],
        );
    }

    /** A second repository, whose component the version serves under `reference`. */
    private function mountASecondRepository(bool $required = true): Component
    {
        $component = Component::query()->create(['key' => 'reference-'.bin2hex(random_bytes(3)), 'name' => 'Reference', 'min_access' => 'public']);

        (new ComponentMount)->forceFill([
            'organisation_id' => $this->version->organisation_id,
            'project_version_id' => $this->version->id,
            'component_id' => $component->id,
            'mount_path' => 'reference',
            'is_required' => $required,
            'is_primary' => false,
            'min_access_snapshot' => 'public',
        ])->save();

        $connector = app(RepositoryConnector::class);
        $repository = $connector->connect(
            organisationId: $this->version->organisation_id,
            url: self::REFERENCE_URL,
            provider: Provider::GitHub,
            providerRepoId: '434343',
        );
        $repository->forceFill(['default_branch' => 'main'])->save();
        $connector->attach($repository, $component, '');

        $this->advertiseAt(self::REFERENCE_URL, ['refs/heads/main' => self::COMMIT]);

        return $component;
    }

    /** @param  array<string, string>  $refs */
    private function advertiseAt(string $url, array $refs): void
    {
        $this->transport->raw(
            $url.'/info/refs?service=git-upload-pack',
            self::advertisementOf($refs),
            200,
            ['content-type' => ['application/x-git-upload-pack-advertisement']],
        );
    }

    /** @return array<string, string|null> which build the version serves at each mount path */
    private function served(): array
    {
        $mounts = app(ManifestReader::class)->mounts((string) $this->version->refresh()->published_manifest_id);
        $served = array_column($mounts, 'build_id', 'mount_path');
        ksort($served);

        return $served;
    }

    /** The stand-in runner, reporting that the fetch checked out this commit. */
    private function fetchesCommit(string $sha): void
    {
        $this->runner->stop();
        $this->runner = (new FakeRunner($this->runner->spool, $sha))->start();
    }

    /** The `version_previews` row of this test's version: pull request 7 at `$provider`. */
    private function previewRow(string $provider, bool $fromFork): void
    {
        $preview = new VersionPreview;
        $preview->forceFill([
            'id' => Uuid::v7(),
            'organisation_id' => $this->version->organisation_id,
            'project_id' => $this->version->project_id,
            'project_version_id' => $this->version->id,
            'base_version_id' => $this->version->id,
            'provider' => $provider,
            'repository_full_name' => 'docup/docs',
            'number' => 7,
            'head_ref' => (string) $this->version->ref_name,
            'head_sha' => self::OTHER_COMMIT,
            'from_fork' => $fromFork,
            'state' => 'open',
        ])->save();
    }

    /** This test's version as the preview of a pull request whose head is `$branch` at `$commit`. */
    private function previewOf(string $branch, string $commit): void
    {
        $this->version->forceFill(['kind' => 'preview', 'ref_name' => $branch, 'ref_kind' => 'branch'])->save();

        ComponentMount::query()
            ->where('project_version_id', $this->version->id)
            ->update(['selector_kind' => 'pinned_commit', 'selector_value' => $commit]);

        // One from a fork is built only where the project said so (§8.5.10).
        $this->version->project?->forceFill(['fork_builds_enabled' => true])->save();
    }

    /**
     * RM-369: the Read the Docs build keys DocUp accepts and does not act on
     * are named at the top of the log, so an author who pinned a Python
     * version or listed a system package is told it was not what ran.
     */
    public function test_build_keys_docup_does_not_act_on_are_named_in_the_log(): void
    {
        $this->runner->configures('.docup.yaml', self::RTD_BUILD_KEYS);

        [, $build] = $this->build();
        $log = $this->log($build);

        $this->assertSame('published', $build->state, $this->explain($build));
        $this->assertStringContainsString('build.os and build.tools are accepted for Read the Docs compatibility and do NOT choose', $log);
        $this->assertStringContainsString('Listed: os ubuntu-24.04, python 3.12', $log);
        $this->assertStringContainsString('build.apt_packages is accepted but NOT installed', $log);
        $this->assertStringNotContainsString('that may be why it failed', $log, 'a build that passed is not told it may have failed');
    }

    /** RM-369: a failed build step points back at the packages it listed and DocUp did not install. */
    public function test_a_failed_build_points_back_at_the_packages_docup_did_not_install(): void
    {
        $this->runner->configures('.docup.yaml', self::RTD_BUILD_KEYS)->buildExits(1);

        [, $build] = $this->build();

        $this->assertSame('failed', $build->state);
        $this->assertStringContainsString(
            'this build listed build.apt_packages (graphviz), which DocUp does not install. If the build needs one of them, that may be why it failed.',
            $this->log($build),
        );
    }

    /** @param  array<string, mixed>  $change  more of the repository's columns */
    private function makePrivate(array $change = []): void
    {
        $credential = app(CredentialVault::class)->store(
            $this->repository->organisation_id,
            CredentialKind::PersonalAccessToken,
            Provider::BitbucketCloud,
            'bitbucket.org',
            'Handbook',
            ['token' => self::TOKEN],
        );

        $this->repository->forceFill([
            'provider' => Provider::BitbucketCloud,
            'provider_host' => 'bitbucket.org',
            'credential_id' => $credential->id,
            ...$change,
        ])->save();
    }

    /** @return list<string|null> the username each fetch was handed, null for none */
    private function gitUsernames(): array
    {
        $fetches = array_filter($this->runner->jobs(), static fn (array $job): bool => $job['stage'] === Stage::Fetch->value);

        return array_values(array_unique(array_column($fetches, 'git_username')));
    }

    /**
     * Trigger and run one build, as the queue job would.
     *
     * @return array{BuildRequest, Build}
     */
    private function build(?ProjectVersion $version = null, ?Component $component = null): array
    {
        $request = app(BuildTrigger::class)->record(
            version: $version ?? $this->version,
            trigger: 'manual',
            componentId: ($component ?? $this->component)->id,
        );

        $build = app(BuildPipeline::class)->run($request, waitSeconds: 20);

        $this->assertInstanceOf(Build::class, $build, 'refused before a build: '.$request->refresh()->outcome_identifier.' '.$this->runner->errors());

        return [$request, $build];
    }

    /** Build with the version as it was read before something else changed it. */
    private function buildAsItWas(ProjectVersion $stale, Component $component): Build
    {
        $request = app(BuildTrigger::class)->record(version: $stale, trigger: 'manual', componentId: $component->id);
        $build = app(BuildPipeline::class)->run($request->setRelation('version', $stale), waitSeconds: 20);
        $this->assertInstanceOf(Build::class, $build);

        return $build;
    }

    /** Trigger another build of the same version, or null when it was not needed. */
    private function buildAgain(): ?Build
    {
        return app(BuildPipeline::class)->run(
            app(BuildTrigger::class)->record(version: $this->version->refresh(), trigger: 'manual', componentId: $this->component->id),
            waitSeconds: 20,
        );
    }

    /**
     * The address each build container was told, in order.
     *
     * @return list<string|null>
     */
    private function basePathsBuiltFor(): array
    {
        return array_column(
            array_values(array_filter($this->runner->jobs(), static fn (array $job): bool => $job['stage'] === Stage::Build->value)),
            'base_path',
        );
    }

    /** A version of a project that serves this test's component at its root. */
    private function versionMounting(string $projectId, string $slug): ProjectVersion
    {
        $version = new ProjectVersion;
        $version->forceFill([
            'organisation_id' => $this->version->organisation_id,
            'project_id' => $projectId,
            'slug' => $slug,
            'kind' => 'channel',
            'language' => 'en',
            'visibility' => 'public',
        ])->save();

        (new ComponentMount)->forceFill([
            'organisation_id' => $this->version->organisation_id,
            'project_version_id' => $version->id,
            'component_id' => $this->component->id,
            'mount_path' => '',
            'is_primary' => true,
            'min_access_snapshot' => 'public',
        ])->save();

        return $version;
    }

    /**
     * @return array{array<string, string>, array<string, string|null>}
     */
    private function steps(Build $build): array
    {
        $states = [];
        $reasons = [];

        foreach ($build->steps()->get() as $step) {
            $states[$step->stage->value] = $step->state;
            $reasons[$step->stage->value] = $step->failure_identifier;
        }

        return [$states, $reasons];
    }

    private function log(Build $build): string
    {
        $page = app(BuildLogArchive::class)->read($build, 1, 10000);

        return implode("\n", array_map(static fn ($line): string => $line->text, $page->lines));
    }

    private function explain(Build $build): string
    {
        [$states, $reasons] = $this->steps($build);

        return json_encode(['steps' => $states, 'reasons' => $reasons, 'runner' => $this->runner->errors()], JSON_PRETTY_PRINT)
            ."\n".$this->log($build);
    }

    /**
     * A smart-HTTP advertisement of several refs, HEAD on `main`.
     *
     * @param  array<string, string>  $refs  full ref name => commit
     */
    private static function advertisementOf(array $refs): string
    {
        $line = static fn (string $payload): string => sprintf('%04x', strlen($payload) + 4).$payload;
        $body = $line("# service=git-upload-pack\n").'0000'
            .$line(($refs['refs/heads/main'] ?? self::COMMIT)." HEAD\0symref=HEAD:refs/heads/main\n");

        foreach ($refs as $name => $sha) {
            $body .= $line("{$sha} {$name}\n");
        }

        return $body.'0000';
    }

    /** A smart-HTTP ref advertisement for one branch, in pkt-line framing. */
    private static function advertisement(string $sha, string $branch): string
    {
        $line = static fn (string $payload): string => sprintf('%04x', strlen($payload) + 4).$payload;

        return $line("# service=git-upload-pack\n").'0000'
            .$line("{$sha} HEAD\0symref=HEAD:refs/heads/{$branch}\n")
            .$line("{$sha} refs/heads/{$branch}\n")
            .'0000';
    }
}
