<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Auth\ApiTokens;
use App\Auth\Capability;
use App\Auth\OrganisationContext;
use App\Auth\Role;
use App\Domains\AgreeingResolvers;
use App\Domains\DnsInstructions;
use App\Domains\DomainVerifier;
use App\Models\Domain;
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
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\ArchiveWriter;
use Tests\Support\FakeDnsRecords;
use Tests\TestCase;

/**
 * 🛑 Phase 33's first exit criterion, the whole sentence.
 *
 * > "A script creates an organisation, a project, three component sources,
 * > publishes artifacts, sets a domain and reads the served page using **only**
 * > the API."
 *
 * {@see ResourceApiTest} proves the *provisioning* half as a walk. This file
 * proves the end: it publishes a real tree through §8.19.6's upload endpoint,
 * proves the hostname through §8.10.4's endpoint, mounts the project on it, and
 * then **reads the page over HTTP on that hostname**. Nothing is faked except
 * the artifact disk and the DNS the resolvers see.
 *
 * 🛑 Separate from `ResourceApiTest` on purpose. That file is a contract test
 * over the resource surface and runs in a fraction of a second; this one writes
 * tar archives, publishes manifests and dispatches requests through the real
 * kernel on a real documentation host. Folding them together would make the
 * contract tests pay the fixture's cost on every run, and §9.4's testing
 * discipline is explicit that a suite nobody runs is a suite nobody reads.
 *
 * 🛑 What it does **not** prove is that bytes arrive — the handoff hands the
 * edge a header and there is no edge in a test process, which is what the CI
 * edge-driver matrix is for. `DocumentServingTest` carries the same note. What
 * is proven here is everything up to the header, which is all of the
 * authorisation.
 */
final class ExitCriterionWalkTest extends TestCase
{
    use DatabaseTransactions;

    private OrganisationContext $context;

    private User $operator;

    private string $fixtures;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('artifacts');

        // The manifests are immutable and cached forever (§10.4, §8.8.1), so a
        // second run in the same process would read the first's.
        Cache::flush();

        $this->fixtures = sys_get_temp_dir().'/docup-walk-'.getmypid();

        if (! is_dir($this->fixtures)) {
            mkdir($this->fixtures, 0o755, true);
        }

        $this->context = app(OrganisationContext::class);
        $this->context->spanAllOrganisations();

        $this->operator = User::query()->create([
            'name' => 'Operator',
            'email' => 'walk-'.bin2hex(random_bytes(4)).'@example.test',
            'password' => 'x',
        ]);

        // §12.2's installation owner: a NULL `scope_id`, which is what reaches
        // an organisation that does not exist yet.
        DB::table('role_assignments')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => null,
            'subject_type' => 'user',
            'subject_id' => $this->operator->id,
            'scope_type' => 'installation',
            'scope_id' => null,
            'role' => Role::InstallationOwner->value,
            'source' => 'manual',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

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

    // ------------------------------------------------------- the exit criterion

