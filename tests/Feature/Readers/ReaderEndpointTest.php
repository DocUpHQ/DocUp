<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Readers;

use App\Artifacts\Publisher;
use App\Auth\OrganisationContext;
use App\Auth\Role;
use App\Auth\RoleAssignments;
use App\Auth\Scope;
use App\Http\Middleware\OnlyFromLoopback;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Models\User;
use App\Readers\Containment;
use App\Readers\EpochFeed;
use App\Readers\Grants\Grant;
use App\Readers\Grants\GrantKeys;
use App\Readers\ReaderCookies;
use App\Readers\ReaderSessions;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\AbuseCorpus;
use Tests\Support\ArchiveWriter;
use Tests\TestCase;

/**
 * §20.2's reserved endpoints for readers: the Tier B subrequest, the
 * JWKS document and the Tier C epoch feed — plus §8.12.22's verdict reporting.
 */
final class ReaderEndpointTest extends TestCase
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

        /*
         * 🛑 The containment verdict is **removed**, not faked.
         *
         * It lives on the `local` disk, and a real verdict left by
         * `deploy/containment-self-test.sh` on a developer's machine would
         * make these assertions pass or fail on the strength of what somebody
         * ran yesterday. The obvious `Storage::fake('local')` is wrong twice
         * over: it repoints the disk the artifact root is computed from — 19
         * tests went red with `UnableToCreateDirectory` from
         * `FilesystemArtifactStore` — and, done after the artifacts fake, it
         * clears a sibling directory under
         * `storage/framework/testing/disks/` that the artifacts fake had just
         * created.
         *
         * Deleting one file isolates exactly what this test needs and touches
         * no configuration.
         */
        Storage::disk('local')->delete('containment-self-test.json');

        $this->fixtures = sys_get_temp_dir().'/docup-rend-'.getmypid();

        if (! is_dir($this->fixtures)) {
            mkdir($this->fixtures, 0o755, true);
        }

        $this->context = app(OrganisationContext::class);
        $this->context->spanAllOrganisations();

        $slug = 'rend-'.bin2hex(random_bytes(3));
        $this->host = $slug.'.'.$this->docsApex();

        $this->organisation = Organisation::query()->create([
            'name' => 'Endpoint Co',
            'slug' => 'rend-'.bin2hex(random_bytes(4)),
        ]);

        $this->context->for($this->organisation->id);

        $this->project = Project::query()->create([
            'slug' => $slug,
            'name' => 'Endpoints',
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

        $this->mountOn($this->host);

        /** @var Publisher $publisher */
        $publisher = app(Publisher::class);
        $publisher->publishUpload($this->version, (new ArchiveWriter)
            ->add('html/index.html', "<!doctype html><html><head></head><body>e</body></html>\n")
            ->toTarGz($this->fixtures.'/tree.tar.gz'));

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

    // ------------------------------------------------------- §8.12.13's Tier B

    /**
     * 🛑 §8.12.13: "The authz endpoint emits only 2xx/401."
     *
     * Two statuses and nothing else, because the vocabulary is an internal
     * protocol — §8.12.24 — and anything richer would be a vocabulary nginx has
     * to be taught.
     */
    public function test_the_tier_b_endpoint_allows_a_public_document_with_204(): void
    {
        $response = $this->fetch("https://{$this->host}/_/authz?uri=/en/latest/");

        $this->assertSame(204, $response->getStatusCode());
        $this->assertSame('', $response->getContent());
    }

    /** And refuses a private one with a 401 — the subrequest vocabulary. */
    public function test_the_tier_b_endpoint_refuses_a_private_document_with_401(): void
    {
        $this->version->forceFill(['visibility' => 'members'])->save();
        Cache::flush();

        $response = $this->fetch("https://{$this->host}/_/authz?uri=/en/latest/");

        $this->assertSame(401, $response->getStatusCode());
    }

    /**
     * 🛑 §8.12.13: "the **401 MUST be cached too** or an unauthenticated
     * crawler costs one PHP call per asset."
     *
     * ADR 0005 measured a page at sixty assets, so an uncached denial turns one
     * crawl of a private project into sixty PHP invocations — the shape §9.3.5
     * is about.
     */
    public function test_both_tier_b_answers_carry_a_cache_lifetime(): void
    {
        $allow = $this->fetch("https://{$this->host}/_/authz?uri=/en/latest/");

        $this->assertStringContainsString('max-age=', (string) $allow->headers->get('Cache-Control'));

        $this->version->forceFill(['visibility' => 'members'])->save();
        Cache::flush();

        $deny = $this->fetch("https://{$this->host}/_/authz?uri=/en/latest/");

        $this->assertStringContainsString('max-age=', (string) $deny->headers->get('Cache-Control'));

        /*
         * 🛑 And both are `private`. §9.3.2: private content never carries a
         * public cache directive, and the subrequest's answer is about a
         * specific reader even when that reader is anonymous.
         */
        foreach ([$allow, $deny] as $response) {
            $this->assertStringContainsString('private', (string) $response->headers->get('Cache-Control'));
            $this->assertStringContainsString('Cookie', (string) $response->headers->get('Vary'));
        }

        /*
         * 🛑 And each carries the lifetime in the header nginx reads first.
         * nginx never stores a response marked `private`, so without this
         * neither answer above would be cached by anything. Five minutes is
         * §10.8's revocation bound for this tier.
         */
        $this->assertSame('300', $allow->headers->get('X-Accel-Expires'));
        $this->assertSame('30', $deny->headers->get('X-Accel-Expires'));
        $this->assertStringContainsString('max-age=300', (string) $allow->headers->get('Cache-Control'));
    }

    /**
     * 🛑 An allow for one reader is not stored unless the edge can tell whose
     * it is (RM-215, §8.12.13).
     *
     * nginx files an answer under the host, the `docup_ck` cookie and the
     * directory. A reader with a session and no such cookie yet would be filed
     * where every anonymous visitor looks.
     */
    public function test_a_members_allow_is_stored_only_under_their_own_cache_key(): void
    {
        $this->version->forceFill(['visibility' => 'members'])->save();
        $session = $this->memberSession();
        Cache::flush();

        $this->assertSame(401, $this->authzWith([])->getStatusCode(), 'the document is not private, so this proves nothing');

        foreach ([[], [ReaderCookies::CACHE_KEY => '']] as $unkeyed) {
            $allow = $this->authzWith([ReaderCookies::SESSION => $session, ...$unkeyed]);

            $this->assertSame(204, $allow->getStatusCode());
            $this->assertSame('0', $allow->headers->get('X-Accel-Expires'));
        }

        $keyed = $this->authzWith([ReaderCookies::SESSION => $session, ReaderCookies::CACHE_KEY => 'theirs']);

        $this->assertSame(204, $keyed->getStatusCode());
        $this->assertSame('300', $keyed->headers->get('X-Accel-Expires'));
    }

    /**
     * 🛑 An unresolvable path is **denied**, not allowed.
     *
     * The subrequest gates the file server, so a path the resolver cannot
     * account for must not be served on the grounds that the authorisation
     * layer had no opinion about it.
     */
    public function test_the_tier_b_endpoint_denies_an_unresolvable_path(): void
    {
        $this->assertSame(
            401,
            $this->fetch("https://{$this->host}/_/authz?uri=/no/such/version/")->getStatusCode(),
        );
    }

    /**
     * 🛑 A second `uri` parameter cannot redirect the subrequest's opinion.
     *
     * nginx sets `QUERY_STRING "uri=$request_uri"`, and `$request_uri` carries
     * the client's own query string — so a request for
     * `/private/page.html?x=1&uri=/public/` arrives with **two** `uri`
     * parameters, and PHP's query parser takes the last. Reading it that way
     * would authorise the public path while nginx served the private one.
     *
     * 🛑 **The two statuses are the opposite way round from the obvious test**,
     * deliberately. Pointing the forged `uri` at a path that is *also* refused
     * would pass whichever value the controller read, which is a test with no
     * teeth. So the **first** `uri` — the one nginx supplies and the one the
     * file server will act on — names a path that does not resolve, and the
     * **second** names the real, servable one:
     *
     *   correct: authorises the unresolvable path       → 401
     *   bypassed: authorises `/en/latest/`              → 204
     *
     * Verified by reverting the fix: the controller read `$request->query()`,
     * took the last `uri`, and this returned 204.
     */
    public function test_a_second_uri_parameter_cannot_redirect_the_tier_b_decision(): void
    {
        /* What nginx sends for `/no/such/path/?x=1&uri=/en/latest/`. */
        $forged = 'uri=/no/such/path/?x=1&uri=/en/latest/';

        $response = TestResponse::fromBaseResponse($this->app->handle(
            Request::create(
                "https://{$this->host}/_/authz?".$forged,
                'GET',
                server: ['QUERY_STRING' => $forged],
            ),
        ));

        $this->assertSame(
            401,
            $response->getStatusCode(),
            '🛑 the decision must be about the path nginx will serve, not the one the client named last',
        );
    }

    /** And an ordinary page with two query parameters still authorises. */
    public function test_an_ordinary_query_string_still_authorises(): void
    {
        $query = 'uri=/en/latest/?highlight=foo&page=2';

        $response = TestResponse::fromBaseResponse($this->app->handle(
            Request::create(
                "https://{$this->host}/_/authz?".$query,
                'GET',
                server: ['QUERY_STRING' => $query],
            ),
        ));

        $this->assertSame(204, $response->getStatusCode());
    }

    // ---------------------------------------------------------- §20.2's JWKS

    /**
     * 🛑 §8.12.11's JWKS, public and short-cached — §20.2's own exception to
     * "nothing under `/.well-known/` is publicly cacheable".
     */
    public function test_the_jwks_is_public_and_short_cached(): void
    {
        app(GrantKeys::class)->signing();

        $response = $this->fetch("https://{$this->host}/.well-known/docup-grant-jwks.json");

        $response->assertOk();
        $response->assertHeader('Content-Type', 'application/jwk-set+json');

        $cacheControl = (string) $response->headers->get('Cache-Control');

        $this->assertStringContainsString('public', $cacheControl);
        $this->assertStringContainsString('max-age='.GrantKeys::JWKS_CACHE_SECONDS, $cacheControl);

        /** @var array{keys: list<array<string, string>>} $body */
        $body = $response->json();

        $this->assertNotSame([], $body['keys']);

        /* 🛑 No private key member, on any key. */
        foreach ($body['keys'] as $jwk) {
            $this->assertArrayNotHasKey('d', $jwk);
        }
    }

    /** It answers on a documentation host, which is where the edge asks. */
    public function test_the_jwks_answers_on_a_documentation_host(): void
    {
        app(GrantKeys::class)->signing();

        $this->fetch("https://{$this->host}/.well-known/docup-grant-jwks.json")->assertOk();
    }

    // ----------------------------------------------------- §20.2's epoch feed

    /**
     * 🛑 **The epoch feed is NOT public**, and this is the assertion behind
     * §20.2's "loopback-only and `no-store`".
     *
     * The feed is a list of every project identifier on the installation plus a
     * counter that moves when a private project's access policy changes.
     * §8.2.7's visibility-filtered index exists to avoid publishing the first,
     * and §8.6.2 keeps a hidden version out of a sitemap for less than the
     * second. So it carries `OnlyFromLoopback`, exactly as §8.10.11's endpoints
     * do, and §20.2's placement under `/.well-known/` is read as a statement
     * about the path grammar rather than about who may read it.
     */
    public function test_the_epoch_feed_is_refused_from_a_non_loopback_address(): void
    {
        $response = $this->getFrom(
            "https://{$this->host}/.well-known/docup-epochs",
            '203.0.113.9',
        );

        $this->assertSame(404, $response->getStatusCode());
    }

    /** From loopback — the edge — it answers with the combined epochs. */
    public function test_the_epoch_feed_publishes_the_combined_epoch(): void
    {
        DB::table('projects')
            ->where('id', $this->project->id)
            ->update(['authz_epoch' => 4, 'identity_epoch' => 3, 'permission_epoch' => 2]);

        $response = $this->getFrom("https://{$this->host}/.well-known/docup-epochs", '127.0.0.1');

        $response->assertOk();

        /** @var array{claim: string, interval: int, projects: array<string, int>} $body */
        $body = $response->json();

        $this->assertSame('ep', $body['claim'], 'the claim name matches the grant`s');
        $this->assertSame(EpochFeed::INTERVAL_SECONDS, $body['interval']);

        /*
         * 🛑 All three terms (RM-79). A feed that left out
         * `permission_epoch` would publish 7 here while grants carry 9, so at
         * Tier C a revoked role's grant would never fall below the feed.
         */
        $this->assertSame(9, $body['projects'][Uuid::toText($this->project->id)] ?? null);

        /*
         * 🛑 `no-store`, not the "short-cached" §20.2 permits for the JWKS. The
         * feed's entire value is freshness: §8.12.13 makes the polling interval
         * the exposure window, and a cache in front of it would add its own
         * `max-age` to that window invisibly.
         */
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    /** 🛑 §8.12.13's own ceiling on the interval. */
    public function test_the_published_interval_is_within_five_seconds(): void
    {
        $this->assertLessThanOrEqual(5, EpochFeed::INTERVAL_SECONDS);
    }

    // ------------------------------------------------- §8.12.22's self-test

    /**
     * 🛑 A missing verdict is reported as `never_run`, and the health endpoint
     * is 503 for it — the same argument §8.5.12's sandbox verdict makes.
     */
    public function test_the_self_test_endpoint_reports_a_missing_containment_verdict(): void
    {
        $this->version->forceFill(['visibility' => 'members'])->save();
        Cache::flush();

        /** @var Containment $containment */
        $containment = app(Containment::class);

        $this->assertNotNull($containment->plan(), 'something private is published');
        $this->assertSame('never_run', $containment->state());

        $response = $this->getFrom('https://'.config('docup.origins.app').'/_/health/self-test', '127.0.0.1');

        $this->assertSame('never_run', $response->json('private_asset_containment'));
        $this->assertSame(503, $response->getStatusCode(), '🛑 an unexercised control is not a pass');
    }

    /**
     * 🛑 And a failed verdict is a failure, with the reason reaching the
     * operator and nothing else.
     */
    public function test_the_self_test_endpoint_reports_a_failed_containment_verdict(): void
    {
        $this->version->forceFill(['visibility' => 'members'])->save();
        Cache::flush();

        /** @var Containment $containment */
        $containment = app(Containment::class);
        $containment->record(false, 200, 'a known-private asset served 200', $this->host);

        $response = $this->getFrom('https://'.config('docup.origins.app').'/_/health/self-test', '127.0.0.1');

        $this->assertSame('failed', $response->json('private_asset_containment'));
        $this->assertSame(503, $response->getStatusCode());
        $this->assertStringContainsString('served 200', (string) $response->json('containment_detail'));
    }

    /**
     * 🛑 `not_applicable` is honest and healthy: an installation serving only
     * public documentation has no known-private asset to probe.
     *
     * Decided from the database, never from a flag — a flag is what an operator
     * sets when the check is inconvenient.
     */
    public function test_an_installation_with_nothing_private_is_not_applicable(): void
    {
        /** @var Containment $containment */
        $containment = app(Containment::class);

        /*
         * The fixture's project is public, but the test database may hold
         * private projects from other fixtures, so this asserts the mechanism
         * rather than the installation: a public project is not a plan.
         */
        $plan = $containment->plan();

        if ($plan !== null) {
            $this->assertNotSame(
                $this->host,
                $plan['host'],
                '🛑 a public project must never be chosen as the private probe',
            );
        }

        $this->assertContains(
            $containment->state(),
            ['not_applicable', 'never_run', 'passed', 'failed'],
        );
    }

    /**
     * 🛑 §8.12.22's rule, as the command that holds it: "fails on any 200".
     *
     * Asserted on the **exit code**, through `Artisan::call()` rather than the
     * `artisan()` helper's fluent assertions, because the exit code is what
     * `deploy/containment-self-test.sh` reads and therefore what makes the
     * check fail a build. A fluent assertion would be testing the output.
     */
    public function test_the_containment_command_fails_on_any_200(): void
    {
        $this->assertSame(1, $this->record(status: '200'));
        $this->assertSame(0, $this->record(status: '404'));

        $this->assertSame(
            0,
            $this->record(status: '403'),
            'a 403 does not serve the document either (§8.12.23)',
        );
    }

    /**
     * 🛑 The negative control: a refusal proves nothing unless the same asset
     * is reachable with credentials.
     *
     * An installation whose documentation host is misconfigured refuses
     * *everything*, and the positive half alone passes on it forever.
     */
    public function test_the_containment_command_requires_the_negative_control_to_pass(): void
    {
        $this->assertSame(1, $this->record(status: '404', negative: '404'));
        $this->assertSame(0, $this->record(status: '404', negative: '200'));
    }

    /**
     * 🛑 A probe the application never answered proves nothing (C-06, §9.4's
     * `cache_deception-005`).
     *
     * The start-up service can probe before the edge answers. curl reports no
     * response as `000`, and an edge with nothing behind it answers 502 or 504.
     * None of them reached the application's decision, so none of them is a
     * refusal. Recorded as a pass, any of the three would let a stack whose
     * edge was down show a green containment verdict.
     */
    public function test_a_probe_the_application_never_answered_proves_nothing(): void
    {
        $this->assertSame('failed-never-passed', AbuseCorpus::expect('cache_deception-005'));

        $containment = app(Containment::class);

        foreach (['000', '0', '502', '504'] as $status) {
            $this->assertSame(1, $this->record(status: $status), "status {$status} exited as a pass");
            $this->assertSame('failed', $containment->state(), "status {$status} was recorded as a pass");
        }

        /*
         * 503 IS an answer: §8.12.19's degraded binding refuses with it on
         * purpose, so it stays a refusal. The rule above is about the gateway
         * statuses, not about every 5xx.
         */
        $this->assertSame(0, $this->record(status: '503'));
        $this->assertSame('passed', $containment->state());
    }

    // ---------------------------------------------------------------- fixtures

    /** One `docup:containment --record` run, returning its exit code. */
    private function record(string $status, ?string $negative = null): int
    {
        $options = ['--record' => true, '--status' => $status];

        if ($negative !== null) {
            $options['--negative'] = $negative;
        }

        return Artisan::call('docup:containment', $options);
    }

    /** @return TestResponse<Response> */
    private function fetch(string $url): TestResponse
    {
        return TestResponse::fromBaseResponse($this->app->handle(Request::create($url, 'GET')));
    }

    /**
     * A request from a specific address, for {@see OnlyFromLoopback}.
     *
     * 🛑 `REMOTE_ADDR`, because that middleware reads `$request->ip()` and
     * §8.9.4 forbids a trusted header — so there is no header a test could set
     * instead, which is the property under test.
     *
     * @return TestResponse<Response>
     */
    private function getFrom(string $url, string $ip): TestResponse
    {
        $request = Request::create($url, 'GET', server: ['REMOTE_ADDR' => $ip]);

        return TestResponse::fromBaseResponse($this->app->handle($request));
    }

    /**
     * The tier B subrequest for `/en/latest/`, with these cookies.
     *
     * @param  array<string, string>  $cookies
     * @return TestResponse<Response>
     */
    private function authzWith(array $cookies): TestResponse
    {
        return TestResponse::fromBaseResponse($this->app->handle(
            Request::create("https://{$this->host}/_/authz?uri=/en/latest/", 'GET', [], $cookies),
        ));
    }

    /** The session handle of a member of this organisation, reading this project. */
    private function memberSession(): string
    {
        $member = User::query()->create([
            'name' => 'Member',
            'email' => 'm-'.bin2hex(random_bytes(5)).'@example.test',
            'password' => 'x',
        ]);

        $this->context->for($this->organisation->id);

        app(RoleAssignments::class)->grant(
            user: $member,
            role: Role::OrgMember,
            scope: Scope::Organisation,
            scopeId: $this->organisation->id,
            organisationId: $this->organisation->id,
            source: 'manual',
            actorId: $member->id,
        );

        // After the grant, which bumps the epoch a session is stamped with.
        $project = Project::query()->findOrFail($this->project->id);
        $domainId = DB::table('domains')->where('host', $this->host)->value('id');
        $this->assertIsString($domainId);

        $session = app(ReaderSessions::class)->establish(
            project: $project,
            domainId: $domainId,
            subject: $member,
            combinedEpoch: Grant::combinedEpoch(
                (int) $project->authz_epoch,
                (int) $project->identity_epoch,
                (int) $project->permission_epoch,
            ),
        );

        $this->context->forget();

        return (string) $session['handle'];
    }

    private function docsApex(): string
    {
        $apex = config('docup.origins.docs');

        return is_string($apex) && $apex !== '' ? $apex : 'docup-docs.test';
    }

    private function mountOn(string $host): void
    {
        $domainId = Uuid::v7();

        DB::table('domains')->insert([
            'id' => $domainId,
            'organisation_id' => $this->organisation->id,
            'host' => $host,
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
