<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Serving;

use App\Access\ReaderPolicies;
use App\Artifacts\Publisher;
use App\Auth\OrganisationContext;
use App\Auth\Providers\Bindings;
use App\Auth\Providers\BindingState;
use App\Auth\Role;
use App\Http\Middleware\RejectNonCanonicalPath;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Models\User;
use App\Readers\Grants\Grant;
use App\Readers\ReaderCookies;
use App\Readers\ReaderSessions;
use App\Redirects\RedirectKind;
use App\Redirects\Redirects;
use App\Serving\ArtifactHandoff;
use App\Serving\NotFoundChain;
use App\Serving\ReaderPages;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\AbuseCorpus;
use Tests\Support\ArchiveWriter;
use Tests\TestCase;

/**
 * 🛑 Phase 04's first exit criterion, end to end.
 *
 * "A browser loads the P03 tree at `demo.docs.<apex>/en/latest/` with working
 * assets and anchors."
 *
 * So this publishes a real tree through the real ingestor and then requests
 * it over HTTP on a real documentation host — the whole path, with the resolver,
 * the manifests and the handoff all in it. Nothing is faked except the artifact
 * disk.
 *
 * 🛑 What it does **not** prove is that bytes arrive: the handoff hands the edge
 * a header, and there is no edge in a test process. That is what the nginx CI
 * matrix leg and the 500 MB download criterion are for, and both are recorded as
 * owed. What this file proves is everything up to the header — which is all of
 * the authorisation, and therefore all of the part that can leak.
 */
final class DocumentServingTest extends TestCase
{
    use DatabaseTransactions;

    private OrganisationContext $context;

    private Organisation $organisation;

    private Project $project;

    private ProjectVersion $version;

    private string $host;

    private string $domainId;

    private string $fixtures;

    /**
     * A GET that preserves the path exactly, trailing slash included.
     *
     * 🛑 `$this->get()` cannot express one. Laravel's
     * `MakesHttpRequests::prepareUrlForRequest()` calls `trim($uri, '/')`, so
     * `/en/latest/` arrives as `/en/latest` — and §8.9.7 makes those two
     * different requests: the first serves `index.html`, the second 302s to the
     * first. A test using `get()` would have asserted the redirect and called
     * it the document.
     *
     * So the request is built and dispatched through the HTTP kernel directly.
     * That is a faithful dispatch — the same kernel, the same middleware, the
     * same routes — and the only thing skipped is the helper that was mangling
     * the input.
     *
     * @param  array<string, string>  $headers
     * @param  array<string, string>  $cookies
     * @return TestResponse<Response>
     */
    private function getExactly(string $url, array $headers = [], array $cookies = []): TestResponse
    {
        $request = Request::create($url, 'GET', cookies: $cookies);

        foreach ($headers as $name => $value) {
            $request->headers->set($name, $value);
        }

        return TestResponse::fromBaseResponse($this->app->handle($request));
    }

    /**
     * The configured documentation apex, read rather than hardcoded.
     *
     * 🛑 Hardcoding it cost a debugging session. phpunit.xml declares
     * `DOCUP_DOCS_APEX=docup-docs.test`, but PHPUnit 13 removed `<env
     * force="true">` and Laravel's Dotenv loader is immutable — so the value
     * already in the container's environment from `.env` wins, and the apex in
     * a test run is whatever the container has. The routes are registered from
     * config, so a test that assumes a different apex builds hosts that match
     * no route and falls through to the dashboard's own `/`.
     *
     * tests/bootstrap.php pins APP_ENV and the database for the same reason.
     */
    private function docsApex(): string
    {
        $apex = config('docup.origins.docs');

        return is_string($apex) && $apex !== '' ? $apex : 'docup-docs.test';
    }

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('artifacts');

        // The manifests are immutable and cached forever (§10.4, §8.8.1), so a
        // test publishing a second tree would otherwise read the first's.
        Cache::flush();

        $this->fixtures = sys_get_temp_dir().'/docup-serving-'.getmypid();

        if (! is_dir($this->fixtures)) {
            mkdir($this->fixtures, 0o755, true);
        }

        $this->context = app(OrganisationContext::class);
        $this->context->spanAllOrganisations();

        $slug = 'demo-'.bin2hex(random_bytes(3));
        $this->host = $slug.'.'.$this->docsApex();

        $this->organisation = Organisation::query()->create([
            'name' => 'Serving Co',
            'slug' => 'serving-'.bin2hex(random_bytes(4)),
        ]);

        $this->context->for($this->organisation->id);

