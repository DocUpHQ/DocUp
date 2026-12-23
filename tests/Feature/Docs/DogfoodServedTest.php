<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Docs;

use App\Artifacts\Publisher;
use App\Auth\AccessLevel;
use App\Auth\OrganisationContext;
use App\Builds\RunnerArtifact;
use App\Composition\Mounts;
use App\Docs\DogfoodPlan;
use App\Docs\DogfoodProvisioner;
use App\Domains\AgreeingResolvers;
use App\Domains\DnsInstructions;
use App\Domains\Domains;
use App\Domains\DomainVerifier;
use App\Models\Build;
use App\Models\Component;
use App\Models\Domain;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Models\ProjectVersionManifest;
use App\Support\Invalidation;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\ArchiveWriter;
use Tests\Support\FakeDnsRecords;
use Tests\TestCase;

/**
 * 🛑 §17 Phase 37's exit criterion, as a served request rather than a plan.
 *
 * The criterion is one sentence: "DocUp's own documentation is served by DocUp
 * from three composed repositories on two custom domains behind SSO." Phase
 * 37 could already prove most of that — {@see DogfoodPublicationTest} shows
 * the two hosts are created, proven and mounted, and that the policy admits
 * only a named binding — but it stopped one step short of the verb. Nothing
 * asserted that a request for a page on one of those hosts **returns the
 * manual**, and nothing asserted that the same request without a session does
 * not.
 *
 * That gap matters more than it looks. A configuration that is reachable and a
 * configuration that serves are different claims, and the difference is where
 * every interesting defect lives: a mount that resolves to no build, a policy
 * that gates the version but not the host, a composition whose primary
 * component publishes and whose other two do not. "Provisionable" is a claim
 * about the database. This file makes the claim about the response.
 *
 * What it does **not** prove is that an operator with a real identity
 * provider gets in: the provider here is DocUp's own binding record, and the
 * sign-in leg is exercised against a real Keycloak in CI's own job rather than
 * here. What it proves is the half that job cannot: that the manual, composed
 * from three repositories, is handed to the edge on both custom hosts when no
 * policy guards it, and refused, with nothing handed over, to a reader with
 * no session once the gated policy is in place. A signed-in reader admitted
 * by that policy is the Keycloak job's, not this file's; this note once said
 * otherwise (RM-766, B57-2).
 */
final class DogfoodServedTest extends TestCase
{
    use DatabaseTransactions;

    private const string ISSUER = 'https://sso.docup.invalid';

    private const string CLIENT_ID = 'docup-manual';

    private Organisation $organisation;

    private OrganisationContext $context;

    private DogfoodProvisioner $provisioner;

    private Domains $domains;

    private Mounts $mounts;

    private string $fixtures;

    /** @var array<string, array<string, string>> */
    private array $cookies = [];

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('artifacts');

        $this->fixtures = sys_get_temp_dir().'/docup-p37-served-'.getmypid();

        if (! is_dir($this->fixtures)) {
            mkdir($this->fixtures, 0o755, true);
        }

        $this->context = app(OrganisationContext::class);
        $this->context->spanAllOrganisations();

        $this->organisation = Organisation::query()->create([
            'slug' => 'dogfood-served',
            'name' => 'DocUp',
        ]);

        $this->context->for($this->organisation->id);

        $this->provisioner = app(DogfoodProvisioner::class);
        $this->domains = app(Domains::class);
        $this->mounts = app(Mounts::class);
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

    // ----------------------------------------------------------------- 1

    /**
     * 🛑 The criterion's own sentence, asserted on the response.
     *
     * Three repositories compose into one version; the version is published;
     * both custom hosts are proven; and a request to each returns the page
     * the operator guide's build produced. Two hosts rather than one because
     * §8.9.4 resolves a project from the host and from no request header, so
     * the second host is the only thing that can show the first was not being
     * found some other way.
     */
    #[Test]
    public function test_the_manual_is_served_on_both_custom_hosts(): void
    {
        $served = $this->serveTheManual();

        foreach ($served['hosts'] as $host) {
            $response = $this->visit($host, '/en/latest/');

            $this->assertSame(
                200,
                $response->getStatusCode(),
                '🛑 '.$host.' did not serve the manual. A host that resolves but does not serve '
                .'satisfies the configuration and not the criterion.',
            );

            /*
             * And the file is the manual's front page: the body is empty by
             * design, so the handoff header is what says which file the edge
             * will send (RM-766, B57-2).
             */
            $this->assertStringEndsWith(
                'html/index.html',
                (string) $response->headers->get('X-Accel-Redirect'),
                '🛑 '.$host.' handed the edge something other than the manual\'s front page',
            );
        }
    }

    // ----------------------------------------------------------------- 2

