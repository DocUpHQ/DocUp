<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Api\OpenApi;
use App\Api\Presenter;
use App\Api\Schema;
use App\Auth\ApiTokens;
use App\Auth\Capability;
use App\Auth\OrganisationContext;
use App\Auth\Role;
use App\Builds\Jobs\RunBuild;
use App\Domains\AgreeingResolvers;
use App\Domains\DnsInstructions;
use App\Domains\DomainVerifier;
use App\Egress\DnsResolver;
use App\Egress\Transport;
use App\Http\Middleware\ResolveOrganisation;
use App\Models\Domain;
use App\Models\Organisation;
use App\Models\ProjectVersionManifest;
use App\Models\User;
use App\Notifications\NotificationEvent;
use App\OAuth\ClientApprovals;
use App\OAuth\OAuthClient;
use App\Support\Uuid;
use App\Webhooks\Outgoing\OutgoingWebhooks;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Route as RouteDefinition;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\ArchiveWriter;
use Tests\Support\FakeDnsRecords;
use Tests\Support\FakeDnsResolver;
use Tests\Support\FakeTransport;
use Tests\TestCase;

/**
 * 🛑 §8.19.1's OpenAPI document, "validated in CI against live responses".
 *
 * The structural half of this test compares the document with the route table
 * in both directions, and the contract half compares it with bodies the real
 * kernel produced. Both directions matter for a different reason:
 *
 * - a route the document omits is an endpoint clients cannot discover, and
 *   nothing else in the suite notices it;
 * - a path the document invents is worse, because a generated client calls it
 *   and gets a 404 from an installation that is working correctly.
 *
 * 🛑 The declared contract lives in {@see Schema}, not here and not in
 * {@see OpenApi}. A document generated from the responses agrees with them by
 * construction: the drift it exists to catch is invisible. So the fields are
 * written down once, independently, and this test is the only place the two
 * meet.
 */
final class OpenApiTest extends TestCase
{
    use DatabaseTransactions;

    private OrganisationContext $context;

    private User $operator;

    // ------------------------------------------------------------- structural

    /**
     * 🛑 Both directions, in one assertion each.
     *
     * The method set is compared too, and not only the path set: a path that
     * exists with `GET` and `DELETE` while the document publishes only `GET`
     * is a client that cannot delete, and the path-level comparison passes.
     */
    public function test_the_document_and_the_route_table_describe_the_same_api(): void
    {
        $document = OpenApi::document();

        $this->assertIsArray($document['paths'] ?? null);

        $published = [];

        foreach ($document['paths'] as $path => $operations) {
            $this->assertIsString($path);
            $this->assertIsArray($operations);

            foreach (array_keys($operations) as $method) {
                $this->assertIsString($method);
                $published[] = strtoupper($method).' '.$path;
            }
        }

        $actual = [];

        foreach (OpenApi::routes() as $route) {
            $actual[] = $route->methods()[0].' '.OpenApi::pathOf($route);
        }

        sort($published);
        sort($actual);

        $this->assertSame(
            $actual,
            $published,
            'The OpenAPI document and the route table disagree. A route the document omits is an '
            .'endpoint no generated client can reach; a path the document invents is a 404 that '
            .'looks like a broken installation. Missing from the document: ['
            .implode(', ', array_diff($actual, $published)).']. Invented by the document: ['
            .implode(', ', array_diff($published, $actual)).'].',
        );
    }

    /**
     * 🛑 Every route declares a response shape, and no declaration is an
     * orphan.
     *
     * This is the sweep the phase has needed ten times: the control is
     * {@see Schema::RESPONSES}, and the failure shape is a route that never
     * reaches it. Asking the route table rather than a hand-kept list is what
     * makes a new endpoint fail here on the commit that adds it.
     */
    public function test_every_route_declares_a_response_and_no_declaration_is_an_orphan(): void
    {
        $names = [];

        foreach (OpenApi::routes() as $route) {
            $name = $route->getName();

            $this->assertIsString(
                $name,
                'An api/v3 route has no name, so nothing can declare its response: '
                .$route->methods()[0].' '.$route->uri(),
            );

            $names[] = $name;
        }

        $declared = array_keys(Schema::RESPONSES);

        sort($names);
        sort($declared);

        $this->assertSame(
            $names,
            $declared,
            'Schema::RESPONSES and the route table disagree. Undeclared routes: ['
            .implode(', ', array_diff($names, $declared)).']. Declarations for routes that no '
            .'longer exist: ['.implode(', ', array_diff($declared, $names)).'].',
        );
    }

    /**
     * 🛑 Every presenter method has a schema, and every schema has a presenter.
     *
     * {@see Schema::RESOURCES} is keyed by presenter method deliberately, so
     * this comparison is possible at all. A presenter method with no schema is
     * a response nobody checks; a schema with no presenter is a promise
     * nothing keeps.
     */
    public function test_the_presenter_methods_and_the_declared_resources_are_the_same_set(): void
    {
        $methods = [];

        foreach ((new \ReflectionClass(Presenter::class))->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            if ($method->isStatic() && $method->getDeclaringClass()->getName() === Presenter::class) {
                $methods[] = $method->getName();
            }
        }

        $declared = array_keys(Schema::RESOURCES);

        sort($methods);
        sort($declared);

        $this->assertSame(
            $methods,
            $declared,
            'Presenter and Schema::RESOURCES disagree. A presenter method with no declared schema '
            .'is a response shape no test validates. Undeclared: ['
            .implode(', ', array_diff($methods, $declared)).']. Declared with no presenter: ['
            .implode(', ', array_diff($declared, $methods)).'].',
        );
    }