        $this->project = Project::query()->create([
            'slug' => $slug,
            'name' => 'Demo',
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

        // §8.6.14: the default version is an explicit stored pointer.
        $this->project->forceFill(['default_version_id' => $this->version->id])->save();

        $this->giveTheProjectADefaultSubdomain($slug);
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

    public function test_a_published_tree_serves_at_its_default_subdomain(): void
    {
        $this->publish();

        // §8.9.7: the empty path redirects to the default version.
        $this->getExactly("http://{$this->host}/")
            ->assertStatus(302)
            ->assertHeader('Location', '/en/latest/')
            ->assertHeader(RejectNonCanonicalPath::RESOLVER_HEADER, 'version.default_redirect');

        // The version root resolves index.html.
        $root = $this->getExactly("http://{$this->host}/en/latest/");

        $root->assertOk();

        $accel = (string) $root->headers->get('X-Accel-Redirect');

        $this->assertStringStartsWith(ArtifactHandoff::INTERNAL_PREFIX.'/builds/', $accel);
        $this->assertStringEndsWith('/html/index.html', $accel);

        // 🛑 The application sent a header, not a body. §8.9.8: documentation
        // bytes must not be read by application code.
        $this->assertSame('', $root->getContent() === false ? '' : $root->getContent());
    }

    public function test_an_asset_beside_the_document_serves_too(): void
    {
        $this->publish();

        $response = $this->getExactly("http://{$this->host}/en/latest/assets/site.css");

        $response->assertOk();

        $this->assertStringEndsWith('/html/assets/site.css', (string) $response->headers->get('X-Accel-Redirect'));
        $this->assertSame('text/css; charset=utf-8', $response->headers->get('Content-Type'));
        $this->assertSame('inline', $response->headers->get('Content-Disposition'));
    }

    /** §8.9.11: `nosniff` always, and `attachment` for anything unknown. */
    public function test_an_unknown_type_is_served_as_an_attachment(): void
    {
        $this->publish(extra: ['html/data.bin' => 'opaque']);

        $response = $this->getExactly("http://{$this->host}/en/latest/data.bin");

        $response->assertOk();
        $this->assertSame('application/octet-stream', $response->headers->get('Content-Type'));
        $this->assertSame('attachment', $response->headers->get('Content-Disposition'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
    }

    /**
     * 🛑 §8.9.13: "The system MUST serve pre-compressed sidecars where present
     * … with correct `Vary: Accept-Encoding`."
     *
     * The sidecar is published through the real §8.15.10 path, so it has been
     * decompressed, injected and recompressed at ingest — which is what keeps
     * it a valid gzip of a document that carries chrome.
     */
    public function test_a_gzip_sidecar_is_served_to_a_client_that_accepts_it(): void
    {
        $this->publish(extra: [
            'html/index.html.gz' => (string) gzencode('<html><head></head><body>demo</body></html>', 9),
        ]);

        $response = $this->getExactly("http://{$this->host}/en/latest/", ['Accept-Encoding' => 'gzip']);

        $response->assertOk();

        $this->assertStringEndsWith('/html/index.html.gz', (string) $response->headers->get('X-Accel-Redirect'));
        $this->assertSame('gzip', $response->headers->get('Content-Encoding'));

        // The type describes the DOCUMENT, not the container it arrived in.
        $this->assertSame('text/html; charset=utf-8', $response->headers->get('Content-Type'));

        // §8.9.13's Vary, without which a shared cache could hand these bytes
        // to a client that never asked for gzip.
        $this->assertStringContainsString('Accept-Encoding', (string) $response->headers->get('Vary'));
    }

    public function test_the_plain_document_is_served_when_gzip_is_refused(): void
    {
        $this->publish(extra: [
            'html/index.html.gz' => (string) gzencode('<html><head></head><body>demo</body></html>', 9),
        ]);

        $response = $this->getExactly("http://{$this->host}/en/latest/", ['Accept-Encoding' => 'gzip;q=0']);

        $response->assertOk();

        $this->assertStringEndsWith('/html/index.html', (string) $response->headers->get('X-Accel-Redirect'));
        $this->assertFalse($response->headers->has('Content-Encoding'));
    }

    /**
     * 🛑 And the sidecar has its own validator, because §8.9.12 derives the
     * ETag from the digest of what is served.
     *
     * A shared validator would let a cache answer a client that never asked for
     * gzip — `Vary` being right and the ETag being wrong, and the ETag is the
     * one caches trust.
     */
    public function test_a_sidecar_carries_a_different_etag_from_its_document(): void
    {
        $this->publish(extra: [
            'html/index.html.gz' => (string) gzencode('<html><head></head><body>demo</body></html>', 9),
        ]);

        $plain = $this->getExactly("http://{$this->host}/en/latest/", ['Accept-Encoding' => 'identity']);
        $gzip = $this->getExactly("http://{$this->host}/en/latest/", ['Accept-Encoding' => 'gzip']);

        $this->assertNotSame(
            (string) $plain->headers->get('ETag'),
            (string) $gzip->headers->get('ETag'),
        );
    }

    /**
     * 🛑 A sidecar is never a URL of its own (§8.9.13, §8.9.6).
     *
     * Serving it directly would give one document two URLs — the cache-key
     * surface §8.9.6 spends its strictness collapsing.
     */
    public function test_a_sidecar_cannot_be_requested_directly(): void
    {
        $this->publish(extra: [
            'html/guide.html.gz' => (string) gzencode('<html><head></head><body>g</body></html>', 9),
        ]);

        $this->getExactly("http://{$this->host}/en/latest/guide.html.gz")->assertNotFound();
    }

    // ----------------------------------------------------------------- caching

    /**
     * 🛑 §9.3.2's three-way check, through the real path: a public project with
     * a public version is publicly cacheable, with §9.3.3's tags.
     */
    public function test_a_public_document_is_publicly_cacheable_with_tags(): void
    {
        $this->publish();

        $response = $this->getExactly("http://{$this->host}/en/latest/");

        // Asserted as directives present, not as a prefix: Symfony canonicalises
        // `Cache-Control` into alphabetical order (`max-age=60, public`), which
        // is semantically identical and not ours to dictate.
        foreach (['Cache-Control', 'CDN-Cache-Control'] as $axis) {
            $value = (string) $response->headers->get($axis);

            $this->assertStringContainsString('public', $value, $axis);
            $this->assertStringContainsString('max-age=', $value, $axis);
            $this->assertStringNotContainsString('no-store', $value, $axis);
        }

        $tag = (string) $response->headers->get('Cache-Tag');

        foreach (['m-', 'p-', 'v-', 'b-'] as $scope) {
            $this->assertStringContainsString($scope, $tag, "§9.3.3 requires a [{$scope}] scope");
        }
    }

    /**
     * 🛑 And the kill switch: a project set to anything but public makes the
     * response private on **both** axes, with no cache tag (§8.2.10, §9.3.2).
     */
    public function test_a_non_public_project_is_private_on_both_axes(): void
    {
        $this->publish();

        $this->context->for($this->organisation->id);
        $this->project->forceFill(['visibility' => 'members'])->save();
        $this->context->forget();

        $response = $this->getExactly("http://{$this->host}/en/latest/");

        foreach (['Cache-Control', 'CDN-Cache-Control'] as $axis) {
            $value = (string) $response->headers->get($axis);

            $this->assertStringContainsString('private', $value, $axis);
            $this->assertStringContainsString('no-store', $value, $axis);
        }

        $this->assertFalse($response->headers->has('Cache-Tag'));
        $this->assertStringContainsString('Cookie', (string) $response->headers->get('Vary'));
    }

    /** 🛑 §8.9.9: "304 MUST be answerable from the manifest digest before any handoff." */
    public function test_a_matching_etag_answers_304_without_a_handoff(): void
    {
        $this->publish();

        $first = $this->getExactly("http://{$this->host}/en/latest/");
        $etag = (string) $first->headers->get('ETag');

        $this->assertMatchesRegularExpression('/^"[0-9a-f]{64}"$/', $etag, 'the ETag is the manifest sha256');

        $second = $this->getExactly("http://{$this->host}/en/latest/", ['If-None-Match' => $etag]);

        $second->assertStatus(304);

        /*
         * RFC 9110 §15.4.5: a 304 carries the validator a 200 would have sent,
         * which is how the client knows which copy it may keep. And it names
         * its rule, as every answer on this path does.
         */
        $second->assertHeader('ETag', $etag);
        $second->assertHeader(RejectNonCanonicalPath::RESOLVER_HEADER, 'file.not_modified');

        // 🛑 No handoff header: the edge was never asked to open the file.
        $this->assertFalse(
            $second->headers->has('X-Accel-Redirect'),
            'a 304 must be answered before the handoff, not after it',
        );

        /*
         * 🛑 And the 304 carries the 200's directives (RM-263). A 304 updates
         * the headers a cache stored with the 200 (RFC 9111 §4.3.4), so one
         * that dropped them would leave the cache with nothing from this
         * answer to go on.
         */
        foreach (['Cache-Control', 'CDN-Cache-Control', 'Vary'] as $name) {
            $this->assertSame($first->headers->get($name), $second->headers->get($name), $name);
        }
    }

    /**
     * 🛑 A private document's 304 is as private as its 200 (§8.9.9, §9.3.2;
     * RM-263).
     *
     * §8.9.9 makes the 304 the common answer to a repeat reader, and a 304
     * updates the headers a cache stored. A 304 that lost `private`,
     * `no-store` or `Vary: Cookie` is a private document a shared cache may
     * start keeping. The member is served first, so the 304 is a revalidation
     * the reader is entitled to, not a refusal.
     */
    public function test_a_private_documents_304_is_private_on_both_axes(): void
    {
        $this->publish();

        $this->context->for($this->organisation->id);
        $this->project->forceFill(['visibility' => 'members'])->save();
        $this->context->forget();

        $cookies = $this->asMember();

        $first = $this->getExactly("http://{$this->host}/en/latest/", [], $cookies);

        $first->assertOk();

        $second = $this->getExactly(
            "http://{$this->host}/en/latest/",
            ['If-None-Match' => (string) $first->headers->get('ETag')],
            $cookies,
        );

        $second->assertStatus(304);

        foreach (['Cache-Control', 'CDN-Cache-Control'] as $axis) {
            $value = (string) $second->headers->get($axis);

            $this->assertStringContainsString('private', $value, $axis);
            $this->assertStringContainsString('no-store', $value, $axis);
            $this->assertStringNotContainsString('public', $value, $axis);
        }

        $this->assertStringContainsString('Cookie', (string) $second->headers->get('Vary'));
        $this->assertFalse($second->headers->has('Cache-Tag'), 'a private 304 names no tag a purge would reach');
    }

    /**
     * A reader session for an organisation member, as the sign-in flow would
     * establish it on this project's default subdomain.
     *
     * @return array<string, string>
     */
    private function asMember(): array
    {
        $this->context->for($this->organisation->id);

        $project = Project::query()->findOrFail($this->project->id);
        $user = User::query()->create([
            'name' => 'Member',
            'email' => 'm-'.bin2hex(random_bytes(5)).'@example.com',
            'password' => 'x',
        ]);

        DB::table('role_assignments')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'subject_type' => 'user',
            'subject_id' => $user->id,
            'scope_type' => 'organisation',
            'scope_id' => $this->organisation->id,
            'role' => Role::OrgMember->value,
            'source' => 'manual',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $established = app(ReaderSessions::class)->establish(
            project: $project,
            domainId: $this->domainId,
            subject: $user,
            combinedEpoch: Grant::combinedEpoch(
                (int) $project->authz_epoch,
                (int) $project->identity_epoch,
                (int) $project->permission_epoch,
            ),
        );

        $this->context->forget();

        return [ReaderCookies::SESSION => (string) $established['handle']];
    }

    public function test_a_wildcard_if_none_match_answers_304(): void
    {
        $this->publish();

        $this->getExactly("http://{$this->host}/en/latest/", ['If-None-Match' => '*'])
            ->assertStatus(304);
    }

    public function test_a_stale_etag_serves_the_document(): void
    {
        $this->publish();

        $this->getExactly("http://{$this->host}/en/latest/", ['If-None-Match' => '"'.str_repeat('0', 64).'"'])
            ->assertOk();
    }

    // ------------------------------------------------------------- the refusals

    /** 🛑 §8.9.6, through the real middleware, before anything else. */
    public function test_a_non_canonical_path_is_400_at_the_edge(): void
    {
        $this->publish();

        foreach ([
            '/en/latest/../../../etc/passwd',
            '/en//latest/',
            '/en/latest/guide.html/x.css',
            '/en/latest/%2e%2e/x.html',
        ] as $path) {
            $response = $this->getExactly("http://{$this->host}{$path}");

            $response->assertStatus(400);

            $this->assertStringStartsWith(
                'path.',
                (string) $response->headers->get(RejectNonCanonicalPath::RESOLVER_HEADER),
                "for [{$path}]",
            );

            // 🛑 The rejection is never cached. A cached 400 keyed on a
            // non-canonical path would be a cache entry whose key the attacker
            // chose — the thing being defended against, arriving by the defence.
            $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        }
    }

    /** 🛑 §8.9.3: an unknown host is a hard 404 and never a default project. */
    public function test_an_unknown_host_is_a_hard_404(): void
    {
        // §9.4's `host-003`: a hard 404, and 🛑 never a fall-through to a
        // default project - which is the half that would be a cross-tenant
        // disclosure rather than a wrong page.
        $this->assertSame('8.9.3', AbuseCorpus::defends('host-003'));

        $this->publish();

        $log = Log::spy();

        $response = $this->getExactly('http://nobody.'.$this->docsApex().'/en/latest/');

        $response->assertNotFound();

        /*
         * 🛑 S2-08: and the caller is not told which rule refused. An unknown
         * host is answered by the same concealed 404 as a private project's
         * host (`ExistenceOracleTest` compares the two whole), so the
         * resolver's `host.` reason is in the server log rather than in the
         * response. Phase 04's "names the matched rule" is asserted there.
         */
        $response->assertHeader(RejectNonCanonicalPath::RESOLVER_HEADER, NotFoundChain::HEADER_RULE);
        $this->assertConcealedAs($log, 'host.');
    }

    public function test_a_missing_file_is_404_from_the_manifest(): void
    {
        $this->publish();

        $response = $this->getExactly("http://{$this->host}/en/latest/nothing-here.html")
            ->assertNotFound()
            ->assertHeader(
                RejectNonCanonicalPath::RESOLVER_HEADER,
                'file.no_match:file.not_found',
            )
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Content-Type', 'text/html; charset=utf-8');

        /*
         * 🛑 §8.11.8's edge-cacheable 404, through the controller. The rule
         * itself is `CachePolicy`'s and `NotFoundTest` proves it there; this
         * proves the controller hands it the project's and the version's own
         * visibility, both public here, so the page missing from them is the
         * one absence the edge may keep. Symfony re-renders `Cache-Control`,
         * so the directives are asked for by name.
         */
        $this->assertTrue($response->headers->hasCacheControlDirective('public'));
        $this->assertFalse($response->headers->hasCacheControlDirective('no-store'));
        $this->assertStringStartsWith('public', (string) $response->headers->get('CDN-Cache-Control'));
    }

    /**
     * 🛑 §8.10.2: "Only the canonical mount is indexable". A page served
     * through it carries no `noindex`, and the same page through a serving
     * alias does. A canonical page wrongly marked `noindex` takes the project
     * out of every search engine without an error anywhere.
     */
    public function test_only_the_canonical_mount_serves_an_indexable_page(): void
    {
        $this->publish();

        $mirror = $this->sharedHost();
        $this->mountAlsoAt($mirror, 'mirror');

        $canonical = $this->getExactly("http://{$this->host}/en/latest/guide.html");
        $alias = $this->getExactly("http://{$mirror}/mirror/en/latest/guide.html");

        $canonical->assertOk()->assertHeader(RejectNonCanonicalPath::RESOLVER_HEADER, 'version.matched');
        $alias->assertOk();

        $this->assertFalse($canonical->headers->has('X-Robots-Tag'), 'the canonical mount is the indexable one');
        $this->assertSame('noindex', $alias->headers->get('X-Robots-Tag'));

        /*
         * 🛑 §8.11.9: "For N domains serving identical content, canonical MUST
         * always point at the project's canonical mount." From the alias as
         * from the canonical mount itself, and the whole URL, because a link
         * that names the right relation and the wrong address is the failure
         * this requirement exists to prevent.
         */
        $link = '<https://'.$this->host.'/en/latest/guide.html>; rel="canonical"';

        $this->assertStringContainsString($link, (string) $alias->headers->get('Link'));
        $this->assertStringContainsString($link, (string) $canonical->headers->get('Link'));
    }

    public function test_an_unknown_version_is_404(): void
    {
        $this->publish();

        $this->getExactly("http://{$this->host}/en/v99/")->assertNotFound();
    }

    /**
     * §7.3: `/_/` is reserved and unmountable.
     *
     * 🛑 The path is one with **no route**. A reserved path can gain one:
     * `/_/addons` was reserved and unrouted, and is §8.15.2's addons payload
     * now, so an assertion on it starts failing for the right reason and
     * reads like the wrong one.
     *
     * The subject is the **resolver**, not any particular path: §7.3 makes the
     * first segment reserved so that no project can mount a path which shadows
     * an endpoint, and what proves it is that a reserved path the router does
     * not claim is refused by the resolver rather than treated as a version
     * slug. A path nothing will ever route says that more durably than one a
     * later phase is going to claim.
     */
    public function test_the_reserved_namespace_does_not_resolve_as_documentation(): void
    {
        $this->publish();

        $log = Log::spy();

        $this->getExactly("http://{$this->host}/_/nothing-routes-here")
            ->assertNotFound()
            ->assertHeader(RejectNonCanonicalPath::RESOLVER_HEADER, NotFoundChain::HEADER_RULE);

        // S2-08: `path.reserved` only ever answered on a host that exists, so
        // the rule is named in the server log and not to the caller.
        $this->assertConcealedAs($log, 'path.reserved:path.reserved_segment');
    }

    /**
     * 🛑 §8.10.6: an unverified custom host serves nothing.
     *
     * Asserted by flipping this project's own domain to a custom, unverified
     * one — the state a reader would hit between adding a domain and proving
     * control of it (§8.10.4).
     */
    public function test_an_unverified_custom_host_serves_nothing(): void
    {
        $this->publish();

        DB::table('domains')
            ->where('host', $this->host)
            ->update(['kind' => 'custom', 'state' => 'pending', 'verified_at' => null]);

        $log = Log::spy();

        $this->getExactly("http://{$this->host}/en/latest/")
            ->assertNotFound()
            ->assertHeader(RejectNonCanonicalPath::RESOLVER_HEADER, NotFoundChain::HEADER_RULE);

        // S2-08: an unverified host is concealed like an unknown one.
        $this->assertConcealedAs($log, 'host.not_servable:host.not_servable');
    }

    // ------------------------------------------------- the less-travelled answers

    /**
     * §8.9.9 in the forms a cache sends: a weak validator, a list, and the
     * wildcard with the space an intermediary may leave around a value.
     * If-None-Match compares weakly (RFC 9110 §13.1.2), so `W/` matches the
     * strong ETag it was derived from.
     */
    public function test_a_weak_listed_or_spaced_validator_answers_304(): void
    {
        $this->publish();
        $etag = (string) $this->getExactly("http://{$this->host}/en/latest/")->headers->get('ETag');

        foreach (['W/'.$etag, '"'.str_repeat('0', 64).'", W/'.$etag, ' * '] as $validator) {
            $this->getExactly("http://{$this->host}/en/latest/", ['If-None-Match' => $validator])
                ->assertStatus(304);
        }
    }

    /**
     * §8.9.7: a directory named without its slash is sent to the slash form,
     * keeping every prefix the request carried, on whichever host it came to.
     */
    public function test_a_directory_is_redirected_to_its_slash_form(): void
    {
        $shared = $this->sharedHost();
        $this->mountAlsoAt($shared, 'manual');
        $this->publish(['html/setup/index.html' => "<!doctype html><p>setup</p>\n"]);

        foreach (["http://{$this->host}" => '', "http://{$shared}" => '/manual'] as $origin => $prefix) {
            $this->getExactly("{$origin}{$prefix}/en/latest/setup")
                ->assertStatus(302)
                ->assertHeader('Location', "{$prefix}/en/latest/setup/")
                ->assertHeader(RejectNonCanonicalPath::RESOLVER_HEADER, 'file.directory_redirect');

            $this->getExactly("{$origin}{$prefix}/en/latest/setup/")->assertOk();
        }
    }

    /**
     * §8.13: a forced rule fires before the file lookup, so it shadows a page
     * that exists; an unforced rule fires only where nothing would be served.
     * A relative target keeps the prefix of the mount the request came
     * through, and an absolute one is sent as written.
     */
    public function test_a_forced_rule_shadows_a_page_and_an_unforced_one_fills_a_gap(): void
    {
        $shared = $this->sharedHost();
        $this->mountAlsoAt($shared, 'manual');

        $this->context->for($this->organisation->id);
        $redirects = new Redirects;
        $redirects->create($this->project, RedirectKind::Exact, '/en/latest/guide.html', '/en/latest/setup/', 301, forced: true);
        $redirects->create($this->project, RedirectKind::Exact, '/en/latest/away.html', "https://{$shared}/elsewhere/", 308, forced: true);
        $redirects->create($this->project, RedirectKind::Exact, '/en/latest/old.html', '/en/latest/', 302);
        $redirects->create($this->project, RedirectKind::Exact, '/en/latest/assets/site.css', '/en/latest/', 302);
        $this->context->forget();
        $this->publish();

        foreach (["http://{$this->host}" => '', "http://{$shared}" => '/manual'] as $origin => $prefix) {
            $this->getExactly("{$origin}{$prefix}/en/latest/guide.html")
                ->assertStatus(301)
                ->assertHeader('Location', "{$prefix}/en/latest/setup/")
                ->assertHeader(RejectNonCanonicalPath::RESOLVER_HEADER, 'redirect.exact#1');

            $this->getExactly("{$origin}{$prefix}/en/latest/away.html")
                ->assertStatus(308)
                ->assertHeader('Location', "https://{$shared}/elsewhere/");

            $this->getExactly("{$origin}{$prefix}/en/latest/old.html")
                ->assertStatus(302)
                ->assertHeader('Location', "{$prefix}/en/latest/")
                ->assertHeader(RejectNonCanonicalPath::RESOLVER_HEADER, 'redirect.exact#3');

            $this->getExactly("{$origin}{$prefix}/en/latest/assets/site.css")->assertOk();
        }
    }

    /** @return iterable<string, array{0: string, 1: string}> the file in the build, and the address a browser asks for */
    public static function namesABrowserEscapes(): iterable
    {
        yield 'an image with a space' => ['images/Screen Shot 1.png', 'images/Screen%20Shot%201.png'];
        yield 'a page with an accent' => ['café.html', 'caf%C3%A9.html'];
        yield 'a directory in Japanese' => ['入門/index.html', '%E5%85%A5%E9%96%80/'];
        yield 'brackets and a comma, which are not escaped' => ['notes (draft), v2.html', 'notes%20(draft),%20v2.html'];
    }

    /**
     * 🛑 §8.9.1 (RM-435): a file is reached by the name it has. Every one of
     * these was a 404, and its unescaped address a 400, so no address reached
     * it. The handoff header is escaped too, because both edge servers decode it.
     */
    #[DataProvider('namesABrowserEscapes')]
    public function test_a_file_is_served_whatever_its_name(string $file, string $address): void
    {
        $this->publish(['html/'.$file => "<!doctype html><p>found</p>\n"]);

        $served = $this->getExactly("http://{$this->host}/en/latest/{$address}")->assertOk();
        $handedOver = (string) $served->headers->get('X-Accel-Redirect');
        $this->assertSame(1, preg_match('/^[\x21-\x7E]+$/', $handedOver));
        $this->assertStringEndsWith('/html/'.$file, rawurldecode($handedOver));

        if (str_ends_with($file, '.html')) {
            $this->assertStringContainsString("<https://{$this->host}/en/latest/{$address}>; rel=\"canonical\"", (string) $served->headers->get('Link'));
        }
    }

    /** A directory's redirect and a redirect rule both answer with an address a browser can follow. */
    public function test_a_redirect_to_or_from_such_a_name_is_followed(): void
    {
        $this->context->for($this->organisation->id);
        $redirects = new Redirects;
        $redirects->create($this->project, RedirectKind::Exact, '/en/latest/réglage.html', '/en/latest/café/', 301);
        $redirects->create($this->project, RedirectKind::Prefix, '/en/latest/vieux dossier/:splat', '/en/latest/café/:splat', 302);
        $this->context->forget();
        $this->publish(['html/café/index.html' => "<!doctype html>\n"]);

        foreach ([
            'caf%C3%A9' => '/en/latest/caf%C3%A9/',
            'r%C3%A9glage.html' => '/en/latest/caf%C3%A9/',
            'vieux%20dossier/x.html' => '/en/latest/caf%C3%A9/x.html',
        ] as $asked => $location) {
            $this->getExactly("http://{$this->host}/en/latest/{$asked}")->assertRedirect()->assertHeader('Location', $location);
        }
    }

    /**
     * 🛑 §8.12.9 (RM-435), abuse corpus `authz-039`: making the page reachable
     * must not take it out from under its rule. The rule is written as a person
     * types it, as an address bar shows it, and the file may spell the letter as
     * a Mac does; each must refuse the page, and search and exports ask the
     * same question.
     */
    public function test_a_path_rule_covers_the_page_however_either_is_written(): void
    {
        $decomposed = "cafe\u{301}";
        $this->publish(['html/café/index.html' => "<!doctype html>\n", 'html/'.$decomposed.'/index.html' => "<!doctype html>\n"]);
        $asked = ['caf%C3%A9/', rawurlencode($decomposed).'/'];
        $open = 0;

        foreach (['/café', '/caf%C3%A9', '/'.$decomposed] as $pattern) {
            $this->context->for($this->organisation->id);
            $policies = app(ReaderPolicies::class);
            DB::table('reader_policies')->where('project_id', $this->project->id)->delete();
            $policies->createFor($this->project);
            $policies->addRule($this->project, label: 'staff', allow: false, requirement: ['leaf' => 'public'], pathPatterns: [$pattern], position: 10);
            $policies->addRule($this->project, label: 'everyone', allow: true, requirement: ['leaf' => 'public'], publicCacheMode: true, position: 20);
            $this->context->forget();

            $this->getExactly("http://{$this->host}/en/latest/guide.html")->assertOk();

            foreach ($asked as $address) {
                $open += $this->getExactly("http://{$this->host}/en/latest/{$address}")->getStatusCode() === 200 ? 1 : 0;
            }
        }

        $this->assertSame((int) AbuseCorpus::expect('authz-039'), $open, '🛑 a rule missed its page over a spelling');
    }

    /**
     * RM-407: a rule for every version fires on a request, whichever of
     * §8.6.9's schemes the mount uses, and in both of §8.11.1's passes.
     */
    #[DataProvider('addressSchemes')]
    public function test_a_rule_for_every_version_fires_under_each_scheme(string $scheme, string $root): void
    {
        DB::table('domain_mounts')->where('project_id', $this->project->id)->update(['versioning_scheme_override' => $scheme]);

        $this->context->for($this->organisation->id);
        $redirects = new Redirects;
        $redirects->create($this->project, RedirectKind::VersionAgnostic, '/old.html', '/setup/', 302);
        $redirects->create($this->project, RedirectKind::VersionAgnostic, '/guide.html', '/setup/', 301, forced: true);
        $this->context->forget();
        $this->publish();

        $this->getExactly("http://{$this->host}{$root}old.html")->assertStatus(302)->assertHeader('Location', $root.'setup/');
        $this->getExactly("http://{$this->host}{$root}guide.html")->assertStatus(301)->assertHeader('Location', $root.'setup/');
    }

    /** @return iterable<string, array{string, string}> */
    public static function addressSchemes(): iterable
    {
        yield 'language, then version' => ['lang_and_version', '/en/latest/'];
        yield 'version alone' => ['multi_version', '/latest/'];
        yield 'neither' => ['single_version', '/'];
    }

    /**
     * A redirect is answered only when its target would serve. A second
     * project mounted at `en` on the same host has taken the path the first
     * project's default version lives at, so the root's redirect would end in
     * a 404 one request later. It is not found now, and the log names the
     * redirect that was refused.
     */
    public function test_a_redirect_whose_target_another_mount_has_taken_is_concealed(): void
    {
        $this->publish();
        $this->context->for($this->organisation->id);
        $other = Project::query()->create([
            'slug' => 'other-'.bin2hex(random_bytes(3)),
            'name' => 'Other',
            'visibility' => 'public',
        ]);
        $this->context->forget();

        DB::table('domain_mounts')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'domain_id' => DB::table('domains')->where('host', $this->host)->value('id'),
            'project_id' => $other->id,
            'path_prefix' => 'en',
            'mode' => 'canonical',
            'mount_exposure' => 'inherit',
            'position' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $log = Log::spy();

        $this->getExactly("http://{$this->host}/")
            ->assertNotFound()
            ->assertHeader(RejectNonCanonicalPath::RESOLVER_HEADER, NotFoundChain::HEADER_RULE);

        $this->assertConcealedAs($log, 'version.default_redirect:redirect.target_unresolved');
    }

    /**
     * §8.12.19: a binding in scope that is out of service answers 503 naming
     * it, before anything is read. That holds for a page, and for a redirect
     * into a version whose existence is not public, which asks the same
     * question of the same reader.
     */
    public function test_a_degraded_binding_answers_503_naming_it(): void
    {
        $this->publish();
        $this->context->for($this->organisation->id);
        $binding = app(Bindings::class)->create(
            scopeType: 'project',
            scopeId: $this->project->id,
            type: 'ip_allowlist',
            name: 'Office network',
            config: ['ranges' => ['198.51.100.0/24']],
            organisationId: $this->organisation->id,
        );
        DB::table('auth_provider_bindings')->where('id', $binding)->update(['state' => BindingState::Degraded->value]);
        $this->context->forget();

        $page = $this->getExactly("http://{$this->host}/en/latest/");
        $page->assertStatus(503);
        $this->assertStringContainsString('Office network', (string) $page->getContent());

        /*
         * RM-483: the outage reached the decision, so it is logged, and the
         * surfaces that never asked themselves refuse too instead of answering
         * as the public.
         */
        $this->assertTrue(
            DB::table('access_decisions')->where('project_id', $this->project->id)->where('reason_code', 'binding_degraded')->exists(),
            'the refusal is in the decision log',
        );
        $this->getExactly("http://{$this->host}/_/search?q=install")->assertStatus(503);
        $this->getExactly("http://{$this->host}/_/addons?path=/en/latest/")->assertStatus(503);

        $this->context->for($this->organisation->id);
        $this->version->forceFill(['visibility' => 'members'])->save();
        $this->context->forget();
        Cache::flush();

        $redirect = $this->getExactly("http://{$this->host}/");
        $redirect->assertStatus(503);
        $this->assertStringContainsString('Office network', (string) $redirect->getContent());
    }

    /**
     * §8.12.24: guarded content answers a browser's navigation with the
     * sign-in page and anything else with the problem document. Both vary on
     * the two headers that chose between them, after whatever the cache
     * directives already vary on.
     */
    public function test_a_challenge_is_a_page_for_a_browser_and_a_problem_for_anything_else(): void
    {
        $this->publish(['html/internal/runbook.html' => "<!doctype html><p>runbook</p>\n"]);
        $this->context->for($this->organisation->id);
        $policies = app(ReaderPolicies::class);
        $policies->createFor($this->project);
        $policies->addRule(
            $this->project,
            label: 'the internal runbooks',
            allow: true,
            requirement: ['leaf' => 'binding', 'driver' => 'oidc'],
            pathPatterns: ['/internal'],
        );
        $policies->addRule($this->project, label: 'everything else', allow: true, requirement: ['leaf' => 'public']);
        $this->context->forget();
        $path = '/en/latest/internal/runbook.html';

        $page = $this->getExactly("http://{$this->host}{$path}", ['Sec-Fetch-Mode' => 'navigate', 'Accept' => 'text/html']);
        $page->assertStatus(401)
            ->assertHeader('Content-Type', 'text/html; charset=utf-8')
            ->assertHeader(RejectNonCanonicalPath::RESOLVER_HEADER, 'access.authentication_required');
        $this->assertSame(ReaderPages::signIn('en', $path), $page->getContent());

        $problem = $this->getExactly("http://{$this->host}{$path}", ['Accept' => 'application/json']);
        $problem->assertStatus(401)
            ->assertHeader('Content-Type', 'application/problem+json')
            ->assertHeader(RejectNonCanonicalPath::RESOLVER_HEADER, 'access.authentication_required');
        $this->assertSame(ReaderPages::problem(401, $path), $problem->getContent());

        // The cache directives vary on the session and the encoding; the
        // challenge adds the two headers that chose the page over the problem.
        $this->assertSame('Cookie, Accept-Encoding, Accept, Sec-Fetch-Mode', $page->headers->get('Vary'));
        $this->assertSame('Cookie, Accept-Encoding, Accept, Sec-Fetch-Mode', $problem->headers->get('Vary'));
    }

    /**
     * §8.6.13 on a translated version. A page missing here and held in
     * another language is answered with the notice linking to it. A page
     * this language holds that the lookup still refuses (a sidecar, which
     * §8.9.13 never serves on its own URL) is a plain 404, even where another
     * language holds it too: the two readings of one manifest disagree, and
     * calling that a translation gap would hide it. Only a page carries
     * hreflang alternates, never an asset.
     */
    public function test_a_translated_version_links_what_another_language_holds(): void
    {
        $french = $this->translatedInto('fr');
        $sidecar = ['html/guide.html.gz' => (string) gzencode('<p>g</p>', 9)];
        $this->publish($sidecar);
        $this->publish(['html/only-fr.html' => "<!doctype html><p>fr</p>\n", ...$sidecar], $french);

        $missing = $this->getExactly("http://{$this->host}/en/latest/only-fr.html");
        $missing->assertNotFound();
        $this->assertStringContainsString("https://{$this->host}/fr/latest/only-fr.html", (string) $missing->getContent());

        $sidecar = $this->getExactly("http://{$this->host}/en/latest/guide.html.gz");
        $sidecar->assertNotFound();
        $this->assertStringNotContainsString('guide.html.gz', (string) $sidecar->getContent());

        $asset = $this->getExactly("http://{$this->host}/en/latest/assets/site.css");
        $asset->assertOk();
        $this->assertFalse($asset->headers->has('Link'));

        $page = $this->getExactly("http://{$this->host}/en/latest/guide.html");
        $this->assertStringContainsString('hreflang="fr"', (string) $page->headers->get('Link'));
    }

    /**
     * §8.10.3: the canonical link, the hreflang alternates and the
     * untranslated notice all name URLs on the project's canonical mount.
     * Served through another mount while the project has none, the answer
     * names no URL at all rather than one on a host that may not serve it.
     */
    public function test_without_a_canonical_mount_no_url_is_named(): void
    {
        $french = $this->translatedInto('fr');
        $this->publish();
        $this->publish(['html/only-fr.html' => "<!doctype html><p>fr</p>\n"], $french);
        $shared = $this->sharedHost();
        $this->mountAlsoAt($shared, 'manual');
        DB::table('domain_mounts')
            ->where('project_id', $this->project->id)
            ->where('mode', 'canonical')
            ->update(['mode' => 'serve']);
        Cache::flush();

        $page = $this->getExactly("http://{$shared}/manual/en/latest/guide.html");
        $page->assertOk();
        $this->assertFalse($page->headers->has('Link'));

        $missing = $this->getExactly("http://{$shared}/manual/en/latest/only-fr.html");
        $missing->assertNotFound();
        $this->assertStringNotContainsString('only-fr.html', (string) $missing->getContent());
    }

    // ---------------------------------------------------------------- helpers

    /**
     * 🛑 The concealed 404's reason is in the server log (S2-08).
     *
     * Phase 04's exit criterion has the resolver header name the matched
     * rule. The name of every rule that refuses something which might be
     * private goes to the log rather than the response, so this is where
     * those assertions look.
     *
     * @param  MockInterface  $log  what `Log::spy()` returned before the request
     * @param  string  $reason  the exact `<rule>:<reason>`, or a prefix ending in `.`
     */
    private function assertConcealedAs(MockInterface $log, string $reason): void
    {
        $log->shouldHaveReceived('debug')->withArgs(
            static fn (string $message, array $context = []): bool => $message === 'docup.serving.concealed'
                && is_string($context['reason'] ?? null)
                && (str_ends_with($reason, '.')
                    ? str_starts_with($context['reason'], $reason)
                    : $context['reason'] === $reason),
        )->once();
    }

    /**
     * Publish a three-file tree through the real ingest path.
     *
     * @param  array<string, string>  $extra  additional manifest-relative files
     * @param  ProjectVersion|null  $version  the version to publish to; the fixture's own when null
     */
    private function publish(array $extra = [], ?ProjectVersion $version = null): void
    {
        $writer = (new ArchiveWriter)
            ->add('html/index.html', "<!doctype html><html><head></head><body>demo</body></html>\n")
            ->add('html/guide.html', "<!doctype html><p>guide</p>\n")
            ->add('html/assets/site.css', "body{color:#222}\n");

        foreach ($extra as $path => $contents) {
            $writer->add($path, $contents);
        }

        $archive = $writer->toTarGz($this->fixtures.'/tree.tar.gz');

        $this->context->for($this->organisation->id);

        /** @var Publisher $publisher */
        $publisher = app(Publisher::class);
        $publisher->publishUpload($version ?? $this->version, $archive);

        $this->context->forget();
    }

    /**
     * Put the fixture's version in a translation group with a sibling in
     * another language (§8.6.13), which stays unpublished until a test
     * publishes to it.
     */
    private function translatedInto(string $language): ProjectVersion
    {
        $group = Uuid::v7();
        $this->context->for($this->organisation->id);
        $this->version->forceFill(['translation_group_id' => $group])->save();

        $sibling = new ProjectVersion;
        $sibling->forceFill([
            'organisation_id' => $this->organisation->id,
            'project_id' => $this->project->id,
            'slug' => 'latest',
            'kind' => 'channel',
            'language' => $language,
            'visibility' => 'public',
            'translation_group_id' => $group,
        ])->save();
        $this->context->forget();

        return $sibling;
    }

    /** A hostname for the second mount, outside the installation's apex as a customer's would be. */
    private function sharedHost(): string
    {
        return 'docs-'.bin2hex(random_bytes(3)).'.example.test';
    }

    /**
     * Serve the project a second time, under a prefix on another hostname,
     * so an answer that must keep the mount it came through can be told
     * apart from one that assumes the root. Claimed, so a redirect may name
     * it (§8.13.6). Raw rows, as {@see self::giveTheProjectADefaultSubdomain()}
     * writes them.
     */
    private function mountAlsoAt(string $host, string $prefix): void
    {
        $domainId = Uuid::v7();

        DB::table('domains')->insert([
            'id' => $domainId,
            'organisation_id' => $this->organisation->id,
            'host' => $host,
            'kind' => 'custom',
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
            'path_prefix' => $prefix,
            'mode' => 'serve',
            'mount_exposure' => 'inherit',
            'position' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * §8.10.2: "The **first** domain mount created for a project — normally its
     * default subdomain — MUST be created with `mode='canonical'`."
     *
     * Written with raw inserts: the rows are the §10.5 column set the
     * resolver reads, and this test depends on nothing else. The domain
     * write side (`DefaultSubdomain`, §8.10.4) has tests of its own.
     */
    private function giveTheProjectADefaultSubdomain(string $slug): void
    {
        $domainId = $this->domainId = Uuid::v7();

        DB::table('domains')->insert([
            'id' => $domainId,
            'organisation_id' => $this->organisation->id,
            'host' => $slug.'.'.$this->docsApex(),
            // An installation-owned apex needs no proof of control (§8.10.4),
            // which is why a default subdomain serves immediately.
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
            // canonical_for_project_id and is_indexable are GENERATED from this.
            'mode' => 'canonical',
            'mount_exposure' => 'inherit',
            'position' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->context->forget();
    }
}