    /**
     * 🛑 And the same request, with no session, is challenged on both hosts.
     *
     * This is the half that makes the first test mean something. A page that
     * serves to everybody is not "behind SSO", and the way that regression
     * arrives is not a deleted policy - it is a policy that gates the version
     * while the host serves a cached or public copy around it. So the refusal
     * is asserted on the same URL, in the same run, as the success.
     *
     * 🛑 **401, not 404**, and the distinction is the specification's rather
     * than this test's. SPEC 8.12.23 makes 404 the default denial, but its
     * clause (b) permits a challenge where one can be answered - and SPEC 12
     * item 24 then requires that a **non-interactive** client (no
     * `Sec-Fetch-Mode`, no HTML `Accept`) receive `401` with
     * `WWW-Authenticate: Bearer realm="docup", scope="docs:read"` rather than
     * an HTML redirect. `Request::create()` sends neither header, so this is
     * that client class, and 401 with the challenge is the specified answer.
     *
     * The challenge header is asserted too, because the status alone does not
     * distinguish "sign in here" from a refusal a reader cannot act on, and
     * the whole criterion is that the manual sits behind a sign-in rather than
     * behind a wall.
     */
    #[Test]
    public function test_an_anonymous_reader_is_challenged_on_both_custom_hosts(): void
    {
        $served = $this->serveTheManual(gated: true);

        foreach ($served['hosts'] as $host) {
            $this->cookies = [];

            $response = $this->visit($host, '/en/latest/');

            $this->assertSame(
                401,
                $response->getStatusCode(),
                '🛑 '.$host.' did not challenge a reader with no session. If this is a 200 the '
                .'manual is not behind SSO; if it is a 404 the reader cannot act on the refusal.',
            );

            $this->assertStringContainsString(
                'Bearer',
                (string) $response->headers->get('WWW-Authenticate'),
                '🛑 SPEC 12 item 24 requires the Bearer challenge on this client class, so a '
                .'non-interactive reader is told how to authenticate rather than only refused.',
            );

            /*
             * 🛑 And the body does not carry the page. A status is a claim
             * about the response line; this is the claim about the bytes, and
             * they are the thing the criterion is actually protecting.
             */
            $this->assertStringNotContainsString(
                'docup-operator/index',
                $response->getContent() === false ? '' : (string) $response->getContent(),
                '🛑 '.$host.' refused with a status and sent the page anyway.',
            );

            /*
             * The bytes never pass through PHP, so the body above could not
             * show a page that was sent: the edge sends it on this header
             * (RM-766, B57-2).
             */
            $this->assertNull($response->headers->get('X-Accel-Redirect'), '🛑 '.$host.' refused and handed the page to the edge anyway.');
        }
    }

    // ----------------------------------------------------------------- 2b

    /**
     * 🛑 And a browser-shaped request gets the SAME refusal, byte for byte.
     *
     * This test asserts the opposite of what it was written to assert, and the
     * reason is worth recording where somebody will find it.
     *
     * It began as "an interactive navigation is sent to sign in", because SPEC
     * 12 item 24 ends with the clause "an interactive navigation gets the
     * redirect". The implementation answered 401 instead, and the first
     * conclusion was that item 24 was unimplemented.
     *
     * It is not. SPEC 8.12.23 opens with "the response MUST NOT vary with any
     * client-supplied header" and then says outright that the denial outcome
     * is decided by authorisation state, "never by its `Accept` or
     * `Sec-Fetch-*` headers". `EffectiveAccess` carries a comment saying an
     * architecture test greps that file for `Request`, `Accept` and
     * `Sec-Fetch` to keep them out of the decision - so the no-variance rule
     * is not an aspiration, it is enforced, and nothing in `app/` reads
     * `Sec-Fetch-Mode` anywhere.
     *
     * 🛑 So the two clauses conflict, and the implementation resolved the
     * conflict in favour of the stronger one. This test holds that resolution
     * in place: if somebody implements item 24's redirect, the refusal starts
     * varying by a client-supplied header and this fails. The conflict is
     * recorded against item 24 in the specification and in the penetration
     * register; it is a defect in the text, not in the serving path.
     *
     * The assertion is deliberately on the whole response and not just the
     * status, because "does not vary" is a claim about the bytes.
     */
    #[Test]
    public function test_the_refusal_does_not_vary_with_a_client_supplied_header(): void
    {
        $served = $this->serveTheManual(gated: true);

        foreach ($served['hosts'] as $host) {
            $this->cookies = [];
            $plain = $this->visit($host, '/en/latest/');

            $this->cookies = [];
            $browser = $this->visit($host, '/en/latest/', server: [
                'HTTP_ACCEPT' => 'text/html,application/xhtml+xml',
                'HTTP_SEC_FETCH_MODE' => 'navigate',
            ]);

            $this->assertSame(
                $plain->getStatusCode(),
                $browser->getStatusCode(),
                '🛑 SPEC 8.12.23: the refusal MUST NOT vary with any client-supplied header, and '
                .'on '.$host.' a browser-shaped request was answered differently from a plain one.',
            );

            $this->assertSame(
                $plain->headers->get('WWW-Authenticate'),
                $browser->headers->get('WWW-Authenticate'),
                '🛑 the challenge itself must not vary by header either.',
            );

            $this->assertStringNotContainsString(
                'docup-operator/index',
                $browser->getContent() === false ? '' : (string) $browser->getContent(),
                '🛑 a browser-shaped request must not be served the page a plain one was refused.',
            );
            $this->assertNull($browser->headers->get('X-Accel-Redirect'), '🛑 a browser-shaped request was handed the page.');
        }
    }

