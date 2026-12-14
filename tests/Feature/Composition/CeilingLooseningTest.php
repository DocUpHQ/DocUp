<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Composition;

use App\Artifacts\Publisher;
use App\Auth\AccessLevel;
use App\Auth\ApiTokens;
use App\Auth\Capability;
use App\Auth\OrganisationContext;
use App\Auth\Role;
use App\Builds\RunnerArtifact;
use App\Composition\Components;
use App\Composition\Mounts;
use App\Http\Middleware\RejectNonCanonicalPath;
use App\Models\Build;
use App\Models\Component;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Models\User;
use App\Serving\NotFoundChain;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Serving\ComponentCeilingServingTest;
use Tests\Support\AbuseCorpus;
use Tests\Support\ArchiveWriter;
use Tests\TestCase;

/**
 * 🛑 §8.7.7's loosening, over the real serving path (B-01).
 *
 * > "Loosening a ceiling MUST be a separate audited action that
 * > re-validates every existing mount and unpublishes any version it would
 * > declassify."
 *
 * Phase 40's exit criterion: "Loosening a component's ceiling unpublishes
 * every version it would declassify, and readers get 404 for them."
 *
 * ## 🛑 Why the fixture declassifies the version before loosening
 *
 * For {@see ComponentCeilingServingTest}'s reason: a ceiling can sit above
 * its version's visibility only if the version moved after the mount was
 * made (§18.23). Inside that mount the ceiling is then the only protection —
 * the published manifest carries it and the read side re-checks it — and
 * the publish-time backstop refuses to publish the version again while it
 * stands. Loosening the ceiling removed the backstop: the next automatic
 * publication minted a manifest at the loosened ceiling and served the
 * component to every reader the version admits, with nobody deciding.
 * Calling the loosening harmless because "every existing mount was validated
 * against a stricter ceiling" is the trap: that is true when the mount is made
 * and false by the time it matters.
 */
final class CeilingLooseningTest extends TestCase
{
    use DatabaseTransactions;

    private OrganisationContext $context;

    private Organisation $organisation;

    private Project $project;

    private ProjectVersion $version;

    private Components $components;

    private Mounts $mounts;

    /** @var array<string, Component> */
    private array $parts = [];

    /** @var array<string, ProjectVersion> the throwaway version each component was built on */
    private array $staging = [];

    private string $host;

    private string $fixtures;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('artifacts');
        Cache::flush();

        $this->fixtures = sys_get_temp_dir().'/docup-loosening-'.getmypid();

        if (! is_dir($this->fixtures)) {
            mkdir($this->fixtures, 0o755, true);
        }

        $this->context = app(OrganisationContext::class);
        $this->context->spanAllOrganisations();

        $slug = 'loosening-'.bin2hex(random_bytes(3));
        $this->host = $slug.'.'.$this->docsApex();

        $this->organisation = Organisation::query()->create([
            'name' => 'Loosening Co',
            'slug' => 'loosening-'.bin2hex(random_bytes(4)),
        ]);

        $this->context->for($this->organisation->id);

        // `restricted` to begin with, so the mounts below are legal.
        $this->project = Project::query()->create([
            'slug' => $slug,
            'name' => 'Composed',
            'visibility' => AccessLevel::Restricted->value,
        ]);

        $this->version = new ProjectVersion;
        $this->version->forceFill([
            'organisation_id' => $this->organisation->id,
            'project_id' => $this->project->id,
            'slug' => 'v1',
            'kind' => 'channel',
            'language' => 'en',
            'visibility' => AccessLevel::Restricted->value,
        ])->save();

        $this->project->forceFill(['default_version_id' => $this->version->id])->save();

        $this->components = new Components;
        $this->mounts = new Mounts;

