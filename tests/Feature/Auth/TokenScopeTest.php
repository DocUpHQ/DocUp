<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Auth\ApiTokens;
use App\Auth\Capability;
use App\Auth\OrganisationContext;
use App\Auth\Role;
use App\Auth\Scope;
use App\Builds\BuildAccess;
use App\Collections\Collections;
use App\Http\Middleware\AuthenticateApiToken;
use App\Http\Middleware\RequireTokenCapability;
use App\Models\ApiToken;
use App\Models\Build;
use App\Models\CollectionProject;
use App\Models\Component;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Models\User;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * 🛑 Phase 33's exit criterion: "A token scoped to one project is refused on
 * another."
 *
 * 🛑 **It was not, and the reason it looked like it was is worth keeping.**
 * `api_tokens.scope_type` and `scope_id` were written at mint, recorded in the
 * audit payload, shown to the operator — and read by nothing on any request
 * path. Exactly the state Phase 26b found `cidr_allowlist` in, in the same
 * table, with the same consequence: a deliberately narrowed credential that was
 * not narrow.
 *
 * What hid it was that the usual case came out right by accident.
 * {@see RequireTokenCapability} re-resolves the **holder's** roles against the
 * addressed project, and a `project_admin`'s role row is project-scoped — so a
 * project admin's token really could only reach their own project, and a test
 * written with that fixture passes. The hole opened for an `org_admin`, whose
 * roles reach every project: minting `Scope::Project` for one project's CI — the
 * careful thing, the thing least privilege asks for — produced a credential with
 * the run of the organisation. {@see ApiTokens::mint()} carried a comment
 * asserting the opposite.
 *
 * Every assertion below is therefore paired: the narrowed token is refused the
 * other project **and** admitted to its own, because a scope check that refuses
 * everything passes the first half of this requirement and breaks the product.
 */
final class TokenScopeTest extends TestCase
{
    use DatabaseTransactions;

    private OrganisationContext $context;

    private Organisation $organisation;

    private Project $mine;

    private Project $theirs;

    private ProjectVersion $mineVersion;

    private ProjectVersion $theirsVersion;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->context = app(OrganisationContext::class);
        $this->context->spanAllOrganisations();

        $this->organisation = Organisation::query()->create([
            'name' => 'Scope Co',
            'slug' => 'scope-'.bin2hex(random_bytes(4)),
        ]);

        $this->context->for($this->organisation->id);

        $this->mine = Project::query()->create(['slug' => 'mine', 'name' => 'Mine']);
        $this->theirs = Project::query()->create(['slug' => 'theirs', 'name' => 'Theirs']);

        $this->mineVersion = $this->version($this->mine);
        $this->theirsVersion = $this->version($this->theirs);

        $this->context->spanAllOrganisations();

        $this->admin = User::query()->create([
            'name' => 'Org Admin',
            'email' => 'scope-'.bin2hex(random_bytes(4)).'@example.test',
            'password' => 'x',
        ]);

        /*
         * 🛑 An `org_admin`, not a `project_admin`, and that is the whole point
         * of this fixture. A project-scoped role would make every assertion
         * below pass against the broken code, because the holder's roles would
         * do the narrowing the token scope was supposed to do. The defect only
         * exists for a holder whose authority is wider than the token they
         * minted.
         */
        $this->grantOrganisationAdmin();