    // ----------------------------------------------------------------- 3

    /**
     * 🛑 The composition is three repositories, and the manifest says so.
     *
     * Asserted on the published manifest rather than on the component rows,
     * because the rows are the plan and the manifest is what the serving path
     * reads. A version can hold three components and publish a manifest
     * naming one.
     */
    #[Test]
    public function test_the_published_manifest_names_three_mounts(): void
    {
        $served = $this->serveTheManual();

        /** @var ProjectVersionManifest $manifest */
        $manifest = ProjectVersionManifest::query()
            ->whereKey($served['version']->fresh()?->getRawOriginal('published_manifest_id'))
            ->firstOrFail();

        /** @var list<array<string, mixed>> $mounts */
        $mounts = $manifest->mounts_json['mounts'] ?? [];

        $paths = array_map(static fn (array $mount): string => (string) $mount['mount_path'], $mounts);
        sort($paths, SORT_STRING);

        $this->assertSame(
            ['', 'author', 'reference'],
            $paths,
            '🛑 §17 Phase 37 says three composed repositories. These are the three mount paths '
            .'DogfoodPlan::guides() lays out, and a manifest naming fewer is a composition that '
            .'published one repository and dropped two.',
        );
    }

    // --------------------------------------------------------- the manual

    /**
     * Provision, compose, publish and expose the manual.
     *
     * 🛑 Every component is built and the composition is published through
     * `Publisher`, not written into the manifest by hand. A test that forges a
     * manifest proves the serving path can read a manifest, which nobody
     * doubted; what is in question is whether this project's own three-way
     * composition produces one.
     *
     * @param  bool  $gated  whether to apply the SSO policy. The default leaves
     *                       the manual public, because the two questions -
     *                       "does it serve" and "is it gated" - fail for
     *                       different reasons and a single fixture answering
     *                       both cannot say which.
     * @return array{version: ProjectVersion, hosts: list<string>, project: Project}
     */
    private function serveTheManual(bool $gated = false): array
    {
        $version = $this->provisioner->provision($this->organisation->id);

        /** @var Project $project */
        $project = Project::query()->where('slug', DogfoodPlan::PROJECT)->firstOrFail();

        /*
         * 🛑 Each guide's component gets a build of its own, and the pages are
         * the ones DogfoodPlan names. The operator guide is the primary mount,
         * so its build is the one the composition publishes from.
         */
        foreach (DogfoodPlan::guides() as $guide) {
            /** @var Component $component */
            $component = Component::query()
                ->where('organisation_id', $this->organisation->id)
                ->where('key', $guide['key'])
                ->firstOrFail();

            $this->buildFor($component, array_slice((array) $guide['pages'], 0, 3));
        }

        /** @var Component $primary */
        $primary = Component::query()
            ->where('organisation_id', $this->organisation->id)
            ->where('key', DogfoodPlan::guides()[0]['key'])
            ->firstOrFail();

        app(Publisher::class)->publishExistingBuild($version, $this->latestBuildOf($primary));

        $hosts = $this->provisioner->publish(
            $project,
            $this->organisation->id,
            self::ISSUER,
            self::CLIENT_ID,
            verifier: null,
            domains: null,
        );

        foreach ($hosts as $host) {
            /** @var Domain $domain */
            $domain = Domain::query()->where('host', $host)->firstOrFail();

            $this->domains->prove($domain, $this->verifierSeeing($domain));
        }

        if (! $gated) {
            /*
             * 🛑 Remove the gate rather than never adding it. `publish()` is
             * the real write path and it gates by design; reaching the serving
             * assertion means undoing that here, in the open, instead of
             * calling a narrower method that would not be the one an operator
             * runs.
             */
            DB::table('reader_policy_rules')
                ->whereIn(
                    'policy_id',
                    DB::table('reader_policies')->where('project_id', $project->id)->pluck('id'),
                )
                ->delete();

            DB::table('reader_policies')->where('project_id', $project->id)->delete();

            /*
             * 🛑 And move the epoch, as every real policy write does (§10.8).
             * A raw delete moves nothing, and the policy is cached under the
             * epoch it was read at — which, since RM-243's rebuild reads it the
             * moment `publish()` gates the project, means the deleted rules
             * would go on deciding. Without this line the test asserts a state
             * no operator can reach.
             */
            Invalidation::bumpAuthz($project->id, 'rule', policyWrite: true);
        }

        return ['version' => $version, 'hosts' => $hosts, 'project' => $project];
    }