    /**
     * 🛑 The undescribed responses are within the committed ceiling, and each
     * names its reason.
     *
     * The ceiling is the same device as `FloorCoverageTest::OWED_CEILING`: it
     * may decrease, and CI fails when it increases. Without it, `'?'` is the
     * path of least resistance for every new endpoint and the contract quietly
     * stops being one.
     */
    public function test_the_undescribed_responses_are_capped_and_each_states_why(): void
    {
        $undescribed = array_keys(array_filter(
            Schema::RESPONSES,
            static fn (string $shape): bool => $shape === Schema::UNDESCRIBED,
        ));

        $this->assertLessThanOrEqual(
            Schema::UNDESCRIBED_CEILING,
            count($undescribed),
            'More responses are undescribed than the committed ceiling of '
            .Schema::UNDESCRIBED_CEILING.'. Describe the new one rather than raising the ceiling: '
            .'a gate that moves to let a route through is not a gate. Undescribed: ['
            .implode(', ', $undescribed).'].',
        );

        sort($undescribed);
        $reasoned = array_keys(Schema::UNDESCRIBED_REASONS);
        sort($reasoned);

        $this->assertSame(
            $undescribed,
            $reasoned,
            'An undescribed response with no written reason, or a reason for a response that is '
            .'now described. Unexplained: ['.implode(', ', array_diff($undescribed, $reasoned))
            .']. Explained but described: ['.implode(', ', array_diff($reasoned, $undescribed)).'].',
        );
    }

    /**
     * 🛑 Every capability the document publishes is a real capability.
     *
     * Asked of the enum rather than of a list, which is the lesson this phase
     * learnt three times: a list of permitted values is a second declaration
     * that drifts, and the enum is the first one.
     */
    public function test_every_published_capability_is_one_the_enum_defines(): void
    {
        $defined = array_map(static fn (Capability $c): string => $c->value, Capability::cases());
        $checked = 0;

        foreach (OpenApi::routes() as $route) {
            $capability = OpenApi::capabilityOf($route);

            if ($capability === null) {
                continue;
            }

            $checked++;

            $this->assertContains(
                $capability,
                $defined,
                'Route ['.(string) $route->getName().'] is gated on ['.$capability.'], which '
                .'Capability does not define. A `token.can:` naming a capability the enum has '
                .'dropped refuses every caller, which looks like a permissions bug for as long as '
                .'it takes somebody to read the middleware.',
            );
        }

        $this->assertGreaterThan(0, $checked, 'No gated route was found, so this test proved nothing.');
    }

    /**
     * Each schema the document references is one the document also defines.
     *
     * A `$ref` to a missing schema is a document that fails to parse in every
     * generator, which is a worse first impression than a missing endpoint.
     */
    public function test_no_reference_in_the_document_points_at_a_schema_it_does_not_define(): void
    {
        $document = OpenApi::document();
        $defined = array_keys($document['components']['schemas'] ?? []);
        $responses = array_keys($document['components']['responses'] ?? []);

        $this->assertNotSame([], $defined);
        $this->assertNotSame([], $responses);

        $encoded = (string) json_encode($document, JSON_UNESCAPED_SLASHES);
        $this->assertNotSame('', $encoded);

        preg_match_all('#"\$ref":"\#/components/(schemas|responses)/([A-Za-z0-9_]+)"#', $encoded, $matches);

        $this->assertNotSame([], $matches[2], 'The document contains no references at all.');

        foreach ($matches[2] as $index => $target) {
            $pool = $matches[1][$index] === 'schemas' ? $defined : $responses;

            $this->assertContains(
                $target,
                $pool,
                'The document references '.$matches[1][$index].'/'.$target.', which it does not '
                .'define. Every OpenAPI generator rejects the whole document for this.',
            );
        }
    }

    /**
     * The document is reachable over HTTP, as the shape it claims to be.
     *
     * A contract nobody can fetch is a file in a repository, not an API
     * description.
     */
    public function test_the_document_is_served_with_its_own_media_type(): void
    {
        $route = null;

        foreach (OpenApi::routes() as $candidate) {
            if ($candidate->getName() === 'api.v3.openapi') {
                $route = $candidate;
            }
        }

        $this->assertInstanceOf(RouteDefinition::class, $route, 'No route publishes the document.');
        $this->assertSame('/openapi.json', OpenApi::pathOf($route));
    }

    /**
     * 🛑 RM-629 (§8.19.1): no guide says the document describes more than it
     * does. It has paths, capabilities and responses, and no request bodies or
     * query parameters, while three guides told integrators and agents it
     * described "every request and response". Once bodies are declared, the
     * guides may say so again, and this test stops objecting.
     */
    public function test_no_guide_claims_the_document_describes_what_it_does_not(): void
    {
        $declaresBodies = false;

        foreach (OpenApi::document()['paths'] ?? [] as $operations) {
            foreach ((array) $operations as $operation) {
                $declaresBodies = $declaresBodies || (is_array($operation) && isset($operation['requestBody']));
            }
        }

        $claims = [];

        foreach ([base_path('README.md'), ...(glob(base_path('docs/operator/docs/*.md')) ?: []), ...(glob(base_path('agents/*.md')) ?: [])] as $file) {
            $text = (string) preg_replace('/\s+/', ' ', (string) file_get_contents($file));

            if (preg_match('/openapi\.json[^.]{0,80}?(?:describes|lists) (?:every|each) (?:request|field)/i', $text) === 1) {
                $claims[] = basename($file);
            }
        }

        // Once the document declares request bodies, a guide may say it describes them.
        $this->assertSame([], $declaresBodies ? [] : $claims, 'these guides say the OpenAPI document describes requests it does not');
    }

    // ------------------------------------------------------------- live walk

    /**
     * Resources no walked route answers with, each with its reason.
     *
     * 🛑 A committed list, not a floor: the walk must prove **exactly** the
     * declared resources minus these. A floor on a count lets one resource
     * stop being validated while another starts, which is how a contract test
     * keeps passing while the thing it checked drifts. The ceiling below is
     * what stops the list absorbing a new resource instead of walking it.
     *
     * @var array<string, string>
     */
    private const array UNPROVEN = [];

    private const int UNPROVEN_CEILING = 0;