        $this->giveTheProjectADefaultSubdomain();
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
     * 🛑 The exit criterion, through the API an operator uses and the path a
     * reader takes.
     *
     * Both the version root and the formerly protected mount answer 404, and
     * the reason is that the version is not published. A 404 for any other
     * reason — a missing file, a ceiling refusal — would not be the
     * withdrawal this asserts.
     *
     * Since S2-08 an unpublished version answers with the concealed 404,
     * which says nothing about its cause, so the reason is asserted where
     * `DocumentController::conceal()` puts it: the server log.
     */
    public function test_loosening_a_ceiling_unpublishes_the_version_it_would_declassify(): void
    {
        $this->composeAndPublish();
        $this->declassifyTheVersion();

        // The controls: the version is served, and the ceiling holds its mount.
        $this->read('/en/v1/')->assertOk();
        $this->read('/en/v1/internal/')->assertStatus(401);

        $this->context->for($this->organisation->id);
        $manifestId = $this->freshVersion()->getRawOriginal('published_manifest_id');
        $this->assertIsString($manifestId, 'the fixture did not publish');

        $this->withToken($this->operatorToken())
            ->putJson(
                '/api/v3/components/'.Uuid::toText($this->parts['internal']->id).'/min-access',
                ['min_access' => AccessLevel::Public->value],
            )
            ->assertOk()
            ->assertJsonPath('data.min_access', AccessLevel::Public->value);

        // Once, before the loop: a second `Log::spy()` on a facade that is
        // already a spy returns null rather than a fresh spy.
        $log = Log::spy();

        foreach (['/en/v1/', '/en/v1/internal/'] as $path) {
            $response = $this->read($path);

            $this->assertSame(
                AbuseCorpus::expect('composition-012'),
                (string) $response->getStatusCode(),
                '🛑 §8.7.7: a loosening that declassifies a version must unpublish it ('.$path.')',
            );
            $response->assertHeader(RejectNonCanonicalPath::RESOLVER_HEADER, NotFoundChain::HEADER_RULE);
            $log->shouldHaveReceived('debug')->withArgs(
                static fn (string $message, array $context = []): bool => $message === 'docup.serving.concealed'
                    && ($context['path'] ?? null) === $path
                    && ($context['reason'] ?? null) === 'version.not_servable:version.not_published',
            )->once();
        }

        $this->context->for($this->organisation->id);
        $version = $this->freshVersion();

        $this->assertFalse($version->published);
        $this->assertTrue($version->pinned, '🛑 §8.8.5: withdrawn, and held there until a person decides');
        $this->assertStringContainsString($this->parts['internal']->key, (string) $version->pinned_reason);

        // The pointer is kept: the manifest is immutable (§10.4) and still the
        // version's last good composition, for a rollback or a republish.
        $this->assertSame($manifestId, $version->getRawOriginal('published_manifest_id'));

        // The control: the version the component was built on is `restricted`
        // throughout, so the loosening widens nothing there and it stays up.
        $this->assertTrue(
            $this->staging['internal']->fresh()?->published,
            'a version the old ceiling never protected must not be withdrawn',
        );

        // Audited twice: the withdrawal, and the loosening that names it.
        $withdrawn = DB::table('audit_events')
            ->where('action', 'version.unpublished')
            ->where('subject_id', $this->version->id)
            ->first();

        $this->assertNotNull($withdrawn, 'the withdrawal must be audited');
        $this->assertSame('component.ceiling_loosened', $withdrawn->reason_code ?? null);

        $loosened = DB::table('audit_events')
            ->where('action', 'component.ceiling.loosened')
            ->where('subject_id', $this->parts['internal']->id)
            ->first();

        $this->assertNotNull($loosened, 'the loosening must be audited');
        $this->assertStringContainsString(Uuid::toText($this->version->id), (string) ($loosened->payload ?? ''));
        $this->assertStringNotContainsString(
            Uuid::toText($this->staging['internal']->id),
            (string) ($loosened->payload ?? ''),
        );
    }