    /**
     * A published build for one component, from a throwaway staging version.
     *
     * The staging version exists to give the publisher a primary component
     * to resolve - it refuses a composed version - so the build is produced
     * the way the runner produces one, through `publishFrom(RunnerArtifact)`,
     * and then composed in by `publishExistingBuild()`.
     *
     * @param  list<string>  $pages  page names from DogfoodPlan, without extensions
     */
    private function buildFor(Component $component, array $pages): Build
    {
        $staging = $this->stagingVersion();

        $this->mounts->attach($staging, $component, '', isPrimary: true);

        $writer = new ArchiveWriter;

        foreach ($pages as $page) {
            $writer->add(
                'html/'.$page.'.html',
                "<!doctype html><html><head></head><body>{$component->key}/{$page}</body></html>\n",
            );
        }

        $archive = $writer->toTarGz($this->fixtures.'/'.bin2hex(random_bytes(4)).'.tar.gz');

        // The runner's door, as `BuildPipeline` publishes a component's own
        // build: since RM-211 an upload may not write a component another
        // project mounts, and this one is selected by the project under test.
        $outcome = app(Publisher::class)->publishFrom(new RunnerArtifact($archive, $staging, null, []));
        $build = $outcome->build;

        $this->assertInstanceOf(
            Build::class,
            $build,
            'the staging publish produced no build, so there is nothing to compose',
        );

        return $build;
    }

    private function stagingVersion(): ProjectVersion
    {
        $project = Project::query()->create([
            'slug' => 'staging-'.bin2hex(random_bytes(4)),
            'name' => 'Staging',
            'visibility' => AccessLevel::Public->value,
            'organisation_id' => $this->organisation->id,
        ]);

        $version = new ProjectVersion;
        $version->forceFill([
            'organisation_id' => $this->organisation->id,
            'project_id' => $project->id,
            'slug' => 'latest',
            'kind' => 'channel',
            'language' => 'en',
            'visibility' => AccessLevel::Public->value,
        ])->save();

        return $version;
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
     * A verifier that sees exactly the records this domain was told to publish.
     *
     * Built from `DnsInstructions` rather than a literal, so the fixture
     * cannot drift from what the operator is actually shown.
     */
    private function verifierSeeing(Domain $domain): DomainVerifier
    {
        $apex = config('docup.origins.docs');
        $apex = is_string($apex) && $apex !== '' ? $apex : 'docup-docs.test';

        $instructions = DnsInstructions::for($domain, $apex);
        $record = $instructions->records[0];

        $resolvers = [];

        foreach (['alpha', 'beta'] as $label) {
            $resolver = new FakeDnsRecords($label);

            if ($record['type'] === 'TXT') {
                $resolver->withTxt($record['name'], [$record['value']]);
            } else {
                $resolver->withCname($domain->host, $record['value']);
            }

            $resolvers[] = $resolver;
        }

        return new DomainVerifier(new AgreeingResolvers($resolvers), $apex);
    }

    /**
     * One request at one host, with that host's cookie jar.
     *
     * 🛑 Per-host, because §8.12.10's whole point is that a session on one
     * documentation origin is not a session on another. A shared jar would
     * make the second host's success meaningless.
     *
     * @param  array<string, string>  $query
     * @param  array<string, string>  $server  extra server variables, which is how a
     *                                         browser-shaped request is spelled: SPEC 12
     *                                         item 24 reads `Sec-Fetch-Mode` and `Accept`
     *                                         to choose a redirect over a challenge
     * @return TestResponse<Response>
     */
    private function visit(string $host, string $path, array $query = [], array $server = []): TestResponse
    {
        $url = 'https://'.$host.$path.($query === [] ? '' : '?'.http_build_query($query));

        $request = Request::create(
            $url,
            'GET',
            [],
            $this->cookies[$host] ?? [],
            [],
            array_merge(['REMOTE_ADDR' => '127.0.0.1'], $server),
        );

        $response = TestResponse::fromBaseResponse($this->app->handle($request));

        foreach ($response->baseResponse->headers->getCookies() as $cookie) {
            $value = (string) $cookie->getValue();

            if ($value === '') {
                unset($this->cookies[$host][$cookie->getName()]);

                continue;
            }

            $this->cookies[$host][$cookie->getName()] = $value;
        }

        return $response;
    }
}