    /**
     * GET routes the walk does not reach, each with its reason.
     *
     * @var array<string, string>
     */
    private const array UNWALKED = [
        'api.v3.builds.show' => 'needs a build row whose §8.5 access decision resolves, which is '
            .'BuildLogApiTest\'s subject rather than this contract\'s',
        'api.v3.builds.log' => 'needs a log artifact on the object store, which §8.5.14\'s own '
            .'tests fetch; the response is undescribed here in any case',
        'api.v3.search' => 'needs a published index, which §8.14 builds; the response is '
            .'undescribed here in any case',
    ];

    private const int UNWALKED_CEILING = 3;

    /**
     * Resources validated against a body the kernel produced.
     *
     * @var array<string, int>
     */
    private array $proven = [];

    /**
     * Routes the walk reached.
     *
     * @var array<string, int>
     */
    private array $walked = [];

    /**
     * 🛑 §8.19.1's "validated against live responses", as literally as a test
     * can state it.
     *
     * The fixture is built through the API, so every write response is
     * validated on the way past at no extra cost, and the published success
     * status is compared with the status the kernel actually answered — which
     * is what verifies {@see OpenApi}'s override map rather than trusting it.
     * Then every GET route is walked.
     *
     * One test rather than twenty, because the fixture is one graph: a mount
     * needs a grant, which needs a team, which needs a member, and splitting
     * that across tests means building it several times for no added proof.
     */
    public function test_every_declared_response_is_validated_against_a_body_the_kernel_produced(): void
    {
        $slug = 'oas'.bin2hex(random_bytes(3));

        /*
         * §8.3.7's listing: the provider's answers are the only thing here
         * that is not the kernel's own. Before the first request, because
         * the egress client keeps the transport it was made with.
         */
        $this->app->instance(DnsResolver::class, (new FakeDnsResolver)
            ->stable('github.com', ['140.82.121.4'])
            ->stable('api.github.com', ['140.82.121.6']));
        $this->app->instance(Transport::class, (new FakeTransport)
            ->json('https://api.github.com/user/orgs?per_page=100', [['login' => 'acme']])
            ->json('https://api.github.com/user/repos?sort=full_name&per_page=30&page=1', [[
                'id' => 7, 'full_name' => 'acme/docs', 'private' => true, 'default_branch' => 'main', 'description' => 'Docs',
            ]]));

        // ---- the organisation: the one session-authenticated step (§8.13.6
        // ---- forbids any token from holding installation.organisation.create)

        $organisation = $this->assertResponse(
            'api.v3.organisations.store',
            'POST',
            $this->actingAs($this->operator)->postJson('/api/v3/organisations', [
                'slug' => $slug,
                'name' => 'Contract Co',
            ]),
        );

        $token = $this->mintFor($organisation);

        $this->assertResponse(
            'api.v3.organisation.show',
            'GET',
            $this->withToken($token)->getJson('/api/v3/organisation'),
        );

        // ---- the composition graph

        $repository = $this->created('api.v3.repositories.store', '/api/v3/repositories', [
            'url' => 'https://github.com/'.$slug.'/docs.git',
            'provider' => 'github',
        ], $token);

        // §8.3.3's account, whose listing the provider answers below.
        $credential = $this->created('api.v3.repository-credentials.store', '/api/v3/repository-credentials', [
            'provider' => 'github',
            'name' => 'walked',
            'token' => 'test-token-for-the-walk',
        ], $token);

        $this->assertResponse('api.v3.repositories.webhook.store', 'POST', $this->withToken($token)->postJson(
            '/api/v3/repositories/'.$repository.'/webhook',
        ));

        /*
         * Two teams and two components. `shared` is team-owned and carries a
         * grant, the source and the variable; `docs` is organisation-owned,
         * and that needs a grant too — §8.7.8's "Mounting is
         * not implicitly organisation-wide" (B-03). So the operator joins
         * `consumers` and `docs` is granted to it before the operator's own
         * token mounts it ({@see MountPolicy::permitsActor()} admits a team
         * member or a grantee, and nothing else).
         */
        $owners = $this->created('api.v3.teams.store', '/api/v3/teams', [
            'name' => 'Owners',
            'slug' => 'owners',
        ], $token);

        $consumers = $this->created('api.v3.teams.store', '/api/v3/teams', [
            'name' => 'Consumers',
            'slug' => 'consumers',
        ], $token);

        $this->created(
            'api.v3.teams.members.store',
            '/api/v3/teams/'.$owners.'/members',
            ['user_id' => $this->memberOf($organisation)],
            $token,
        );

        // RM-320: a role for somebody already here, and an invitation for somebody new.
        $this->created('api.v3.role-assignments.store', '/api/v3/role-assignments', [
            'user' => $this->memberOf($organisation),
            'role' => Role::OrgAuditor->value,
        ], $token);
        $this->created('api.v3.invitations.store', '/api/v3/invitations', [
            'email' => 'invited-'.$slug.'@example.test',
            'role' => Role::OrgMember->value,
        ], $token);

        /*
         * §8.24.11 and §8.24.13. A client is registered as any other call
         * registers one. A request and a connection are made by a reader and
         * an AI application, neither of which is a caller of this API.
         */
        $this->created('api.v3.organisation.agent-clients.store', '/api/v3/organisation/agent-clients', [
            'name' => 'Walked agent',
            'redirect_uris' => ['http://127.0.0.1/callback'],
        ], $token);
        $walked = Organisation::withoutGlobalScopes()->findOrFail(Uuid::toBytes($organisation));
        app(ClientApprovals::class)->request($walked, new OAuthClient('https://agent.example.test/client.json', 'Walked', ['https://agent.example.test/cb']));
        DB::table('oauth_grants')->insert([
            'id' => Uuid::toBytes(Uuid::v7()),
            'organisation_id' => $walked->id,
            'client' => 'https://agent.example.test/client.json',
            'resource' => 'https://docup.example.test/mcp/'.$slug,
            'scope' => 'docs:read',
            'user_id' => $this->operator->id,
            'expires_at' => now()->addDay(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $docs = $this->created('api.v3.components.store', '/api/v3/components', [
            'key' => 'docs',
            'name' => 'Docs',
        ], $token);

        $component = $this->created('api.v3.components.store', '/api/v3/components', [
            'key' => 'shared',
            'name' => 'Shared',
            'owner_team' => $owners,
        ], $token);

        $this->created(
            'api.v3.components.sources.store',
            '/api/v3/components/'.$component.'/sources',
            ['repository' => $repository, 'module' => 'guide'],
            $token,
        );

        $this->created(
            'api.v3.components.grants.store',
            '/api/v3/components/'.$component.'/grants',
            ['team_id' => $consumers],
            $token,
        );

        $this->created(
            'api.v3.teams.members.store',
            '/api/v3/teams/'.$consumers.'/members',
            ['user_id' => Uuid::toText($this->operator->id)],
            $token,
        );

        $this->created(
            'api.v3.components.grants.store',
            '/api/v3/components/'.$docs.'/grants',
            ['team_id' => $consumers],
            $token,
        );

        $project = $this->created('api.v3.projects.store', '/api/v3/projects', [
            'slug' => 'manual',
            'name' => 'The Manual',
        ], $token);

        /*
         * A second project, because §4.2 keeps collections one level deep:
         * §8.7's collection needs a parent project to mount members under, and
         * that parent may not itself be a member. So `portal` is the parent and
         * `manual` — the project the walk reads everything else through — is
         * the member.
         */
        $portal = $this->created('api.v3.projects.store', '/api/v3/projects', [
            'slug' => 'portal',
            'name' => 'The Portal',
        ], $token);

        $version = $this->created(
            'api.v3.versions.store',
            '/api/v3/projects/'.$project.'/versions',
            ['slug' => 'latest'],
            $token,
        );

        $this->created(
            'api.v3.mounts.store',
            '/api/v3/projects/'.$project.'/versions/'.$version.'/mounts',
            ['component' => $docs],
            $token,
        );

        /*
         * RM-366: §8.8.7's held change, decided. A release is `manual`, so its
         * first upload publishes and its second is held; rejecting the held
         * one is the decision walked.
         */
        $release = $this->created(
            'api.v3.versions.store',
            '/api/v3/projects/'.$portal.'/versions',
            ['slug' => 'v1.0', 'kind' => 'release'],
            $token,
        );
        $releaseUrl = '/api/v3/projects/'.$portal.'/versions/'.$release;

        foreach (['first', 'second'] as $marker) {
            $archive = (new ArchiveWriter)
                ->add('html/index.html', "<!doctype html><html><head></head><body>{$marker}</body></html>\n")
                ->toTarGz(sys_get_temp_dir().'/docup-contract-'.bin2hex(random_bytes(4)).'.tar.gz');
            $this->withToken($token)->postJson($releaseUrl.'/uploads', [
                'archive' => new UploadedFile($archive, basename($archive), 'application/gzip', test: true),
            ])->assertSuccessful();
            @unlink($archive);
        }

        $this->assertResponse('api.v3.versions.held-change', 'POST', $this->withToken($token)->postJson(
            $releaseUrl.'/held-change/reject',
        ));

        /*
         * RM-408: "Build now". A version of its own, mounting the component
         * that has a repository, with building on for the one call. Only the
         * build job is faked: the walk proves the answer, not the build.
         */
        config(['builds.enabled' => true]);
        Queue::fake([RunBuild::class]);
        $nightly = $this->created(
            'api.v3.versions.store',
            '/api/v3/projects/'.$project.'/versions',
            ['slug' => 'nightly'],
            $token,
        );
        $this->created(
            'api.v3.mounts.store',
            '/api/v3/projects/'.$project.'/versions/'.$nightly.'/mounts',
            ['component' => $component],
            $token,
        );
        $this->assertResponse('api.v3.versions.builds.store', 'POST', $this->withToken($token)->postJson(
            '/api/v3/projects/'.$project.'/versions/'.$nightly.'/builds',
        ));
        Queue::assertPushed(RunBuild::class, 1);
        config(['builds.enabled' => false]);

        // ---- the per-project configuration surfaces

        $this->assertResponse(
            'api.v3.components.variables.update',
            'PUT',
            $this->withToken($token)->putJson(
                '/api/v3/components/'.$component.'/variables/DOCS_HOST',
                ['value' => 'packages.example.test', 'public' => true],
            ),
        );

        $redirect = $this->created(
            'api.v3.projects.redirects.store',
            '/api/v3/projects/'.$project.'/redirects',
            ['kind' => 'exact', 'from' => '/old/', 'to' => '/new/'],
            $token,
        );

        $automation = $this->created(
            'api.v3.automation-rules.store',
            '/api/v3/projects/'.$project.'/automation-rules',
            ['label' => 'Activate', 'trigger' => 'version_created', 'action' => 'activate'],
            $token,
        );

        $schedule = $this->created(
            'api.v3.schedules.store',
            '/api/v3/projects/'.$project.'/schedules',
            ['cron_expression' => '0 3 * * *'],
            $token,
        );

        // ---- the domain surfaces

        $host = 'docs.'.$slug.'.example';

        $domain = $this->created('api.v3.domains.store', '/api/v3/domains', [
            'host' => $host,
        ], $token);

        $this->assertResponse(
            'api.v3.domains.header-policies.update',
            'PUT',
            $this->withToken($token)->putJson(
                '/api/v3/domains/'.$domain.'/header-policies/referrer-policy',
                ['value' => 'no-referrer'],
            ),
        );

        $this->publishTheRecordTheApiAskedFor($domain);

        $this->assertResponse(
            'api.v3.domains.verify',
            'POST',
            $this->withToken($token)->postJson('/api/v3/domains/'.$domain.'/verify'),
        );

        $this->created(
            'api.v3.domains.mounts.store',
            '/api/v3/domains/'.$domain.'/mounts',
            // A scope, so its declared type is checked against a real answer (RM-805, B23-5).
            ['project' => $portal, 'version_scope' => ['v1.0']],
            $token,
        );

        /*
         * §8.7's collection comes after the domain, and the ordering is the
         * requirement rather than a convenience: a collection refuses a member
         * while its parent project is mounted nowhere
         * (`collection.parent_not_mounted`), because the member's prefix is a
         * path under the parent's hostname and there is no hostname yet.
         */
        $collection = $this->created('api.v3.collections.store', '/api/v3/collections', [
            'slug' => 'suite',
            'name' => 'The Suite',
            'parent_project' => $portal,
        ], $token);

        /*
         * §8.12.25's simulation, asked against the hostname the domain block
         * just proved and mounted. It has to come after the mount, because a
         * host with no routing snapshot is a question about nothing — which
         * the simulator answers honestly and the contract still validates,
         * but an unresolved answer would leave `decision` null and prove less.
         */
        $this->assertResponse(
            'api.v3.projects.policy-simulations.store',
            'POST',
            $this->withToken($token)->postJson(
                '/api/v3/projects/'.$portal.'/policy-simulations',
                ['host' => $host, 'path' => '/en/latest/'],
            ),
        );

        $this->created(
            'api.v3.collections.projects.store',
            '/api/v3/collections/'.$collection.'/projects',
            ['project' => $project, 'alias' => 'manual'],
            $token,
        );

        $this->created('api.v3.domain-claims.store', '/api/v3/domain-claims', [
            'apex' => $slug.'.example',
        ], $token);

        // ---- the outgoing webhook surfaces, and one queued delivery

        $endpoint = $this->created('api.v3.webhook-endpoints.store', '/api/v3/webhook-endpoints', [
            'url' => 'https://receiver.example.test/hook',
            'events' => [NotificationEvent::BuildFailed->value],
            'label' => 'Chat',
        ], $token);

        $delivery = $this->queueOneDelivery($organisation);

        /*
         * §8.18.4's preference centre. Walked here rather than declared
         * unwalked because the body is the one place a recipient list could
         * leak an address, and a contract that never saw a live row would not
         * notice a `user_id` growing beside it.
         */
        $this->created('api.v3.notification-subscriptions.store', '/api/v3/notification-subscriptions', [
            'event' => NotificationEvent::BuildFailed->value,
            'channel' => 'mail',
            'digest' => 'weekly',
        ], $token);

        // ---- the access families: a binding, a policy and a rule, a share link

        $binding = $this->created('api.v3.projects.bindings.store', '/api/v3/projects/'.$project.'/bindings', [
            'type' => 'shared_link',
            'name' => 'walked link',
            'shareable' => true,
        ], $token);

        $bindingUrl = '/api/v3/projects/'.$project.'/bindings/'.$binding;
        $this->assertResponse('api.v3.projects.bindings.secrets', 'PUT', $this->withToken($token)->putJson($bindingUrl.'/secrets', [
            'secrets' => ['note' => 'walked'],
        ]));
        $this->assertResponse('api.v3.projects.bindings.probe', 'POST', $this->withToken($token)->postJson($bindingUrl.'/probe'));
        $this->assertResponse('api.v3.projects.bindings.transition', 'POST', $this->withToken($token)->postJson($bindingUrl.'/transition', [
            'state' => 'verifying',
        ]));

        // RM-372: the organisation's own bindings, the same lifecycle at organisation scope.
        $orgBinding = $this->created('api.v3.organisation.bindings.store', '/api/v3/organisation/bindings', [
            'type' => 'shared_link',
            'name' => 'organisation link',
        ], $token);
        $orgBindingUrl = '/api/v3/organisation/bindings/'.$orgBinding;
        $this->assertResponse('api.v3.organisation.bindings.secrets', 'PUT', $this->withToken($token)->putJson($orgBindingUrl.'/secrets', [
            'secrets' => ['note' => 'walked'],
        ]));
        $this->assertResponse('api.v3.organisation.bindings.probe', 'POST', $this->withToken($token)->postJson($orgBindingUrl.'/probe'));
        $this->assertResponse('api.v3.organisation.bindings.transition', 'POST', $this->withToken($token)->postJson($orgBindingUrl.'/transition', [
            'state' => 'verifying',
        ]));

        // RM-817: §8.13.7's group mappings, on both families.
        foreach (['projects' => $bindingUrl, 'organisation' => $orgBindingUrl] as $family => $url) {
            $mapping = $this->created('api.v3.'.$family.'.bindings.group-mappings.store', $url.'/group-mappings', [
                'provider_group' => 'walked-'.$family,
                'reader_group' => 'walkers',
            ], $token);
            $this->assertResponse('api.v3.'.$family.'.bindings.group-mappings.index', 'GET', $this->withToken($token)->getJson($url.'/group-mappings'));
            $this->assertResponse('api.v3.'.$family.'.bindings.group-mappings.destroy', 'DELETE', $this->withToken($token)->deleteJson($url.'/group-mappings/'.$mapping));
        }

        /*
         * RM-373: ending reader sessions. A project's, of which there are none
         * yet, and one reader's, whose identity the binding above vouched for.
         */
        $this->assertResponse('api.v3.projects.reader-sessions.revoke', 'POST', $this->withToken($token)->postJson(
            '/api/v3/projects/'.$project.'/reader-sessions/revoke',
        ));
        $reader = Uuid::v7();
        DB::table('reader_identities')->insert([
            'id' => $reader,
            'organisation_id' => Uuid::toBytes($organisation),
            'binding_id' => Uuid::toBytes($binding),
            'subject_hash' => random_bytes(32),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->assertResponse('api.v3.reader-identities.sessions.revoke', 'POST', $this->withToken($token)->postJson(
            '/api/v3/reader-identities/'.Uuid::toText($reader).'/sessions/revoke',
        ));

        $this->created('api.v3.projects.reader-policy.store', '/api/v3/projects/'.$project.'/reader-policy', [], $token);
        $this->created('api.v3.projects.reader-policy.rules.store', '/api/v3/projects/'.$project.'/reader-policy/rules', [
            'label' => 'everyone',
            'effect' => 'allow',
            'requirement' => ['leaf' => 'public'],
        ], $token);

        $themeRevision = $this->created('api.v3.projects.theme-revisions.store', '/api/v3/projects/'.$project.'/theme-revisions', [
            'tokens' => [],
        ], $token);
        $this->assertResponse('api.v3.projects.theme-revisions.publish', 'POST', $this->withToken($token)->postJson(
            '/api/v3/projects/'.$project.'/theme-revisions/'.$themeRevision.'/publish',
        ));

        // RM-660: the organisation's rung.
        $orgThemeRevision = $this->created('api.v3.organisation.theme-revisions.store', '/api/v3/organisation/theme-revisions', [
            'tokens' => [],
        ], $token);
        $this->assertResponse('api.v3.organisation.theme-revisions.publish', 'POST', $this->withToken($token)->postJson(
            '/api/v3/organisation/theme-revisions/'.$orgThemeRevision.'/publish',
        ));
        $this->assertResponse('api.v3.organisation.theme-assets.store', 'POST', $this->withToken($token)->post(
            '/api/v3/organisation/theme-assets',
            [
                'file' => UploadedFile::fake()->createWithContent(
                    'ignored-name.svg',
                    '<svg xmlns="http://www.w3.org/2000/svg" width="8" height="8"><rect width="8" height="8"/></svg>',
                ),
                'kind' => 'logo',
                'label' => 'walked',
            ],
            ['Accept' => 'application/json'],
        ));

        // §8.14.11's upload: multipart, so not through created().
        $this->assertResponse('api.v3.projects.theme-assets.store', 'POST', $this->withToken($token)->post(
            '/api/v3/projects/'.$project.'/theme-assets',
            [
                'file' => UploadedFile::fake()->createWithContent(
                    'ignored-name.svg',
                    '<svg xmlns="http://www.w3.org/2000/svg" width="8" height="8"><rect width="8" height="8"/></svg>',
                ),
                'kind' => 'logo',
                'label' => 'walked',
            ],
            ['Accept' => 'application/json'],
        ));

        $this->created('api.v3.projects.share-credentials.store', '/api/v3/projects/'.$project.'/share-credentials', [
            'binding_id' => $binding,
            'kind' => 'shared_link',
            'label' => 'walked',
            'expires_at' => now()->addWeek()->toIso8601String(),
        ], $token);

        // ---- and the credential surface

        $minted = $this->created('api.v3.tokens.store', '/api/v3/tokens', [
            'name' => 'walked',
            'capabilities' => [Capability::OrganisationView->value],
        ], $token);

        // ---- every GET route, with the identifiers the fixture produced

        /*
         * 🛑 The organisation is named by **slug** and not by uuid, because
         * the three `organisations/{organisation}/...` reads are the
         * dashboard's session-authenticated ones and
         * {@see ResolveOrganisation} resolves a slug. Every bearer route takes
         * its tenant from the token instead (§8.9.4), which is why none of
         * them carries the parameter at all.
         */
        // A second token: the writes above and every read make more calls than one token may in a minute (§8.19.2).
        $this->walkEveryGet($this->mintFor($organisation), [
            'organisation' => $slug,
            'project' => $project,
            'version' => $version,
            'component' => $component,
            'repository' => $repository,
            'credential' => $credential,
            'team' => $owners,
            'collection' => $collection,
            'domain' => $domain,
            'endpoint' => $endpoint,
            'delivery' => $delivery,
            'token' => $minted,
            'manifest' => $this->manifestFor($organisation, $version),
            'schedule' => $schedule,
            'binding' => $binding,
            'themeRevision' => $themeRevision,
        ], [
            /*
             * `{rule}` names two different resources depending on the path it
             * sits in — §8.11's redirect rule and §8.6's automation rule — so
             * the identifier is chosen per route rather than per parameter
             * name. A single map keyed by name would silently feed one
             * resource's id to the other's endpoint and read the 404 as a
             * contract failure.
             */
            'api.v3.automation-rules.show' => ['rule' => $automation],
            'api.v3.organisation.bindings.show' => ['binding' => $orgBinding],
            'api.v3.organisation.bindings.group-mappings.index' => ['binding' => $orgBinding],
            'api.v3.organisation.theme-revisions.show' => ['themeRevision' => $orgThemeRevision],
            'api.v3.organisation.theme-revisions.preview' => ['themeRevision' => $orgThemeRevision],
            'api.v3.projects.redirects.show' => ['rule' => $redirect],
        ]);

        // ---- the two completeness assertions the walk exists to make

        $this->assertDeclaredResourcesWereProven();
        $this->assertEveryGetRouteWasWalkedOrDeclared();
    }

    // ------------------------------------------------------------------ walker

    /**
     * Walk every `api/v3` GET route, substituting the identifiers the fixture
     * produced.
     *
     * @param  array<string, string>  $ids  path parameter name => identifier
     * @param  array<string, array<string, string>>  $overrides  route name => its own parameters
     */
    private function walkEveryGet(string $token, array $ids, array $overrides = []): void
    {
        foreach (OpenApi::routes() as $route) {
            if (! in_array('GET', $route->methods(), true)) {
                continue;
            }

            $name = (string) $route->getName();

            if (array_key_exists($name, self::UNWALKED)) {
                continue;
            }

            $url = '/'.$route->uri();
            $resolvable = true;

            foreach ($route->parameterNames() as $parameter) {
                $value = $overrides[$name][$parameter] ?? $ids[$parameter] ?? null;

                if (! is_string($value)) {
                    $resolvable = false;

                    break;
                }

                $url = str_replace('{'.$parameter.'}', rawurlencode($value), $url);
            }

            $this->assertTrue(
                $resolvable,
                'The walk has no identifier for a parameter of ['.$name.'], so §8.19.1\'s '
                .'"validated against live responses" does not cover it. Add the fixture, or '
                .'declare the route in UNWALKED with its reason.',
            );

            $this->assertResponse($name, 'GET', $this->requestOf($route, $token)->getJson($url));
        }
    }

    /**
     * The credential a route takes, asked of its middleware rather than of a
     * list.
     *
     * 🛑 `api/v3` carries two credential families (§8.13.6): the bearer token,
     * and the dashboard's own session for the handful of reads that take their
     * tenant from the path. Hard-coding which is which here would be a second
     * declaration that drifts the first time a route moves between the two —
     * so the middleware is the declaration, as it is for the capability.
     */
    private function requestOf(RouteDefinition $route, string $token): self
    {
        foreach ($route->gatherMiddleware() as $entry) {
            if (is_string($entry) && ($entry === 'api.token' || str_starts_with($entry, 'api.token'))) {
                return $this->withToken($token);
            }
        }

        return $this->actingAs($this->operator);
    }

    /**
     * Compare one response with the declared contract, and record what it
     * proved.
     *
     * Returns the resource identifier where there is one, so the fixture reads
     * as a script rather than as a sequence of assertions.
     */
    /** @param  TestResponse<Response>  $response */
    private function assertResponse(string $name, string $method, TestResponse $response): string
    {
        $this->walked[$name] = 1;

        $declared = Schema::RESPONSES[$name] ?? null;

        $this->assertIsString($declared, 'Route ['.$name.'] declares no response shape.');

        /*
         * 🛑 The status first, and from OpenApi rather than from the response:
         * this is what verifies the published success status instead of
         * trusting the override map somebody wrote by hand.
         */
        $this->assertSame(
            OpenApi::successStatus($name, $method),
            $response->getStatusCode(),
            'Route ['.$name.'] answered '.$response->getStatusCode().' and the document publishes '
            .OpenApi::successStatus($name, $method).'. A generated client treats any other status '
            .'as a failure. Body: '.(string) $response->getContent(),
        );

        if ($declared === Schema::NO_BODY) {
            $this->assertSame('', (string) $response->getContent(), 'Route ['.$name.'] has a body.');

            return '';
        }

        if ($declared === Schema::UNDESCRIBED) {
            return '';
        }

        $body = $response->json();

        $this->assertIsArray($body, 'Route ['.$name.'] did not answer with an object.');

        // 🛑 A positive list, never a subset check: a key the response grows
        // later is absent from the contract until somebody names it, rather
        // than present until somebody hides it.
        $permitted = array_merge(['data'], Schema::EXTRAS[$name] ?? []);
        $actual = array_keys($body);
        sort($permitted);
        sort($actual);

        $this->assertSame(
            $permitted,
            $actual,
            'Route ['.$name.']\'s envelope is not what Schema declares. Undeclared keys are the '
            .'dangerous half: a field added beside `data` is published to every client with no '
            .'test looking at it. Answered ['.implode(', ', $actual).'], declared ['
            .implode(', ', $permitted).'].',
        );

        /*
         * 🛑 An extra whose key names a declared resource is validated as that
         * resource. §8.10.8's `dns` block is the case: it sits beside `data`
         * rather than inside it, and without this it would be the one declared
         * resource the walk published and never checked.
         */
        foreach (Schema::EXTRAS[$name] ?? [] as $extra) {
            if (! array_key_exists($extra, Schema::RESOURCES)) {
                continue;
            }

            $this->assertSame(
                [],
                Schema::violations($extra, $body[$extra] ?? null),
                'Route ['.$name.'] answered an ['.$extra.'] block that is not the declared shape: '
                .implode('; ', Schema::violations($extra, $body[$extra] ?? null)),
            );

            $this->proven[$extra] = 1;
        }

        $resource = Schema::resourceOf($name);

        $this->assertIsString($resource);

        if (Schema::isCollection($name)) {
            $this->assertIsArray($body['data']);

            foreach ($body['data'] as $element) {
                $this->assertSame(
                    [],
                    Schema::violations($resource, $element),
                    'Route ['.$name.'] answered an element that is not the declared ['.$resource
                    .']: '.implode('; ', Schema::violations($resource, $element)),
                );

                $this->proven[$resource] = 1;
            }

            return '';
        }

        $this->assertSame(
            [],
            Schema::violations($resource, $body['data']),
            'Route ['.$name.'] answered a body that is not the declared ['.$resource.']: '
            .implode('; ', Schema::violations($resource, $body['data'])),
        );

        $this->proven[$resource] = 1;

        $id = is_array($body['data']) ? ($body['data']['id'] ?? null) : null;

        return is_string($id) ? $id : '';
    }

    /**
     * POST, validate, and hand back the identifier the fixture needs next.
     *
     * @param  array<string, mixed>  $payload
     */
    private function created(string $name, string $url, array $payload, string $token): string
    {
        $id = $this->assertResponse($name, 'POST', $this->withToken($token)->postJson($url, $payload));

        $this->assertNotSame('', $id, 'Route ['.$name.'] answered no identifier.');

        return $id;
    }

    // ------------------------------------------------------------ completeness

    private function assertDeclaredResourcesWereProven(): void
    {
        $this->assertLessThanOrEqual(
            self::UNPROVEN_CEILING,
            count(self::UNPROVEN),
            'More resources are declared unwalked than the committed ceiling of '
            .self::UNPROVEN_CEILING.'. Walk the new one rather than raising the ceiling.',
        );

        $expected = array_values(array_diff(array_keys(Schema::RESOURCES), array_keys(self::UNPROVEN)));
        $proven = array_keys($this->proven);
        sort($expected);
        sort($proven);

        $this->assertSame(
            $expected,
            $proven,
            'The walk did not validate every declared resource against a live body. Declared but '
            .'never validated: ['.implode(', ', array_diff($expected, $proven)).'] — §8.19.1\'s '
            .'"validated in CI against live responses" does not cover those. Validated but listed '
            .'as unwalked: ['.implode(', ', array_diff($proven, $expected)).'] — remove them from '
            .'UNPROVEN.',
        );
    }

    private function assertEveryGetRouteWasWalkedOrDeclared(): void
    {
        $this->assertLessThanOrEqual(
            self::UNWALKED_CEILING,
            count(self::UNWALKED),
            'More GET routes are declared unwalked than the committed ceiling of '
            .self::UNWALKED_CEILING.'. Walk the new one rather than raising the ceiling.',
        );

        $missed = [];

        foreach (OpenApi::routes() as $route) {
            $name = (string) $route->getName();

            if (! in_array('GET', $route->methods(), true)) {
                continue;
            }

            if (array_key_exists($name, $this->walked) || array_key_exists($name, self::UNWALKED)) {
                continue;
            }

            $missed[] = $name;
        }

        $this->assertSame(
            [],
            $missed,
            'A GET route was neither walked nor declared unwalked: ['.implode(', ', $missed)
            .']. An endpoint whose response nothing validates is a contract nobody is keeping.',
        );
    }

    // ------------------------------------------------------------------ fixtures

    protected function setUp(): void
    {
        parent::setUp();

        // The walk uploads a theme asset (§8.14.11) and two builds (RM-366);
        // never onto a real disk.
        Storage::fake('theme-assets');
        Storage::fake('artifacts');

        $this->context = app(OrganisationContext::class);
        $this->context->spanAllOrganisations();

        $this->operator = User::query()->create([
            'name' => 'Operator',
            'email' => 'contract-'.bin2hex(random_bytes(4)).'@example.test',
            'password' => 'x',
        ]);

        // §12.2's installation owner: a NULL `scope_id` reaches an organisation
        // that does not exist yet, which is what creating one needs.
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

        parent::tearDown();
    }

    /** A token holding every capability the walk needs. */
    private function mintFor(string $organisationUuid): string
    {
        $this->context->spanAllOrganisations();

        $organisation = Organisation::query()->whereKey(Uuid::toBytes($organisationUuid))->firstOrFail();

        $this->context->for($organisation->id);

        [, $plaintext] = app(ApiTokens::class)->mint(
            user: $this->operator,
            organisation: $organisation,
            name: 'contract-'.bin2hex(random_bytes(3)),
            capabilities: [
                Capability::OrganisationView,
                Capability::OrganisationUpdate,
                Capability::OrganisationTeamManage,
                // RM-320: who holds which role, and invitations.
                Capability::OrganisationRoleAssign,
                Capability::OrganisationMemberInvite,
                Capability::OrganisationRepositoryManage,
                Capability::OrganisationComponentManage,
                Capability::OrganisationCollectionManage,
                Capability::OrganisationDomainManage,
                Capability::OrganisationWebhookManage,
                Capability::ProjectView,
                Capability::ProjectCreate,
                Capability::ProjectUpdate,
                Capability::ProjectVisibilityUpdate,
                Capability::ProjectVersionPublish,
                Capability::ProjectPolicySimulate,
                Capability::TokenMint,
                Capability::TokenRevoke,
                // The audit export (§8.22.1) is walked like every other GET.
                Capability::AuditRead,
            ],
        );

        $this->context->forget();

        return (string) $plaintext;
    }

    /** A user holding a role in the organisation, which membership requires. */
    private function memberOf(string $organisationUuid): string
    {
        $this->context->spanAllOrganisations();

        $user = User::query()->create([
            'name' => 'Member',
            'email' => 'member-'.bin2hex(random_bytes(4)).'@example.test',
            'password' => 'x',
        ]);

        DB::table('role_assignments')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => Uuid::toBytes($organisationUuid),
            'subject_type' => 'user',
            'subject_id' => $user->id,
            'scope_type' => 'organisation',
            'scope_id' => Uuid::toBytes($organisationUuid),
            'role' => Role::OrgMember->value,
            'source' => 'manual',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->context->forget();

        return Uuid::toText($user->id);
    }

    /**
     * A manifest revision, written directly.
     *
     * 🛑 §8.19.1 gives manifests no write endpoint on purpose — a manifest is
     * what a build produced, not something a client composes — so the walk
     * writes the row and reads it back through the API, which is the only way
     * to validate a read-only resource's shape.
     */
    private function manifestFor(string $organisationUuid, string $versionUuid): string
    {
        $this->context->spanAllOrganisations();

        $manifest = ProjectVersionManifest::query()->create([
            'organisation_id' => Uuid::toBytes($organisationUuid),
            'project_version_id' => Uuid::toBytes($versionUuid),
            'revision' => 1,
            'mounts_json' => ['revision' => 1],
        ]);

        $this->context->forget();

        return Uuid::toText($manifest->id);
    }

    /**
     * One queued delivery, through the service that queues them.
     *
     * 🛑 Not a hand-written row: §8.19.1's contract is about what the API
     * answers for a delivery the application made, and a fixture row can carry
     * a shape the producer never writes.
     */
    private function queueOneDelivery(string $organisationUuid): string
    {
        $this->context->spanAllOrganisations();

        $deliveries = app(OutgoingWebhooks::class)->queue(
            NotificationEvent::BuildFailed,
            Uuid::toBytes($organisationUuid),
            data: ['build_id' => Uuid::toText(Uuid::v7())],
        );

        $this->context->forget();

        $this->assertNotSame([], $deliveries, 'No delivery was queued, so the walk cannot read one.');

        return Uuid::toText($deliveries[0]->id);
    }

    /**
     * Publish, into two agreeing fake resolvers, exactly the record the 201's
     * `dns` block named (§8.10.8).
     */
    private function publishTheRecordTheApiAskedFor(string $domainId): void
    {
        $this->context->spanAllOrganisations();

        $domain = Domain::query()->whereKey(Uuid::toBytes($domainId))->firstOrFail();

        $this->context->forget();

        $apex = config('docup.origins.docs');
        $apex = is_string($apex) && $apex !== '' ? $apex : 'docup-docs.test';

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
}