        $this->context->forget();
    }

    protected function tearDown(): void
    {
        $this->context->forget();

        parent::tearDown();
    }

    // ------------------------------------------------------- the exit criterion

    /**
     * 🛑 "A token scoped to one project is refused on another."
     *
     * Through the real HTTP endpoint with a real bearer token. The refusal is
     * 403 and names its own reason: an operator told only "forbidden" would
     * reasonably widen the capability list, which is the one change that cannot
     * fix this.
     */
    public function test_a_token_scoped_to_one_project_is_refused_on_another(): void
    {
        $token = $this->mint(Scope::Project, $this->mine->id);

        $this->unpin($token, $this->mine, $this->mineVersion)->assertOk();

        $refused = $this->unpin($token, $this->theirs, $this->theirsVersion);

        $refused->assertForbidden();
        $this->assertSame('out_of_scope', $refused->json('error'));
    }

    /**
     * The other half: narrowing is a choice, and the default is not narrow.
     *
     * §8.13.6 makes `Scope::Organisation` the default {@see ApiTokens::mint()}
     * hands out, and §8.2.1's global scope already confines it to one tenant.
     * Asserted so that a future tightening of `reaches()` cannot quietly make
     * every existing token project-scoped.
     */
    public function test_an_organisation_scoped_token_reaches_every_project_in_its_organisation(): void
    {
        $token = $this->mint(Scope::Organisation, $this->organisation->id);

        $this->unpin($token, $this->mine, $this->mineVersion)->assertOk();
        $this->unpin($token, $this->theirs, $this->theirsVersion)->assertOk();
    }

    /**
     * 🛑 The same defect through the one door that has no capability gate on it.
     *
     * `api/v3/builds/{build}` and `.../log` carry `api.token:optional` and no
     * `token.can` middleware, because §8.5.22 makes anonymous build-log access
     * a per-project setting and the route therefore has to be reachable without
     * a credential. {@see RequireTokenCapability} never runs, so the scope check
     * has to live in {@see BuildAccess} as well — and a fix applied only to the
     * publish path would have left build logs, which §8.5.22 says "leak paths,
     * dependency versions and sometimes content", readable organisation-wide by
     * a token scoped to one project.
     *
     * 🛑 404, not 403. A narrowed token must not be able to tell "exists in a
     * project you cannot read" from "does not exist".
     */
    public function test_a_token_scoped_to_one_project_cannot_read_another_projects_build(): void
    {
        $token = $this->mint(Scope::Project, $this->mine->id);

        $this->context->for($this->organisation->id);
        $component = Component::query()->create([
            'key' => 'scope-'.bin2hex(random_bytes(4)),
            'name' => 'Scoped',
            'min_access' => 'public',
        ]);
        $ours = $this->build($this->mineVersion, $component);
        $theirs = $this->build($this->theirsVersion, $component);
        $this->context->forget();

        $this->withToken($token)
            ->getJson('/api/v3/builds/'.bin2hex($ours->id))
            ->assertOk();

        $this->withToken($token)
            ->getJson('/api/v3/builds/'.bin2hex($theirs->id))
            ->assertNotFound();

        $this->withToken($token)
            ->getJson('/api/v3/builds/'.bin2hex($theirs->id).'/log')
            ->assertNotFound();
    }

    /**
     * 🛑 A narrowed token is refused actions **broader** than its scope, not
     * merely actions on other projects.
     *
     * Otherwise the narrowing is cosmetic: a project-scoped token that may mint
     * is one call away from an organisation-scoped one, and a project-scoped
     * token that may read the audit log reads the whole organisation's record
     * because §8.22 has no per-project view of it.
     *
     * Asserted against the two methods that carry the rule rather than through
     * HTTP, because the organisation-level endpoints arrive later in this phase
     * and §4.3 forbids an endpoint for a thing that does not exist yet. The
     * middleware's use of them is asserted by the tests above.
     */
    public function test_a_project_scoped_token_is_refused_every_broader_action(): void
    {
        $token = $this->mintModel(Scope::Project, $this->mine->id);

        $this->context->for($this->organisation->id);

        foreach (Capability::cases() as $capability) {
            $level = $capability->appliesAtScope();

            if ($level === Scope::Project) {
                continue;
            }

            $this->assertFalse(
                $token->reaches($level, null),
                "A project-scoped token reached [{$capability->value}], which acts at [{$level->value}]."
            );

            /*
             * And naming its own project does not help. A broader action is
             * refused because of what it acts on, not because the request
             * happened to omit a project.
             */
            $this->assertFalse(
                $token->reaches($level, $this->mine),
                "A project-scoped token reached [{$capability->value}] by naming its own project."
            );
        }

        $this->context->forget();
    }

    /**
     * 🛑 And the classification itself, derived a second way.
     *
     * The test above can only catch a capability wrongly classified as
     * **broader** than it is: one wrongly classified as project-scoped is
     * skipped by its own loop, which is how `project.create` slipped through a
     * neuter proof. So the map is re-derived here from the capability's
     * namespace, with its one exception named — the second derivation is the
     * point, because {@see Capability::appliesAtScope()} deliberately is **not**
     * a prefix comparison and this is what proves the two agree.
     *
     * 🛑 `project.create` is the exception and the reason is the trap: its
     * subject is the organisation the project will belong to, because the
     * project does not exist yet. Classified by its prefix, a token scoped to
     * one project could create more — so a second exception added without
     * naming it here fails, which is the deliberation this table deserves.
     */
    public function test_the_capability_scope_map_agrees_with_a_second_derivation(): void
    {
        /** @var array<string, Scope> $exceptions */
        $exceptions = [
            Capability::ProjectCreate->value => Scope::Organisation,
        ];

        foreach (Capability::cases() as $capability) {
            $value = $capability->value;

            $expected = $exceptions[$value] ?? match (true) {
                str_starts_with($value, 'installation.') => Scope::Installation,
                str_starts_with($value, 'project.') => Scope::Project,
                default => Scope::Organisation,
            };

            $this->assertSame(
                $expected,
                $capability->appliesAtScope(),
                "[{$value}] is classified as acting at [{$capability->appliesAtScope()->value}] but this "
                .'derivation expects ['.$expected->value.']. If the classification is right, name it in '
                .'$exceptions here with its reason; §8.13.6 token scope is compared against it, so a '
                .'project capability wrongly read as organisation-wide widens every narrowed token and one '
                .'wrongly read as project-scoped breaks the action for every narrowed token.'
            );
        }
    }

    /**
     * §8.13.1's third rung, which is mintable and so has to be answered.
     *
     * Membership is read live rather than snapshotted, because §8.2.5 lets a
     * project leave a collection and a credential that remembered the old
     * membership would outlive the decision to remove it.
     */
    public function test_a_collection_scoped_token_reaches_its_members_and_nothing_else(): void
    {
        $this->context->for($this->organisation->id);

        $collection = app(Collections::class)->create(
            organisationId: $this->organisation->id,
            slug: 'suite-'.bin2hex(random_bytes(3)),
            name: 'The Suite',
        );

        /*
         * The membership row is written directly rather than through
         * {@see Collections::attach()}, which derives a URL prefix and so needs
         * a parent project carrying a canonical domain mount — a whole hosting
         * fixture. The subject here is the predicate that reads
         * `collection_projects`, and building §8.10's tables to reach it would
         * make this a test about collections that happens to assert a token.
         */
        $membership = new CollectionProject;
        $membership->forceFill([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'collection_id' => $collection->id,
            'project_id' => $this->mine->id,
            'alias' => 'mine',
            'position' => 0,
        ])->save();

        $token = $this->mintModel(Scope::Collection, $collection->id);

        $this->assertTrue($token->reaches(Scope::Project, $this->mine));
        $this->assertFalse($token->reaches(Scope::Project, $this->theirs));

        /* Removal takes effect on the next request, not on the next mint. */
        $membership->delete();

        $this->assertFalse($token->reaches(Scope::Project, $this->mine));

        $this->context->forget();
    }

    // ------------------------------------------------------------- the contract

    /**
     * 🛑 The counter-device, because the rule above is only as good as the list
     * of places that ask it.
     *
     * {@see RequireTokenCapability} finds the addressed project through a route
     * segment, and a route naming a **new** kind of subject — a mount, a
     * domain, a webhook endpoint — would present a null project. For an
     * organisation-scoped token that reads as "permitted" and the route would
     * ship with no scope check at all, which is this phase's recurring failure
     * shape: a control that is correct everywhere it is called and is not
     * called everywhere.
     *
     * So the route table itself is the assertion. Every `api/v3` route whose
     * capability acts on a project must name a segment the resolver understands.
     */
    public function test_every_project_scoped_api_route_names_a_subject_the_resolver_understands(): void
    {
        $checked = 0;

        foreach (Route::getRoutes()->getRoutes() as $route) {
            $uri = $route->uri();

            if (! str_starts_with($uri, 'api/v3')) {
                continue;
            }

            foreach ($this->capabilitiesOf($route->gatherMiddleware()) as $capability) {
                if ($capability->appliesAtScope() !== Scope::Project) {
                    continue;
                }

                $checked++;

                $names = $route->parameterNames();
                $understood = array_intersect($names, RequireTokenCapability::PROJECT_BEARING_PARAMETERS);

                $this->assertNotSame(
                    [],
                    $understood,
                    "Route [{$uri}] requires [{$capability->value}], which acts on a project, but names none of "
                    .'['.implode(', ', RequireTokenCapability::PROJECT_BEARING_PARAMETERS).'] — so '
                    .'RequireTokenCapability::project() cannot find the project and §8.13.6 token scope '
                    ."would not be enforced on it. Teach that method the new segment.\n"
                    .'Named: ['.implode(', ', $names).'].'
                );
            }
        }

        $this->assertGreaterThan(0, $checked, 'No project-scoped API route was found, so this test proved nothing.');
    }

    /**
     * 🛑 And the **bearer-token** routes with no capability middleware are
     * declared, because those are the ones no middleware can protect.
     *
     * Each carries a written reason, and this test's name says "the declared
     * ones" rather than a number: a name holding the count has to be renamed
     * every time the list grows, and renaming a security test so it passes is
     * a habit worth not starting.
     *
     * §8.5.22's pair is handled in {@see BuildAccess}, where anonymous access
     * is a per-project setting and the scope check lives in the access
     * decision rather than in middleware. §8.19.2's discovery document and
     * §8.19.1's OpenAPI document are the other two: one describes the
     * **credential presenting it** and the other describes the API's shape, so
     * a `token.can:` would mean a narrow token is refused a description of
     * itself, or of the endpoints it may not call — and the operator debugging
     * why that token fails would be refused the answer by the same narrowness.
     * A token route added without a decision about token scope fails here
     * rather than in an incident.
     *
     * 🛑 Only the token pipeline, and the distinction is the one §8.13.6 draws
     * between the two token families. `api/v3` also carries the dashboard's own
     * session-authenticated reads — one API surface, two credential types, as
     * `routes/web.php` records — and those authorise through the framework gate
     * inside the controller (`$request->user()->can(...)`), which is §8.13.1's
     * "exposed only through the framework gate and policy layer". A session has
     * no scope to compare, so sweeping them in here would demand a token
     * control of a credential that is not a token.
     */
    public function test_the_bearer_token_api_routes_with_no_capability_gate_are_the_declared_ones(): void
    {
        $ungated = [];

        foreach (Route::getRoutes()->getRoutes() as $route) {
            $uri = $route->uri();

            if (! str_starts_with($uri, 'api/v3')) {
                continue;
            }

            $middleware = $route->gatherMiddleware();

            $bearer = array_filter(
                $middleware,
                static fn (mixed $entry): bool => is_string($entry)
                    && ($entry === 'api.token' || str_starts_with($entry, 'api.token:')),
            );

            if ($bearer === []) {
                continue;
            }

            if ($this->capabilitiesOf($middleware) === []) {
                $ungated[] = $route->methods()[0].' '.$uri;
            }
        }

        sort($ungated);

        $this->assertSame([
            'GET api/v3',
            'GET api/v3/builds/{build}',
            'GET api/v3/builds/{build}/log',
            'GET api/v3/openapi.json',
        ], $ungated, 'A bearer-token api/v3 route carries no capability gate, and the justified set is '
            ."declared: §8.5.22's build state and log pair, where anonymous access is a per-project "
            .'setting and BuildAccess carries the scope check instead; the discovery document of '
            ."§8.19.2, which describes only the credential presenting it; and §8.19.1's OpenAPI "
            .'document, which describes the API rather than any organisation of it. A new one needs '
            .'the same written reason, here and in the docblock above.');
    }

    // ------------------------------------------------------------------ fixtures

    /**
     * @param  array<int, mixed>  $middleware
     * @return list<Capability>
     */
    private function capabilitiesOf(array $middleware): array
    {
        $found = [];

        foreach ($middleware as $entry) {
            if (! is_string($entry) || ! str_starts_with($entry, 'token.can:')) {
                continue;
            }

            $capability = Capability::tryFrom(substr($entry, strlen('token.can:')));

            if ($capability instanceof Capability) {
                $found[] = $capability;
            }
        }

        return $found;
    }

    private function version(Project $project): ProjectVersion
    {
        $version = new ProjectVersion;
        $version->forceFill([
            'organisation_id' => $this->organisation->id,
            'project_id' => $project->id,
            'slug' => 'latest',
            'kind' => 'channel',
            'language' => 'en',
            'visibility' => 'public',
            'publish_mode' => ProjectVersion::defaultPublishModeFor('channel'),
        ])->save();

        return $version;
    }

    private function build(ProjectVersion $version, Component $component): Build
    {
        $build = new Build;
        $build->forceFill([
            'organisation_id' => $this->organisation->id,
            'project_version_id' => $version->id,
            'component_id' => $component->id,
            'content_key' => bin2hex(random_bytes(32)),
            'state' => 'published',
            'kind' => 'full',
            'started_at' => now(),
            'finished_at' => now(),
        ])->save();

        return $build;
    }

    private function grantOrganisationAdmin(): void
    {
        DB::table('role_assignments')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'subject_type' => 'user',
            'subject_id' => $this->admin->id,
            'scope_type' => 'organisation',
            'scope_id' => $this->organisation->id,
            'role' => Role::OrgAdmin->value,
            'source' => 'manual',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function mint(Scope $scope, ?string $scopeId): string
    {
        $this->context->for($this->organisation->id);

        [, $plaintext] = app(ApiTokens::class)->mint(
            user: $this->admin,
            organisation: $this->organisation,
            name: 'scoped-'.bin2hex(random_bytes(3)),
            capabilities: [Capability::ProjectVersionRollback, Capability::ProjectView],
            scope: $scope,
            scopeId: $scopeId,
        );

        $this->context->forget();

        return (string) $plaintext;
    }

    /**
     * The token row, for the assertions that ask `reaches()` directly.
     *
     * 🛑 Leaves the organisation context **declared**, unlike {@see self::mint()}.
     * A collection-scoped token reads `collection_projects` to answer, which is
     * a tenant-scoped query — in production {@see AuthenticateApiToken}
     * declares the tenant from the credential before any capability middleware
     * runs, so the predicate always has one. Forgetting it here threw §8.2.1's
     * missing-context error, which is the global scope working rather than the
     * predicate being wrong.
     */
    private function mintModel(Scope $scope, ?string $scopeId): ApiToken
    {
        $this->context->for($this->organisation->id);

        [$token] = app(ApiTokens::class)->mint(
            user: $this->admin,
            organisation: $this->organisation,
            name: 'scoped-'.bin2hex(random_bytes(3)),
            capabilities: [Capability::ProjectVersionRollback, Capability::ProjectView],
            scope: $scope,
            scopeId: $scopeId,
        );

        return $token;
    }

    /** @return TestResponse<Response> */
    private function unpin(string $token, Project $project, ProjectVersion $version): TestResponse
    {
        return $this->withToken($token)
            ->deleteJson('/api/v3/projects/'.$project->slug.'/versions/'.$version->slug.'/pin');
    }
}