    /**
     * 🛑 And it stays withdrawn: the next automatic publication does not
     * bring it back.
     *
     * This is the path B-01 ran through — a webhook build after the
     * loosening — so it is asserted directly rather than left to the pin's
     * existence. §8.8.5's pin "blocks automatic republication until a human
     * unpins", and a pin nothing reads blocks nothing. A person may still
     * republish, deliberately, and only then is the component served under
     * its new ceiling: that is the decision the withdrawal hands back.
     */
    public function test_a_withdrawn_version_is_not_republished_automatically(): void
    {
        $this->composeAndPublish();
        $this->declassifyTheVersion();

        $this->components->setMinAccess($this->parts['internal'], AccessLevel::Public);

        $publisher = app(Publisher::class);
        $build = $this->latestBuildOf($this->parts['handbook']);

        $automatic = $publisher->publishExistingBuild($this->freshVersion(), $build);

        $this->assertFalse($automatic->published, '🛑 §8.8.5: a pin blocks automatic republication');
        $this->assertNull($automatic->manifest, 'a refused publication mints nothing');
        $this->assertFalse($this->freshVersion()->published);

        $this->assertNotSame(200, $this->read('/en/v1/internal/')->getStatusCode());
        $this->read('/en/v1/')->assertNotFound();

        // The way back is a person's.
        $this->context->for($this->organisation->id);

        $person = User::query()->create([
            'name' => 'Publisher',
            'email' => 'p-'.bin2hex(random_bytes(5)).'@example.com',
            'password' => 'x',
        ]);

        $deliberate = $publisher->publishExistingBuild($this->freshVersion(), $build, $person->id);

        $this->assertTrue($deliberate->published, 'a person may republish a withdrawn version');

        $this->read('/en/v1/')->assertOk();
        $this->read('/en/v1/internal/')->assertOk();
    }

    /**
     * A version the old ceiling never protected stays published.
     *
     * Its own visibility already demands everything the old ceiling did, so
     * the loosening widens nothing for its readers — and withdrawing it
     * would take documentation away from them for no reason.
     */
    public function test_a_version_the_ceiling_never_protected_stays_published(): void
    {
        $this->composeAndPublish();

        $this->components->setMinAccess($this->parts['internal'], AccessLevel::Public);

        $version = $this->freshVersion();

        $this->assertTrue($version->published);
        $this->assertFalse($version->pinned);
        $this->assertFalse(
            DB::table('audit_events')
                ->where('action', 'version.unpublished')
                ->where('subject_id', $this->version->id)
                ->exists(),
            'nothing was declassified, so nothing was withdrawn',
        );
    }

    // ---------------------------------------------------------------- helpers

    /** A public component at the root and a `restricted` one at `internal`, published. */
    private function composeAndPublish(): void
    {
        $this->parts['handbook'] = $this->makeComponent('handbook', AccessLevel::Public);
        $this->parts['internal'] = $this->makeComponent('internal', AccessLevel::Restricted);

        $this->mounts->attach($this->version, $this->parts['handbook'], '', isPrimary: true);
        $this->mounts->attach($this->version, $this->parts['internal'], 'internal', isPrimary: false);

        foreach ($this->parts as $name => $component) {
            $this->buildFor($name, $component);
        }

        $outcome = app(Publisher::class)->publishExistingBuild(
            $this->version,
            $this->latestBuildOf($this->parts['handbook']),
        );

        $this->assertTrue($outcome->published, 'the fixture did not publish');
    }

    /**
     * 🛑 §18.23's declassification: the project and the version made public
     * after publishing, as `ProjectVisibilityController` permits without
     * re-validating a mount.
     */
    private function declassifyTheVersion(): void
    {
        $this->project->forceFill(['visibility' => AccessLevel::Public->value])->save();
        $this->version->forceFill(['visibility' => AccessLevel::Public->value])->save();

        Cache::flush();
    }

    private function makeComponent(string $key, AccessLevel $minAccess): Component
    {
        return $this->components->register(
            organisationId: $this->organisation->id,
            key: $key.'-'.bin2hex(random_bytes(3)),
            name: ucfirst($key),
            minAccess: $minAccess,
        );
    }