    public function test_a_script_provisions_publishes_sets_a_domain_and_reads_the_page(): void
    {
        $slug = 'walk'.bin2hex(random_bytes(3));

        // ---- the organisation (the one session-authenticated step; see the
        // ---- §1.1 amendment on §17's Phase 33 criterion)

        $organisation = $this->actingAs($this->operator)
            ->postJson('/api/v3/organisations', ['slug' => $slug, 'name' => 'Walk Co'])
            ->assertCreated()
            ->json('data.id');

        $this->assertIsString($organisation);

        $token = $this->mintFor($organisation);

        // ---- the project, a component and its three sources

        $project = $this->withToken($token)
            ->postJson('/api/v3/projects', [
                'slug' => $slug,
                'name' => 'Handbook',
                // Public, because the criterion ends in reading the page and
                // §8.12 would otherwise correctly demand a reader session.
                'visibility' => 'public',
            ])
            ->assertCreated()
            ->json('data.id');

        $this->assertIsString($project);

        $component = $this->withToken($token)
            ->postJson('/api/v3/components', ['key' => 'docs', 'name' => 'Docs'])
            ->assertCreated()
            ->json('data.id');

        $this->assertIsString($component);

        foreach (['guide', 'api', 'glossary'] as $module) {
            $repository = $this->withToken($token)
                ->postJson('/api/v3/repositories', [
                    'url' => "https://github.com/{$slug}/{$module}.git",
                    'provider' => 'github',
                ])
                ->assertCreated()
                ->json('data.id');

            $this->withToken($token)
                ->postJson("/api/v3/components/{$component}/sources", [
                    'repository' => $repository,
                    'module' => $module,
                ])
                ->assertCreated();
        }

        // ---- a version, and the artifacts published into it (§8.19.6)

        $version = $this->withToken($token)
            ->postJson("/api/v3/projects/{$project}/versions", ['slug' => 'latest'])
            ->assertCreated()
            ->json('data.id');

        $this->assertIsString($version);

        /*
         * 🛑 §8.6.14's default version is an explicit stored pointer, and
         * nothing in §8.19.1's floor sets it: `VersionOperations::create()`
         * reconciles the `stable`/`latest` channel pointers, which is a
         * different question. So a project's first version is created and the
         * project still has no default — and `/` on its hostname has nothing to
         * redirect to. Recorded in the build log as owed rather than patched
         * here, because the fix belongs to §8.6.14's own surface; the walk
         * addresses the version directly, which is what §8.9.7 serves.
         */
        /*
         * 🛑 `project_versions.visibility` defaults to `restricted` (§10.4,
         * fail-closed), so the version has to be opened explicitly — and this
         * walk is what found that §8.19.1's floor had no endpoint for it. The
         * page below was a 404 with `deny:version_visibility` until there was
         * one, which is §12.3's lattice working and the API surface missing.
         */
        $this->withToken($token)
            ->putJson(
                "/api/v3/projects/{$project}/versions/{$version}/visibility",
                ['visibility' => 'public'],
            )
            ->assertOk()
            ->assertJsonPath('data.visibility', 'public');

        $this->withToken($token)
            ->postJson(
                "/api/v3/projects/{$project}/versions/{$version}/uploads",
                ['archive' => $this->archive()],
            )
            ->assertCreated();

        // ---- the domain: added unproven, proven, then mounted

        $host = "docs.{$slug}.example";

        $added = $this->withToken($token)
            ->postJson('/api/v3/domains', ['host' => $host])
            ->assertCreated();

        $domain = $added->json('data.id');
        $this->assertIsString($domain);
        $this->assertSame('pending', $added->json('data.state'));

        // 🛑 §8.10.4: nothing serves before proof. The script publishes the
        // record the 201 told it to publish, and the resolvers both see it.
        $this->publishTheRecordTheApiAskedFor($domain);

        $proven = $this->withToken($token)->postJson("/api/v3/domains/{$domain}/verify");

        $proven->assertOk();
        $this->assertContains($proven->json('data.state'), ['verified', 'active']);

        $this->withToken($token)
            ->postJson("/api/v3/domains/{$domain}/mounts", ['project' => $project])
            ->assertCreated();

        // ---- and the page, read over HTTP on the hostname the script set

        $page = $this->getExactly("http://{$host}/en/latest/");

        $page->assertOk();

        $accel = (string) $page->headers->get('X-Accel-Redirect');

        // 🛑 §8.9.8: the application sent a header, not a body. Documentation
        // bytes never traverse PHP, and an assertion on the body here would be
        // asserting the opposite of the architecture.
        $this->assertStringStartsWith(ArtifactHandoff::INTERNAL_PREFIX.'/builds/', $accel);
        $this->assertStringEndsWith('/html/index.html', $accel);
    }

    // ------------------------------------------------------------------ fixtures

    /**
     * A GET that preserves the path exactly, trailing slash included.
     *
     * `$this->get()` cannot express one — Laravel trims the slashes, and §8.9.7
     * makes `/en/latest/` and `/en/latest` different requests. The same note is
     * on `DocumentServingTest::getExactly()`, which is where it was learned.
     *
     * @return TestResponse<Response>
     */
    private function getExactly(string $url): TestResponse
    {
        return TestResponse::fromBaseResponse($this->app->handle(Request::create($url, 'GET')));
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

    /**
     * Publish, into two agreeing fake resolvers, exactly the record the 201's
     * `dns` block named.
     *
     * 🛑 Read out of {@see DnsInstructions} rather than constructed here, which
     * is the point: §8.10.8's instructions are what an operator follows, so a
     * test that built the record itself would prove the verifier agrees with
     * the test rather than with the documentation the API publishes.
     */
    private function publishTheRecordTheApiAskedFor(string $domainId): void
    {
        $this->context->spanAllOrganisations();

        $domain = Domain::query()->whereKey(Uuid::toBytes($domainId))->firstOrFail();

        $this->context->forget();

        $apex = $this->docsApex();
        $record = DnsInstructions::for($domain, $apex)->records[0];

        $resolvers = [];

        foreach (['alpha', 'beta'] as $label) {
            $resolvers[] = $record['type'] === 'TXT'
                ? (new FakeDnsRecords($label))->withTxt($record['name'], [$record['value']])
                : (new FakeDnsRecords($label))->withCname($record['name'], $record['value']);
        }

        $this->app->bind(
            DomainVerifier::class,
            static fn (): DomainVerifier => new DomainVerifier(new AgreeingResolvers($resolvers), $apex),
        );
    }

    private function docsApex(): string
    {
        $apex = config('docup.origins.docs');

        return is_string($apex) && $apex !== '' ? $apex : 'docup-docs.test';
    }

    /** A token holding every capability this walk needs. */
    private function mintFor(string $organisationUuid): string
    {
        $this->context->spanAllOrganisations();

        $organisation = Organisation::query()->whereKey(Uuid::toBytes($organisationUuid))->firstOrFail();

        $this->context->for($organisation->id);

        [, $plaintext] = app(ApiTokens::class)->mint(
            user: $this->operator,
            organisation: $organisation,
            name: 'walker-'.bin2hex(random_bytes(3)),
            capabilities: [
                Capability::OrganisationView,
                Capability::OrganisationRepositoryManage,
                Capability::OrganisationComponentManage,
                Capability::OrganisationDomainManage,
                Capability::ProjectView,
                Capability::ProjectCreate,
                Capability::ProjectUpdate,
                Capability::ProjectVisibilityUpdate,
                Capability::ProjectVersionPublish,
            ],
        );

        $this->context->forget();

        return (string) $plaintext;
    }
}
