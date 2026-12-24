<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Serving;

use App\Access\ReaderGate;
use App\Artifacts\ArtifactIngestor;
use App\Artifacts\ArtifactStore;
use App\Artifacts\Publisher;
use App\Auth\AccessLevel;
use App\Auth\OrganisationContext;
use App\Auth\Providers\Bindings;
use App\Auth\Providers\BindingState;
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
use App\Operations\Exceptions\UnreadableStoredFormat;
use App\Readers\Grants\Grant;
use App\Readers\ReaderCookies;
use App\Readers\ReaderSessions;
use App\Serving\ManifestReader;
use App\Serving\RejectionReason;
use App\Support\Uuid;
use Illuminate\Cache\RedisStore;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\ArchiveWriter;
use Tests\TestCase;

/**
 * 🛑 Phase 14's serving surfaces: §8.7.16's cross-reference namespace,
 * §8.7.21's `/_/composition`, and §8.7.15's shadow redirects.
 *
 * All three are reached through the real route table and the real
 * middleware stack, because each one lives under `/_/` — §7.3's reserved,
 * unmountable namespace — and the thing most likely to be wrong about a
 * reserved route is its position relative to the catch-all, which only a
 * real request can show.
 */
final class CompositionServingTest extends TestCase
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

    private string $host;

    private string $fixtures;

    private string $domainId;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('artifacts');
        Cache::flush();

        $this->fixtures = sys_get_temp_dir().'/docup-xref-'.getmypid();

        if (! is_dir($this->fixtures)) {
            mkdir($this->fixtures, 0o755, true);
        }

        $this->context = app(OrganisationContext::class);
        $this->context->spanAllOrganisations();

        $slug = 'composed-'.bin2hex(random_bytes(3));
        $this->host = $slug.'.'.$this->docsApex();

        $this->organisation = Organisation::query()->create([
            'name' => 'Composed Co',
            'slug' => 'composed-'.bin2hex(random_bytes(4)),
        ]);

        $this->context->for($this->organisation->id);

        $this->project = Project::query()->create([
            'slug' => $slug,
            'name' => 'Composed',
            'visibility' => 'public',
        ]);

        $this->version = new ProjectVersion;
        $this->version->forceFill([
            'organisation_id' => $this->organisation->id,
            'project_id' => $this->project->id,
            'slug' => 'v1',
            'kind' => 'channel',
            'language' => 'en',
            'visibility' => 'public',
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
     * 🛑 §8.7.16: "Cross-component links MUST resolve at serve time through
     * `/_/x/{component_key}/{path}` against the published manifest, 302'd".
     */
    public function test_a_cross_component_reference_redirects_to_where_it_is_mounted(): void
    {
        $this->composeTwoComponents();

        $this->getExactly("http://{$this->host}/_/x/{$this->parts['glossary']->key}/terms.html")
            ->assertStatus(302)
            ->assertHeader('Location', '/en/v1/glossary/terms.html');
    }

    /**
     * 🛑 RM-621 (§8.7.16): a host serving two projects resolves each one's
     * component in that project. Every `/_/x/` link answered for the first
     * mount the database returned, so the second project's links went to the
     * first project or to a 404.
     */
    public function test_two_projects_on_one_host_each_resolve_their_own_component(): void
    {
        $this->composeTwoComponents();

        // A second project, mounted at /b on the same host, with its own component.
        [$projectA, $versionA] = [$this->project, $this->version];
        $this->project = Project::query()->create(['slug' => 'second-'.bin2hex(random_bytes(3)), 'name' => 'Second', 'visibility' => 'public']);
        $this->version = new ProjectVersion;
        $this->version->forceFill([
            'organisation_id' => $this->organisation->id, 'project_id' => $this->project->id,
            'slug' => 'v1', 'kind' => 'channel', 'language' => 'en', 'visibility' => 'public',
        ])->save();
        $this->project->forceFill(['default_version_id' => $this->version->id])->save();
        $this->parts['manual'] = $this->makeComponent('manual');
        $this->parts['reference'] = $this->makeComponent('reference');
        $this->mounts->attach($this->version, $this->parts['manual'], '', isPrimary: true);
        $this->mounts->attach($this->version, $this->parts['reference'], 'reference', isPrimary: false);
        $this->buildFor($this->parts['manual'], ['html/index.html']);
        $this->buildFor($this->parts['reference'], ['html/index.html', 'html/terms.html']);
        app(Publisher::class)->publishExistingBuild($this->version, $this->latestBuildOf($this->parts['manual']));
        DB::table('domain_mounts')->insert([
            'id' => Uuid::v7(), 'organisation_id' => $this->organisation->id, 'domain_id' => $this->domainId,
            'project_id' => $this->project->id, 'path_prefix' => 'b', 'mode' => 'serve',
            'mount_exposure' => 'inherit', 'position' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
        [$this->project, $this->version] = [$projectA, $versionA];
        Cache::flush();

        $this->getExactly("http://{$this->host}/_/x/{$this->parts['glossary']->key}/terms.html")
            ->assertStatus(302)
            ->assertHeader('Location', '/en/v1/glossary/terms.html');

        $second = $this->getExactly("http://{$this->host}/_/x/{$this->parts['reference']->key}/terms.html");
        $second->assertStatus(302);
        $this->assertStringStartsWith('/b/', (string) $second->headers->get('Location'), '🛑 the second project\'s component resolved somewhere else');
        $this->assertStringEndsWith('reference/terms.html', (string) $second->headers->get('Location'));
    }

    /**
     * The redirect follows the MOUNT, not the component, which is what
     * makes a recomposition invisible to the author who wrote the link.
     */
    public function test_moving_the_mount_moves_the_redirect_without_touching_the_build(): void
    {
        $this->composeTwoComponents();

        $mount = $this->version->mounts()
            ->where('component_id', $this->parts['glossary']->id)
            ->firstOrFail();

        $this->mounts->detach($mount);
        $this->mounts->attach($this->version, $this->parts['glossary'], 'reference/terms', isPrimary: false);

        /*
         * 🛑 Refreshed first. SPEC 8.8.4's compare-and-swap reads the
         * pointer the caller captured, and this model was loaded before the
         * first publish — so republishing from it would lose the race
         * against itself, the test would still pass, and it would be
         * asserting that nothing changed.
         */
        $republished = app(Publisher::class)->publishExistingBuild(
            $this->version->refresh(),
            $this->latestBuildOf($this->parts['handbook']),
        );

        $this->assertTrue($republished->published, 'the recomposition actually published');

        Cache::flush();

        $this->getExactly("http://{$this->host}/_/x/{$this->parts['glossary']->key}/terms.html")
            ->assertStatus(302)
            ->assertHeader('Location', '/en/v1/reference/terms/terms.html');
    }

    /** A component this version does not mount is a 404, not a guess. */
    public function test_a_reference_to_an_unmounted_component_is_not_found(): void
    {
        $this->composeTwoComponents();

        $this->getExactly("http://{$this->host}/_/x/not-a-component/terms.html")
            ->assertNotFound();
    }

    /**
     * 🛑 §8.7.16: "`objects.inv` and a per-component cross-reference map
     * MUST be served **directly at a stable path with no redirect**, so
     * Sphinx intersphinx never depends on redirect-following."
     *
     * The assertion is on the **status**, not on the body: a 200 is the
     * whole requirement, and a 302 here is the failure that breaks
     * somebody else's build a year later.
     */
    public function test_objects_inv_is_served_directly_with_no_redirect(): void
    {
        $this->composeTwoComponents(withInventory: true);

        $response = $this->getExactly(
            "http://{$this->host}/_/x/{$this->parts['glossary']->key}/objects.inv",
        );

        $response->assertOk();
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertPrivateEverywhere($response);
        $this->assertPrivateEverywhere($this->getExactly("http://{$this->host}/_/x/no-such-component/objects.inv"));
        $this->assertSame(
            'application/octet-stream',
            $response->headers->get('Content-Type'),
            'a browser must not try to render an inventory',
        );
    }

    /**
     * 🛑 A component keyed with digits keeps its place in the map. PHP made
     * the decoded key `2024` an int, and the loader skipped it, so its
     * inventory and every cross-reference into it answered 404 (RM-797,
     * B09-12).
     */
    public function test_a_component_keyed_with_digits_is_in_the_cross_reference_map(): void
    {
        $this->composeTwoComponents(withInventory: true);
        $manifestId = (string) $this->version->refresh()->getRawOriginal('published_manifest_id');

        $row = DB::table('project_version_manifests')->where('id', $manifestId)->value('xref_json');
        $decoded = json_decode((string) $row, true, 16, JSON_THROW_ON_ERROR);
        $decoded['components']['2024'] = $decoded['components'][$this->parts['glossary']->key];
        DB::table('project_version_manifests')->where('id', $manifestId)->update(['xref_json' => json_encode($decoded, JSON_THROW_ON_ERROR)]);
        Cache::flush();

        $map = app(ManifestReader::class)->crossReferences($manifestId);

        $this->assertArrayHasKey('2024', $map, 'a component keyed with digits was dropped from the map');
    }

    /**
     * 🛑 A build whose file manifest could not be read is not remembered as
     * empty for a week. An artifact volume not yet mounted, or a build half
     * way back from quarantine, made all its pages 404 until the cache went
     * (RM-797, B09-9).
     */
    public function test_a_build_whose_manifest_was_missing_is_read_again(): void
    {
        $this->composeTwoComponents();
        $build = $this->latestBuildOf($this->parts['glossary']);
        $buildText = Uuid::toText($build->id);
        $store = app(ArtifactStore::class);
        $key = $store->keyFor($build->id, 'manifest').'/manifest.json';
        $bytes = (string) $store->get($key);
        Cache::flush();

        Storage::disk('artifacts')->delete($key);
        ManifestReader::forgetDecoded();
        $this->assertSame([], app(ManifestReader::class)->files($buildText), 'the premise: the manifest is missing');

        Storage::disk('artifacts')->put($key, $bytes);
        ManifestReader::forgetDecoded();

        // Remembered for half a minute, not the week a readable manifest is.
        // Redis keeps its own clock, so there the expiry is read; the array
        // store keeps the application's, so there the clock is moved.
        $store = Cache::getStore();

        if ($store instanceof RedisStore) {
            $ttl = (int) $store->connection()->ttl($store->getPrefix().'manifest:files:'.$buildText);
            $this->assertGreaterThan(0, $ttl);
            $this->assertLessThanOrEqual(30, $ttl, 'an unreadable manifest was remembered as long as a readable one');
            Cache::forget('manifest:files:'.$buildText);
        } else {
            $this->travel(31)->seconds();
        }

        $this->assertNotSame([], app(ManifestReader::class)->files($buildText));
    }

    /** A component with no inventory answers 404, never a broken handoff. */
    public function test_a_component_without_an_inventory_answers_not_found(): void
    {
        $this->composeTwoComponents();

        $this->getExactly("http://{$this->host}/_/x/{$this->parts['glossary']->key}/objects.inv")
            ->assertNotFound();
    }

    /** The map is served directly too, for the same reason. */
    public function test_the_cross_reference_map_is_served_directly(): void
    {
        $this->composeTwoComponents();

        $response = $this->getExactly(
            "http://{$this->host}/_/x/{$this->parts['glossary']->key}/_xref.json",
        );

        $response->assertOk();

        /** @var array{components: array<string, array<string, mixed>>} $payload */
        $payload = $response->json();

        $this->assertArrayHasKey($this->parts['glossary']->key, $payload['components']);
        $this->assertSame('glossary', $payload['components'][$this->parts['glossary']->key]['mount_path']);
    }

    /**
     * 🛑 §8.7.21: "the resolved composition of every published version —
     * each component, resolved ref, commit, build id and build time — at
     * `/_/composition`".
     */
    public function test_the_composition_endpoint_names_every_component_and_commit(): void
    {
        $this->composeTwoComponents();

        $response = $this->getExactly("http://{$this->host}/_/composition");
        $response->assertOk();

        /*
         * The document names its own shape, and what a reader may read is
         * never stored by a shared cache (§9.3.2).
         */
        $this->assertSame('docup.composition/1', $response->json('schema'));
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
        $this->assertTrue($response->headers->hasCacheControlDirective('private'));
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        // 🛑 And the two lines behind it, for a CDN that overrides Cache-Control (RM-807, B21-12).
        $this->assertPrivateEverywhere($response);

        /** @var array{versions: list<array<string, mixed>>} $payload */
        $payload = $response->json();

        $this->assertCount(1, $payload['versions']);

        $version = $payload['versions'][0];

        $this->assertSame($this->project->slug, $version['project']);
        $this->assertSame('', $version['mount'], 'the host root');
        $this->assertSame('v1', $version['version']);
        $this->assertCount(2, $version['components']);

        $keys = array_map(
            static fn (array $component): string => (string) $component['component'],
            $version['components'],
        );

        sort($keys, SORT_STRING);
        $expected = [$this->parts['glossary']->key, $this->parts['handbook']->key];
        sort($expected, SORT_STRING);

        $this->assertSame($expected, $keys);

        foreach ($version['components'] as $component) {
            $this->assertNotNull($component['commit'], 'every component names its commit');
            $this->assertNotNull($component['build'], 'and the build that produced it');
            $this->assertNotNull($component['built_at'], 'and when that build finished');
        }

        /*
         * §8.7.16: the endpoint reports what the published manifest recorded,
         * field for field. Each value is compared with the stored row rather
         * than only checked for presence, because a field that reported null,
         * or another component's value, would still be present.
         */
        $manifest = DB::table('project_version_manifests')
            ->where('id', $this->version->fresh()?->published_manifest_id)
            ->first(['revision', 'mounts_json', 'created_at']);

        $this->assertNotNull($manifest);
        $this->assertSame('en', $version['language']);
        $this->assertSame($manifest->revision, $version['manifest_revision']);
        $this->assertSame((string) $manifest->created_at, (string) $version['published_at']);

        /** @var array{mounts: list<array<string, mixed>>} $stored */
        $stored = json_decode((string) $manifest->mounts_json, true);
        $byKey = array_column($stored['mounts'], null, 'component_key');

        foreach ($version['components'] as $component) {
            $recorded = $byKey[$component['component']];

            $this->assertSame($recorded['is_primary'], $component['is_primary']);
            $this->assertSame($recorded['selector_kind'], $component['selector']);
            $this->assertSame($recorded['resolution'], $component['resolution']);
            $this->assertSame($recorded['resolved_ref'], $component['ref']);
            $this->assertNotNull($component['selector'], 'the fixture records a selector, so a dropped one would show');
            $this->assertNotNull($component['resolution'], 'and a resolution');
            $this->assertNotNull($component['ref'], 'and a ref');
        }

        $primaries = array_column($version['components'], 'is_primary', 'component');
        $this->assertTrue($primaries[$this->parts['handbook']->key], 'the handbook is the primary');
        $this->assertFalse($primaries[$this->parts['glossary']->key], 'and the glossary is not');
    }

    /**
     * 🛑 A version the reader may not read is absent, and with nothing left the
     * answer is the refusal the version's own pages give (RM-254).
     *
     * Listing a `members` version's components would disclose which
     * repositories feed a private manual to anyone who can reach the host
     * (§8.2.2). An empty list would disclose nothing, but it would tell a
     * reader who could sign in nothing either, so the endpoint answers as the
     * version root answers.
     */
    public function test_a_private_version_is_absent_from_the_composition(): void
    {
        $this->composeTwoComponents();

        $this->version->forceFill(['visibility' => AccessLevel::Members->value])->save();
        Cache::flush();

        $page = $this->getExactly("http://{$this->host}/en/v1/");
        $response = $this->getExactly("http://{$this->host}/_/composition");

        $this->assertNotSame(200, $page->getStatusCode(), 'the control: an anonymous reader may not read the version');
        $this->assertSame($page->getStatusCode(), $response->getStatusCode(), 'the composition answers as the version root does');

        foreach ($this->parts as $component) {
            $this->assertStringNotContainsString($component->key, (string) $response->getContent());
        }

        /*
         * 🛑 The version's existence is private, so its refusal is this
         * endpoint's own absence, as the page's is the built-in 404 (RM-260).
         * It names no rule and no decision: either would say that something
         * here was refused rather than not found. ExistenceOracleTest compares
         * the whole response with an unknown host's.
         */
        $response->assertJson(['error' => 'not_found'])->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
        $this->assertTrue($response->headers->hasCacheControlDirective('private'));
        $this->assertNull($response->headers->get(RejectNonCanonicalPath::RESOLVER_HEADER));
        $this->assertNull($response->headers->get(ReaderGate::DECISION_HEADER));
        $this->assertNull($response->headers->get('WWW-Authenticate'));
    }

    /**
     * 🛑 A host the edge does not serve has no composition, though its mounts
     * are still on record (§8.10.6).
     */
    public function test_a_suspended_host_has_no_composition(): void
    {
        $this->composeTwoComponents();

        // The control: the same host answers while it is served.
        $this->getExactly("http://{$this->host}/_/composition")->assertOk();

        DB::table('domains')->where('id', $this->domainId)->update(['state' => 'suspended']);
        Cache::flush();

        $absent = $this->getExactly("http://{$this->host}/_/composition")
            ->assertNotFound()
            ->assertJson(['error' => 'not_found'])
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        // §9.3.2: nothing under `/_/` but the theme files is publicly cacheable.
        $this->assertTrue($absent->headers->hasCacheControlDirective('no-store'));
        $this->assertTrue($absent->headers->hasCacheControlDirective('private'));
    }

    /**
     * §8.12.19: a binding in scope that is out of service answers 503 naming
     * it, as a page would, and lists nothing.
     */
    public function test_a_degraded_binding_answers_503_naming_it(): void
    {
        $this->composeTwoComponents();

        $binding = app(Bindings::class)->create(
            scopeType: 'project',
            scopeId: $this->project->id,
            type: 'ip_allowlist',
            name: 'Office network',
            config: ['ranges' => ['198.51.100.0/24']],
            organisationId: $this->organisation->id,
        );
        DB::table('auth_provider_bindings')->where('id', $binding)->update(['state' => BindingState::Degraded->value]);
        Cache::flush();

        $response = $this->getExactly("http://{$this->host}/_/composition");

        $response->assertStatus(503);
        $this->assertStringContainsString('Office network', (string) $response->getContent());
        $this->assertStringNotContainsString($this->parts['handbook']->key, (string) $response->getContent());
    }

    /**
     * Newest first, and only what the mount serves: an inactive version
     * answers no URL, and a version outside the mount's version scope is not
     * served through it (§10.5).
     */
    public function test_versions_are_newest_first_and_only_those_the_mount_serves(): void
    {
        $this->composeTwoComponents();

        $this->addVersion('v2');
        $this->addVersion('v3', ['active' => false]);

        $this->assertSame(['v2', 'v1'], $this->listedVersions());

        DB::table('domain_mounts')
            ->where('domain_id', $this->domainId)
            ->update(['version_scope' => json_encode(['v1'], JSON_THROW_ON_ERROR)]);
        Cache::flush();

        $this->assertSame(['v1'], $this->listedVersions());
    }

    /**
     * 🛑 §8.20.1: a preview version is never served on a documentation host,
     * so its composition is not listed there either. The versions come from
     * the routing snapshot, which leaves previews out; the query this
     * replaced did not.
     */
    public function test_a_preview_version_is_not_listed_on_a_documentation_host(): void
    {
        $this->composeTwoComponents();

        $this->addVersion('pr-41', ['kind' => 'preview']);

        $this->assertSame(['v1'], $this->listedVersions());
    }

    /**
     * A hundred versions at most, newest first, so the bound truncates the
     * archive and never the present.
     */
    public function test_at_most_a_hundred_versions_are_examined(): void
    {
        $this->composeTwoComponents();

        foreach (range(2, 101) as $number) {
            $this->addVersion('v'.$number);
        }

        $listed = $this->listedVersions();

        $this->assertCount(100, $listed);
        $this->assertNotContains('v1', $listed, 'the oldest version is the one the bound leaves out');
    }

    /**
     * 🛑 The bound is shared between the mounts, and the document says when
     * it left versions out. Spent mount by mount, 101 versions on the first
     * left the second out of the answer with nothing to say so, and an
     * auditor read "not served here" from an incomplete record (RM-807,
     * B21-11).
     */
    public function test_the_bound_is_shared_between_mounts_and_says_what_it_left_out(): void
    {
        $this->composeTwoComponents();

        foreach (range(2, 101) as $number) {
            $this->addVersion('v'.$number);
        }

        DB::table('domain_mounts')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'domain_id' => $this->domainId,
            'project_id' => $this->project->id,
            'path_prefix' => 'mirror',
            'mode' => 'serve',
            'mount_exposure' => 'inherit',
            'position' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        Cache::flush();

        $response = $this->getExactly("http://{$this->host}/_/composition");
        $response->assertOk();

        /** @var list<array{mount: string}> $versions */
        $versions = $response->json('versions');

        $this->assertSame(['' => 50, 'mirror' => 50], array_count_values(array_column($versions, 'mount')), '🛑 one mount crowded the other out');
        $this->assertTrue($response->json('truncated'), 'versions were left out and the document did not say so');
    }

    /**
     * 🛑 Every mount on the host, each entry naming its project and mount.
     *
     * The endpoint has no path, so it answers for every mount rather than for
     * whichever row the database returned first, which on a shared host was
     * one project chosen by nothing.
     */
    public function test_every_mount_on_the_host_is_described(): void
    {
        $this->composeTwoComponents();

        DB::table('domain_mounts')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'domain_id' => $this->domainId,
            'project_id' => $this->project->id,
            'path_prefix' => 'mirror',
            'mode' => 'serve',
            'mount_exposure' => 'inherit',
            'position' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        Cache::flush();

        $response = $this->getExactly("http://{$this->host}/_/composition");
        $response->assertOk();
        $this->assertFalse($response->json('truncated'), 'nothing was left out');

        /** @var list<array{project: string, mount: string, version: string}> $versions */
        $versions = $response->json('versions');

        $this->assertSame(
            [
                ['project' => $this->project->slug, 'mount' => '', 'version' => 'v1'],
                ['project' => $this->project->slug, 'mount' => 'mirror', 'version' => 'v1'],
            ],
            array_map(
                static fn (array $entry): array => [
                    'project' => $entry['project'],
                    'mount' => $entry['mount'],
                    'version' => $entry['version'],
                ],
                $versions,
            ),
        );
    }

    /**
     * 🛑 A manifest mount that cannot be decided is never listed: a path that
     * is not a string has no root to decide at. With nothing left to list, a
     * reader the default version admits is told so with an empty list.
     */
    public function test_a_mount_that_cannot_be_decided_is_not_listed(): void
    {
        $this->composeTwoComponents();

        $this->rewriteManifest(static fn (array $mounts): array => [
            'not a mount',
            ['mount_path' => 7, 'component_key' => 'stray-component'],
        ]);

        $response = $this->getExactly("http://{$this->host}/_/composition");

        $response->assertOk();
        $this->assertSame([], $response->json('versions'));
        $this->assertStringNotContainsString('stray-component', (string) $response->getContent());
    }

    /**
     * 🛑 Null-tolerant build times. A build that never finished, or that the
     * sweep removed, keeps its commit and loses only its time; an identifier
     * that is not a UUID names no build; and a manifest with no build
     * identifiers at all needs no build query.
     */
    public function test_a_component_whose_build_time_is_unknown_keeps_its_commit(): void
    {
        $this->composeTwoComponents();

        Build::withoutGlobalScopes()
            ->whereKey($this->latestBuildOf($this->parts['handbook'])->id)
            ->update(['finished_at' => null]);

        $this->rewriteManifest(static function (array $mounts): array {
            foreach ($mounts as $index => $mount) {
                if (is_array($mount) && $mount['mount_path'] === 'glossary') {
                    $mounts[$index]['build_id'] = 'not-a-build';
                }
            }

            return $mounts;
        });

        $components = $this->componentsByPath();

        $this->assertSame(Uuid::toText($this->latestBuildOf($this->parts['handbook'])->id), $components['']['build']);
        $this->assertNull($components['']['built_at']);
        $this->assertSame('not-a-build', $components['glossary']['build']);
        $this->assertNull($components['glossary']['built_at']);

        $this->rewriteManifest(static fn (array $mounts): array => array_map(
            static fn (mixed $mount): mixed => is_array($mount) ? [...$mount, 'build_id' => null] : $mount,
            $mounts,
        ));

        foreach ($this->componentsByPath() as $component) {
            $this->assertNull($component['build']);
            $this->assertNull($component['built_at']);
            $this->assertNotNull($component['commit'], 'the commit is the answer that matters');
        }
    }

    /**
     * With nothing to list and no default version to decide by, there is
     * nothing here: the endpoint's own 404, not a refusal.
     */
    public function test_nothing_to_list_and_no_default_version_is_not_found(): void
    {
        $this->composeTwoComponents();

        $this->version->forceFill(['visibility' => AccessLevel::Members->value])->save();
        $this->project->forceFill(['default_version_id' => null])->save();
        Cache::flush();

        $this->getExactly("http://{$this->host}/_/composition")
            ->assertNotFound()
            ->assertJson(['error' => 'not_found']);
    }

    /**
     * 🛑 §8.7.15: "on explicit audited override the system MUST
     * auto-generate redirect rows for every shadowed path".
     *
     * The handbook serves `guide/legacy.html`; a second component is then
     * mounted at `guide` with the override. The legacy page is unreachable
     * by construction — §8.7.12's longest-prefix match sends `/guide/...`
     * to the deeper mount — so without a redirect a reader's bookmark
     * becomes a 404, silently.
     */
    public function test_a_shadowed_path_redirects_instead_of_404ing(): void
    {
        $handbook = $this->makeComponent('handbook');
        $guide = $this->makeComponent('guide');

        $this->mounts->attach($this->version, $handbook, '', isPrimary: true);
        $this->buildFor($handbook, ['html/index.html', 'html/guide/legacy.html']);

        $this->mounts->attach(
            $this->version,
            $guide,
            'guide',
            isPrimary: false,
            shadowingOverride: true,
        );
        $this->buildFor($guide, ['html/index.html']);

        app(Publisher::class)->publishExistingBuild($this->version, $this->latestBuildOf($handbook));
        Cache::flush();

        $this->getExactly("http://{$this->host}/en/v1/guide/legacy.html")
            ->assertStatus(302)
            ->assertHeader('Location', '/en/v1/guide/')
            ->assertHeader(RejectNonCanonicalPath::RESOLVER_HEADER, 'composition.shadowed_path');

        // 🛑 And a path the deeper mount DOES serve is untouched: the
        // redirect map holds only paths that disappeared, so it can never
        // shadow a real page.
        $this->getExactly("http://{$this->host}/en/v1/guide/")->assertOk();
    }

    /**
     * 🛑 A `docup.version-manifest/1` manifest still serves.
     *
     * §8.1.11's stability promise applies to the stored document as much
     * as to the API: `/1` has no `component_key`, no `shadow_redirects` and
     * no `resolution`, and an installation that upgrades is serving
     * thousands of them. The readers have to treat every new key as
     * absent-means-nothing rather than absent-means-broken, and this is the
     * test that says so.
     */
    public function test_a_version_1_manifest_still_serves(): void
    {
        $this->composeTwoComponents();

        $manifestId = $this->version->refresh()->getRawOriginal('published_manifest_id');

        /** @var object{mounts_json: string} $row */
        $row = DB::table('project_version_manifests')->where('id', $manifestId)->first();

        /** @var array{mounts: list<array<string, mixed>>} $decoded */
        $decoded = json_decode($row->mounts_json, true, 16, JSON_THROW_ON_ERROR);

        // Rebuilt as exactly the `/1` shape: its five keys, and the schema
        // identifier that went with them. Rebuilt rather than pruned, so a
        // key added later cannot survive by being forgotten here and make
        // this test quietly stop testing the old document.
        $mounts = [];

        foreach ($decoded['mounts'] as $mount) {
            $mounts[] = [
                'mount_path' => $mount['mount_path'],
                'component_id' => $mount['component_id'],
                'build_id' => $mount['build_id'],
                'is_primary' => $mount['is_primary'],
                'min_access' => $mount['min_access'],
            ];
        }

        DB::table('project_version_manifests')
            ->where('id', $manifestId)
            ->update(['mounts_json' => json_encode(
                ['schema' => 'docup.version-manifest/1', 'mounts' => $mounts],
                JSON_THROW_ON_ERROR,
            )]);

        Cache::flush();

        $this->getExactly("http://{$this->host}/en/v1/")->assertOk();
        $this->getExactly("http://{$this->host}/en/v1/glossary/terms.html")->assertOk();

        // The endpoints that read the new keys degrade rather than break:
        // a composition with no `component_key` names no component, and a
        // 500 here would take the whole auditor's view down on upgrade.
        $this->getExactly("http://{$this->host}/_/composition")->assertOk();
    }

    /**
     * 🛑 §15.3: a manifest a newer release wrote is refused, and never read for
     * what is left of it. A renamed `min_access` would otherwise go unnoticed.
     *
     * The second half matters as much: the refusal is not cached, so running
     * the newer release again serves the pages at once.
     *
     * @param  string  $column  the manifest column the newer release changed
     * @param  string  $path  an address that reads it
     */
    #[DataProvider('columnsANewerReleaseMayChange')]
    public function test_a_manifest_from_a_newer_release_is_refused_and_the_refusal_is_not_kept(string $column, string $path): void
    {
        // As a visitor gets it: the debug page reads every class file there is.
        config(['app.debug' => false]);
        $this->composeTwoComponents(withInventory: true);

        $manifestId = $this->version->refresh()->getRawOriginal('published_manifest_id');
        $stored = DB::table('project_version_manifests')->where('id', $manifestId)->value($column);
        $this->assertIsString($stored);

        /** @var array<string, mixed> $newer */
        $newer = json_decode($stored, true, 64, JSON_THROW_ON_ERROR);
        $newer['schema'] = 'docup.written-later/9';
        DB::table('project_version_manifests')
            ->where('id', $manifestId)
            ->update([$column => json_encode($newer, JSON_THROW_ON_ERROR)]);
        Cache::flush();

        $path = str_replace('{glossary}', $this->parts['glossary']->key, $path);
        $refused = $this->getExactly("http://{$this->host}{$path}");
        $refused->assertStatus(500);
        $this->assertInstanceOf(UnreadableStoredFormat::class, $refused->exception);

        DB::table('project_version_manifests')->where('id', $manifestId)->update([$column => $stored]);

        $this->getExactly("http://{$this->host}{$path}")->assertOk();
    }

    /** @return iterable<string, array{string, string}> */
    public static function columnsANewerReleaseMayChange(): iterable
    {
        yield 'a page' => ['mounts_json', '/en/v1/glossary/terms.html'];
        yield 'the composition' => ['mounts_json', '/_/composition'];
        yield 'the cross-reference map' => ['xref_json', '/_/x/{glossary}/_xref.json'];
    }

    /**
     * A manifest entry that does not say it is the primary is not described
     * as one. Every schema the publisher has written records `is_primary`, so
     * this is an entry that lost it, and claiming primacy from its silence
     * would name a component nobody chose.
     */
    public function test_an_entry_that_does_not_say_it_is_primary_is_not_described_as_one(): void
    {
        $this->composeTwoComponents();

        $manifestId = $this->version->refresh()->getRawOriginal('published_manifest_id');

        /** @var object{mounts_json: string} $row */
        $row = DB::table('project_version_manifests')->where('id', $manifestId)->first();

        /** @var array{mounts: list<array<string, mixed>>} $decoded */
        $decoded = json_decode($row->mounts_json, true, 16, JSON_THROW_ON_ERROR);
        $decoded['mounts'] = array_map(
            static fn (array $mount): array => array_diff_key($mount, ['is_primary' => true]),
            $decoded['mounts'],
        );

        DB::table('project_version_manifests')
            ->where('id', $manifestId)
            ->update(['mounts_json' => json_encode($decoded, JSON_THROW_ON_ERROR)]);
        Cache::flush();

        $response = $this->getExactly("http://{$this->host}/_/composition");
        $response->assertOk();

        /** @var list<array{is_primary: bool}> $components */
        $components = $response->json('versions.0.components');

        $this->assertCount(2, $components);

        foreach ($components as $component) {
            $this->assertFalse($component['is_primary']);
        }
    }

    /**
     * 🛑 A version whose existence is public is refused by name, not answered
     * as absent. The project and the version are public, but the mount admits
     * members only. A signed-in reader who is not a member is refused with
     * the project's 404, and the answer names the decision. That discloses
     * nothing the public listing does not, and tells an operator why.
     */
    public function test_a_refused_version_whose_existence_is_public_names_the_decision(): void
    {
        $this->composeTwoComponents();

        DB::table('domain_mounts')
            ->where('domain_id', $this->domainId)
            ->update(['mount_exposure' => AccessLevel::Members->value]);
        Cache::flush();

        $this->assertSame(
            401,
            $this->getExactly("http://{$this->host}/_/composition")->getStatusCode(),
            'the control: an anonymous reader is asked to sign in',
        );

        $project = Project::query()->findOrFail($this->project->id);
        $stranger = User::query()->create([
            'name' => 'Stranger',
            'email' => 'stranger-'.bin2hex(random_bytes(5)).'@example.com',
            'password' => 'x',
        ]);
        $established = app(ReaderSessions::class)->establish(
            project: $project,
            domainId: $this->domainId,
            subject: $stranger,
            combinedEpoch: Grant::combinedEpoch(
                (int) $project->authz_epoch,
                (int) $project->identity_epoch,
                (int) $project->permission_epoch,
            ),
        );

        $response = $this->getExactly(
            "http://{$this->host}/_/composition",
            [ReaderCookies::SESSION => (string) $established['handle']],
        );

        $this->assertSame(404, $response->getStatusCode());
        $this->assertStringStartsWith(
            'access.',
            (string) $response->headers->get(RejectNonCanonicalPath::RESOLVER_HEADER),
        );
        $this->assertNotNull($response->headers->get(ReaderGate::DECISION_HEADER));
        $this->assertStringNotContainsString('not_found', (string) $response->getContent());
    }

    // ---------------------------------------------------------------- helpers

    /**
     * §8.11.5's chain on a composed version: the matched mount's own
     * `404.html` first, then the primary's. An optional mount whose component
     * has no build yet serves nothing, so a request under it is answered with the
     * primary's page once the unforced redirects have had their chance, and
     * under a reason that names the component rather than a file.
     */
    public function test_the_not_found_page_is_the_matched_mounts_then_the_primarys(): void
    {
        $this->parts['handbook'] = $this->makeComponent('handbook');
        $this->parts['glossary'] = $this->makeComponent('glossary');
        $this->parts['pending'] = $this->makeComponent('pending');
        $this->mounts->attach($this->version, $this->parts['handbook'], '', isPrimary: true);
        $this->mounts->attach($this->version, $this->parts['glossary'], 'glossary', isPrimary: false);
        $this->mounts->attach($this->version, $this->parts['pending'], 'pending', isPrimary: false, isRequired: false);
        $handbook = $this->buildFor($this->parts['handbook'], ['html/index.html', ArtifactIngestor::NOTFOUND_PAGE]);
        $glossary = $this->buildFor($this->parts['glossary'], ['html/index.html', ArtifactIngestor::NOTFOUND_PAGE]);
        app(Publisher::class)->publishExistingBuild($this->version, $handbook);
        Cache::flush();

        foreach ([
            '/en/v1/missing.html' => [$handbook, 'file.no_match:'.RejectionReason::FileNotFound->value],
            '/en/v1/glossary/missing.html' => [$glossary, 'file.no_match:'.RejectionReason::FileNotFound->value],
            '/en/v1/pending/page.html' => [$handbook, 'component.no_match:'.RejectionReason::MountNotFound->value],
        ] as $path => [$build, $rule]) {
            $response = $this->getExactly("http://{$this->host}{$path}");

            $response->assertNotFound()->assertHeader(RejectNonCanonicalPath::RESOLVER_HEADER, $rule);
            $this->assertStringEndsWith(
                Uuid::toText($build->id).'/'.ArtifactIngestor::NOTFOUND_PAGE,
                (string) $response->headers->get('X-Accel-Redirect'),
                $path,
            );
        }
    }

    /** A handbook at the root and a glossary at `glossary`. */
    private function composeTwoComponents(bool $withInventory = false): void
    {
        $this->parts['handbook'] = $this->makeComponent('handbook');
        $this->parts['glossary'] = $this->makeComponent('glossary');

        $this->mounts->attach($this->version, $this->parts['handbook'], '', isPrimary: true);
        $this->mounts->attach($this->version, $this->parts['glossary'], 'glossary', isPrimary: false);

        $this->buildFor($this->parts['handbook'], ['html/index.html']);
        $this->buildFor(
            $this->parts['glossary'],
            $withInventory
                ? ['html/index.html', 'html/terms.html', 'html/objects.inv']
                : ['html/index.html', 'html/terms.html'],
        );

        app(Publisher::class)->publishExistingBuild(
            $this->version,
            $this->latestBuildOf($this->parts['handbook']),
        );

        Cache::flush();
    }

    private function makeComponent(string $key): Component
    {
        return $this->components->register(
            organisationId: $this->organisation->id,
            key: $key.'-'.bin2hex(random_bytes(3)),
            name: ucfirst($key),
            minAccess: AccessLevel::Public,
        );
    }

    /**
     * A real ingested build, on a throwaway version of its own.
     *
     * @param  list<string>  $paths
     */
    private function buildFor(Component $component, array $paths): Build
    {
        $project = Project::query()->create([
            'slug' => 'staging-'.bin2hex(random_bytes(4)),
            'name' => 'Staging',
            'visibility' => 'public',
        ]);

        $staging = new ProjectVersion;
        $staging->forceFill([
            'organisation_id' => $this->organisation->id,
            'project_id' => $project->id,
            'slug' => 'latest',
            'kind' => 'channel',
            'language' => 'en',
            'visibility' => 'public',
        ])->save();

        $project->forceFill(['default_version_id' => $staging->id])->save();

        $this->mounts->attach($staging, $component, '', isPrimary: true);

        $writer = new ArchiveWriter;

        foreach ($paths as $path) {
            $writer->add($path, "<!doctype html><html><head></head><body>{$path}</body></html>\n");
        }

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

        $build->forceFill(['commit_sha' => str_repeat('a', 40)])->save();

        DB::table('build_sources')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'build_id' => $build->id,
            'repository_id' => $this->repositoryId(),
            'component_source_id' => null,
            'ref' => 'main',
            'commit_sha' => str_repeat('a', 40),
            'source_path' => 'docs',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $build;
    }

    /** @return string raw 16 bytes */
    private function repositoryId(): string
    {
        $existing = DB::table('repositories')
            ->where('organisation_id', $this->organisation->id)
            ->value('id');

        if (is_string($existing)) {
            return $existing;
        }

        $id = Uuid::v7();

        DB::table('repositories')->insert([
            'id' => $id,
            'organisation_id' => $this->organisation->id,
            'provider' => 'github',
            'provider_host' => 'github.com',
            'clone_url' => 'https://github.com/docup/x.git',
            'normalised_url' => 'https://github.com/docup/x',
            'default_branch' => 'main',
            'provider_repo_id' => (string) random_int(1000, PHP_INT_MAX),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $id;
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

    /**
     * Another published version of the project, serving the first version's
     * manifest, which is all the composition endpoint reads of it.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function addVersion(string $slug, array $attributes = []): void
    {
        DB::table('project_versions')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'project_id' => $this->project->id,
            'slug' => $slug,
            'language' => 'en',
            'visibility' => 'public',
            'published' => true,
            'published_manifest_id' => $this->version->refresh()->getRawOriginal('published_manifest_id'),
            'created_at' => now(),
            'updated_at' => now(),
            ...$attributes,
        ]);

        Cache::flush();
    }

    /**
     * §9.3.2's private set: no-store, and `Vary: Cookie` and the CDN's own
     * directive behind it.
     *
     * @param  TestResponse<Response>  $response
     */
    private function assertPrivateEverywhere(TestResponse $response): void
    {
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
        $this->assertSame('private, no-store', $response->headers->get('CDN-Cache-Control'));
        $this->assertStringContainsString('Cookie', (string) $response->headers->get('Vary'));
    }

    /**
     * The version slugs `/_/composition` lists, in its order.
     *
     * @return list<string>
     */
    private function listedVersions(): array
    {
        $response = $this->getExactly("http://{$this->host}/_/composition");
        $response->assertOk();

        /** @var list<array{version: string}> $versions */
        $versions = $response->json('versions');

        return array_map(static fn (array $entry): string => $entry['version'], $versions);
    }

    /**
     * The one listed version's components, by mount path.
     *
     * @return array<string, array<string, mixed>>
     */
    private function componentsByPath(): array
    {
        $response = $this->getExactly("http://{$this->host}/_/composition");
        $response->assertOk();

        /** @var list<array{components: list<array{mount_path: string}&array<string, mixed>>}> $versions */
        $versions = $response->json('versions');
        $this->assertCount(1, $versions);

        $components = [];

        foreach ($versions[0]['components'] as $component) {
            $components[$component['mount_path']] = $component;
        }

        return $components;
    }

    /**
     * Rewrite the published manifest's mounts, as a restore or an older writer
     * would leave them.
     *
     * @param  \Closure(list<mixed>): list<mixed>  $rewrite
     */
    private function rewriteManifest(\Closure $rewrite): void
    {
        $manifestId = $this->version->refresh()->getRawOriginal('published_manifest_id');

        /** @var object{mounts_json: string} $row */
        $row = DB::table('project_version_manifests')->where('id', $manifestId)->first();

        /** @var array{mounts: list<mixed>} $decoded */
        $decoded = json_decode($row->mounts_json, true, 16, JSON_THROW_ON_ERROR);
        $decoded['mounts'] = $rewrite($decoded['mounts']);

        DB::table('project_version_manifests')
            ->where('id', $manifestId)
            ->update(['mounts_json' => json_encode($decoded, JSON_THROW_ON_ERROR)]);

        Cache::flush();
    }

    /**
     * @param  array<string, string>  $cookies
     * @return TestResponse<Response>
     */
    private function getExactly(string $url, array $cookies = []): TestResponse
    {
        /** @var TestResponse<Response> */
        return TestResponse::fromBaseResponse($this->app->handle(Request::create($url, 'GET', [], $cookies)));
    }

    private function docsApex(): string
    {
        $apex = config('docup.origins.docs');

        return is_string($apex) && $apex !== '' ? $apex : 'docup-docs.test';
    }

    private function giveTheProjectADefaultSubdomain(): void
    {
        $domainId = Uuid::v7();
        $this->domainId = $domainId;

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