    /**
     * A real ingested build for one component, on a throwaway `restricted`
     * version of its own — the strictest target holds every component.
     */
    private function buildFor(string $name, Component $component): Build
    {
        $project = Project::query()->create([
            'slug' => 'staging-'.bin2hex(random_bytes(4)),
            'name' => 'Staging',
            'visibility' => AccessLevel::Restricted->value,
        ]);

        $staging = new ProjectVersion;
        $staging->forceFill([
            'organisation_id' => $this->organisation->id,
            'project_id' => $project->id,
            'slug' => 'latest',
            'kind' => 'channel',
            'language' => 'en',
            'visibility' => AccessLevel::Restricted->value,
        ])->save();

        $project->forceFill(['default_version_id' => $staging->id])->save();

        $this->mounts->attach($staging, $component, '', isPrimary: true);

        $writer = new ArchiveWriter;
        $writer->add(
            'html/index.html',
            "<!doctype html><html><head></head><body>{$component->key}</body></html>\n",
        );

        // The runner's door, as `BuildPipeline` publishes a component's own
        // build: since RM-211 an upload may not write a component another
        // project mounts, and this one is selected by the project under test.
        $outcome = app(Publisher::class)->publishFrom(new RunnerArtifact(
            $writer->toTarGz($this->fixtures.'/t-'.bin2hex(random_bytes(4)).'.tar.gz'),
            $staging,
            null,
            [],
        ));

        $build = $outcome->build;
        $this->assertInstanceOf(Build::class, $build);

        $this->staging[$name] = $staging;

        return $build;
    }

    private function latestBuildOf(Component $component): Build
    {
        /** @var Build */
        return Build::query()
            ->where('component_id', $component->id)
            ->whereIn('state', ['published', 'success_unpublished'])
            ->orderByDesc('finished_at')
            ->orderByDesc('id')
            ->firstOrFail();
    }

    private function freshVersion(): ProjectVersion
    {
        $version = $this->version->fresh();

        $this->assertInstanceOf(ProjectVersion::class, $version);

        return $version;
    }

    /**
     * A token that may change a component's ceiling, held by an installation
     * owner — the operator §8.7.7's separate action is written for.
     */
    private function operatorToken(): string
    {
        $this->context->spanAllOrganisations();

        $operator = User::query()->create([
            'name' => 'Operator',
            'email' => 'o-'.bin2hex(random_bytes(5)).'@example.com',
            'password' => 'x',
        ]);

        DB::table('role_assignments')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => null,
            'subject_type' => 'user',
            'subject_id' => $operator->id,
            'scope_type' => 'installation',
            'scope_id' => null,
            'role' => Role::InstallationOwner->value,
            'source' => 'manual',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->context->for($this->organisation->id);

        [, $plaintext] = app(ApiTokens::class)->mint(
            user: $operator,
            organisation: $this->organisation,
            name: 'loosening-'.bin2hex(random_bytes(3)),
            capabilities: [Capability::OrganisationComponentManage],
        );

        $this->context->forget();

        return (string) $plaintext;
    }

    /**
     * One real documentation request through the whole kernel.
     *
     * @return TestResponse<Response>
     */
    private function read(string $path): TestResponse
    {
        $request = Request::create(
            'https://'.$this->host.$path,
            'GET',
            [],
            [],
            [],
            ['REMOTE_ADDR' => '127.0.0.1'],
        );

        /** @var TestResponse<Response> */
        return TestResponse::fromBaseResponse($this->app->handle($request));
    }

    private function docsApex(): string
    {
        $apex = config('docup.origins.docs');

        return is_string($apex) && $apex !== '' ? $apex : 'docup-docs.test';
    }

    private function giveTheProjectADefaultSubdomain(): void
    {
        $domainId = Uuid::v7();

        DB::table('domains')->insert([
            'id' => $domainId,
            'organisation_id' => $this->organisation->id,
            'host' => $this->host,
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
