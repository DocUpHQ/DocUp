<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Auth\AccessLevel;
use App\Auth\ApiTokens;
use App\Auth\Capability;
use App\Auth\OrganisationContext;
use App\Auth\Role;
use App\Collections\MountExposure;
use App\Domains\Domains;
use App\Http\Controllers\Api\Dashboard\OrganisationController;
use App\Models\Component;
use App\Models\ComponentSource;
use App\Models\Domain;
use App\Models\DomainMount;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Models\User;
use App\Serving\RoutingSnapshotLoader;
use App\Serving\SnapshotMount;
use App\Support\Origins;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Support\AbuseCorpus;
use Tests\TestCase;

/**
 * §8.19.1's resource floor, driven the way a provisioning script would drive it.
 *
 * 🛑 **The walk is the test.** Phase 33's exit criterion is a *script*: "creates
 * an organisation, a project, three component sources, publishes artifacts, sets
 * a domain and reads the served page using only the API." Asserting each
 * endpoint in isolation would pass with a surface that cannot be driven end to
 * end — the second call needs the first call's response to know what to address,
 * and a `201` whose body omits the identifier is a resource a script cannot use.
 * So the walk below passes each response into the next request and never reaches
 * into the database for an identifier it should have been handed.
 *
 * 🛑 **One step of the walk is deliberately session-authenticated.** No bearer
 * token may hold `installation.organisation.create` (§8.13.6), so the first step
 * uses the dashboard's own credential — see
 * {@see OrganisationController} for the §1.1
 * amendment that forced on the criterion's "only the API".
 */
final class ResourceApiTest extends TestCase
{
    use DatabaseTransactions;

    private OrganisationContext $context;

    private User $operator;

    protected function setUp(): void
    {
        parent::setUp();

        $this->context = app(OrganisationContext::class);
        $this->context->spanAllOrganisations();

        $this->operator = User::query()->create([
            'name' => 'Operator',
            'email' => 'api-'.bin2hex(random_bytes(4)).'@example.test',
            'password' => 'x',
        ]);

        /*
         * 🛑 `installation_owner` with a NULL `scope_id`, which is what reaches
         * an organisation that does not exist yet. The walk's first call creates
         * the tenant, so a role assignment naming it could not have been written
         * beforehand — this is the shape §12.2 gives the installation owner, and
         * the reason the capability cannot be a token's.
         */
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

    // ------------------------------------------------------- the exit criterion

    /**
     * 🛑 The provisioning walk: organisation → project → repositories →
     * component → **three sources** → version → composition → domain → mount.
     *
     * Every identifier comes out of the previous response.
     */
    public function test_a_script_provisions_an_installation_through_the_api_alone(): void
    {
        $slug = 'walk-'.bin2hex(random_bytes(4));

        $organisation = $this->actingAs($this->operator)
            ->postJson('/api/v3/organisations', ['slug' => $slug, 'name' => 'Walk Co'])
            ->assertCreated()
            ->json('data');

        $this->assertIsArray($organisation);
        $this->assertSame($slug, $organisation['slug']);

        $token = $this->mintFor((string) $organisation['id']);

        // ---- the project

        $project = $this->withToken($token)
            ->postJson('/api/v3/projects', ['slug' => 'handbook', 'name' => 'Handbook'])
            ->assertCreated()
            ->json('data');

        $this->assertIsArray($project);
        $this->assertSame('members', $project['visibility']);

        // ---- three repositories, one component, three sources (§8.7.2)

        $component = $this->withToken($token)
            ->postJson('/api/v3/components', ['key' => 'docs', 'name' => 'Docs'])
            ->assertCreated()
            ->json('data');

        $this->assertIsArray($component);

        $modules = ['guide', 'api', 'glossary'];
        $sources = [];

        foreach ($modules as $index => $module) {
            $repository = $this->withToken($token)
                ->postJson('/api/v3/repositories', [
                    'url' => "https://github.com/walk/{$module}.git",
                    'provider' => 'github',
                ])
                ->assertCreated()
                ->json('data');

            $this->assertIsArray($repository);

            $sources[] = $this->withToken($token)
                ->postJson("/api/v3/components/{$component['id']}/sources", [
                    'repository' => $repository['id'],
                    'module' => $module,
                    'source_path' => "docs/{$module}",
                ])
                ->assertCreated()
                ->json('data');
        }

        $this->assertCount(3, $sources);

        // 🛑 The criterion's own number, asserted in the database rather than
        // from the three 201s: three successful calls that wrote one row each
        // time over the same `(component, module)` would also produce three 201s.
        $this->context->for(Uuid::toBytes((string) $organisation['id']));
        $this->assertSame(3, ComponentSource::query()->count());
        $this->assertSame(
            $modules,
            ComponentSource::query()->orderBy('priority')->pluck('module')->all(),
        );
        $this->context->forget();

        // ---- a version, and the component mounted on it

        $version = $this->withToken($token)
            ->postJson("/api/v3/projects/{$project['id']}/versions", [
                'slug' => 'v1',
                'kind' => 'release',
            ])
            ->assertCreated()
            ->json('data');

        $this->assertIsArray($version);

        /*
         * §8.7.8: "Mounting is not implicitly organisation-wide", and a
         * component no team owns is no exception (B-03). So the
         * script makes a team, joins it and grants the team the component
         * before it mounts it.
         */
        $team = $this->withToken($token)
            ->postJson('/api/v3/teams', ['name' => 'Writers', 'slug' => 'writers'])
            ->assertCreated()
            ->json('data');

        $this->assertIsArray($team);

        $this->withToken($token)
            ->postJson("/api/v3/teams/{$team['id']}/members", ['user_id' => Uuid::toText($this->operator->id)])
            ->assertCreated();

        $this->withToken($token)
            ->postJson("/api/v3/components/{$component['id']}/grants", ['team_id' => $team['id']])
            ->assertCreated();

        $mount = $this->withToken($token)
            ->postJson("/api/v3/projects/{$project['id']}/versions/{$version['id']}/mounts", [
                'component' => $component['id'],
            ])
            ->assertCreated()
            ->json('data');

        $this->assertIsArray($mount);
        $this->assertTrue($mount['is_primary']);
        $this->assertSame('', $mount['mount_path']);

        // ---- the domain, and the project on it

        $created = $this->withToken($token)
            ->postJson('/api/v3/domains', ['host' => "docs.{$slug}.example"])
            ->assertCreated();

        $domain = $created->json('data');
        $this->assertIsArray($domain);

        // 🛑 §8.10.4: added unproven, and the response carries §8.10.8's
        // records so a script has something to publish without a second call.
        $this->assertSame('pending', $domain['state']);
        $this->assertNotSame([], $created->json('dns.records'));

        $domainMount = $this->withToken($token)
            ->postJson("/api/v3/domains/{$domain['id']}/mounts", [
                'project' => $project['id'],
            ])
            ->assertCreated()
            ->json('data');

        $this->assertIsArray($domainMount);

        // 🛑 §8.10.2: the first mount a project gets is canonical, and that
        // is its default subdomain, written as the project was created
        // (RM-253). So a custom domain added afterwards serves, and
        // `is_indexable` is derived from the mode rather than defaulted.
        $this->assertSame('serve', $domainMount['mode']);
        $this->assertFalse($domainMount['is_indexable']);
    }

    // ------------------------------------------- §8.10.2/2's first mount

    /**
     * 🛑 §8.10.2/2 (RM-253): a project created through API v3 answers on
     * `{slug}.{docs apex}` with no other step.
     */
    public function test_a_project_created_through_the_api_answers_on_its_default_subdomain(): void
    {
        [, $token] = $this->tenantWithProject();

        $slug = 'answers-'.bin2hex(random_bytes(3));

        $this->withToken($token)
            ->postJson('/api/v3/projects', ['slug' => $slug, 'name' => 'Answers'])
            ->assertCreated();

        $snapshot = app(RoutingSnapshotLoader::class)->load($this->defaultHost($slug));

        $this->assertTrue($snapshot->servable, 'the host resolves');
        $this->assertSame(
            [[$slug, 'canonical']],
            array_map(static fn (SnapshotMount $mount): array => [$mount->project->slug, $mount->mode], $snapshot->mounts),
        );
    }

    /**
     * A host the project may not have refuses the project: a 422 naming the
     * reason, and nothing created. §8.10.9 keeps a released host from every
     * other organisation for 90 days.
     */
    public function test_a_project_whose_default_subdomain_is_refused_is_not_created(): void
    {
        [, $token] = $this->tenantWithProject();

        $slug = 'refused-'.bin2hex(random_bytes(3));
        $previous = Organisation::query()->create(['name' => 'Previous', 'slug' => 'prev-'.bin2hex(random_bytes(4))]);

        $this->context->for($previous->id);
        $domains = app(Domains::class);
        $domains->release($domains->add($previous->id, $this->defaultHost($slug), 'default_subdomain'));
        $this->context->forget();

        $this->withToken($token)
            ->postJson('/api/v3/projects', ['slug' => $slug, 'name' => 'Refused'])
            ->assertStatus(422)
            ->assertExactJson(['error' => 'domain.tombstoned']);

        $this->assertSame(
            0,
            $this->context->acrossAllOrganisations(static fn (): int => Project::query()->where('slug', $slug)->count()),
        );
    }

    // ------------------------------------------------- §8.20.2's owed refusal

    /**
     * 🛑 A domain mount whose `version_scope` names a preview version is
     * refused with a 422, as the amendment recorded under §17's Phase 32 owes.
     *
     * A preview may not be reached through a custom domain (§8.20.2). That
     * holds by construction — `RoutingSnapshotLoader` omits preview versions
     * from every non-preview host — and the containment is what makes the
     * mount *inert* rather than dangerous. The 422 is still
     * owed, because §10.5's `version_scope` is an **allowlist**: accepting a
     * preview slug stores a mount that silently serves nothing, and an operator
     * reading their own configuration back would see the preview named there.
     */
    /**
     * 🛑 §8.6.9's versioning scheme, settable at creation and readable back.
     *
     * `RoutingSnapshotLoader` selects `projects.versioning_scheme` and five
     * files branch on it, so a project that cannot set it takes the
     * migration's default. Read the Docs has the same three schemes, so a
     * migrating single-version project whose documentation serves at
     * `/install.html` needs the column set, or every one of its URLs would 404
     * behind a `/en/latest/` prefix it never had.
     *
     * Readable as well as writable, because a field a client can send and not
     * read back gives it no way to check the thing landed.
     */
    public function test_a_project_is_created_with_a_versioning_scheme_and_reads_it_back(): void
    {
        [, $token] = $this->tenantWithProject();

        $created = $this->withToken($token)
            ->postJson('/api/v3/projects', [
                'slug' => 'single-'.bin2hex(random_bytes(3)),
                'name' => 'Single',
                'versioning_scheme' => 'single_version',
            ])
            ->assertCreated()
            ->json('data');

        $this->assertIsArray($created);
        $this->assertSame('single_version', $created['versioning_scheme']);

        $this->assertSame(
            'single_version',
            DB::table('projects')->where('slug', $created['slug'])->value('versioning_scheme'),
        );

        $this->assertSame(
            'single_version',
            $this->withToken($token)
                ->getJson('/api/v3/projects/'.$created['id'])
                ->assertOk()
                ->json('data.versioning_scheme'),
        );
    }

    /** 🛑 And the default is the two-segment grammar, not whatever was sent last. */
    public function test_a_project_created_without_a_scheme_takes_the_two_segment_grammar(): void
    {
        [, $token] = $this->tenantWithProject();

        $created = $this->withToken($token)
            ->postJson('/api/v3/projects', [
                'slug' => 'plain-'.bin2hex(random_bytes(3)),
                'name' => 'Plain',
            ])
            ->assertCreated()
            ->json('data');

        $this->assertIsArray($created);
        $this->assertSame('lang_and_version', $created['versioning_scheme']);
    }

    /** An undeclared scheme is a 422, from the enum rather than a string list. */
    public function test_an_undeclared_versioning_scheme_is_refused(): void
    {
        [, $token] = $this->tenantWithProject();

        $this->withToken($token)
            ->postJson('/api/v3/projects', [
                'slug' => 'bad-'.bin2hex(random_bytes(3)),
                'name' => 'Bad',
                'versioning_scheme' => 'single-version',
            ])
            ->assertStatus(422);
    }

    public function test_a_mount_scoped_to_a_preview_version_is_refused_with_422(): void
    {
        [$organisationId, $token, $project] = $this->tenantWithProject();

        $this->context->for($organisationId);
        $preview = $this->version($organisationId, $project, 'pr-41', 'preview');
        $release = $this->version($organisationId, $project, 'v1', 'release');
        $domain = app(Domains::class)->add($organisationId, 'scope-'.bin2hex(random_bytes(4)).'.example');
        $this->context->forget();

        $refused = $this->withToken($token)
            ->postJson('/api/v3/domains/'.$domain->uuid.'/mounts', [
                'project' => $project->slug,
                'version_scope' => [$release->slug, $preview->slug],
            ]);

        $refused->assertStatus(422);
        $this->assertSame('domain.preview_version_not_mountable', $refused->json('error'));

        // 🛑 And nothing was written. A refusal that leaves the row behind is
        // the §8.20.2 failure with a 422 printed over it.
        $this->context->for($organisationId);
        $this->assertSame(0, DomainMount::query()->where('domain_id', $domain->id)->count());
        $this->context->forget();
    }

    /**
     * The other half: a scope naming only real versions is accepted and stored.
     *
     * Without this, a `version_scope` rule that refused everything would pass
     * the test above and break every path-prefix portal in §8.10.1.
     */
    public function test_a_mount_scoped_to_ordinary_versions_is_accepted(): void
    {
        [$organisationId, $token, $project] = $this->tenantWithProject();

        $this->context->for($organisationId);
        $this->version($organisationId, $project, 'v1', 'release');
        $this->version($organisationId, $project, 'v2', 'release');
        $domain = app(Domains::class)->add($organisationId, 'ok-'.bin2hex(random_bytes(4)).'.example');
        $this->context->forget();

        $mount = $this->withToken($token)
            ->postJson('/api/v3/domains/'.$domain->uuid.'/mounts', [
                'project' => $project->slug,
                'version_scope' => ['v1', 'v2'],
            ])
            ->assertCreated()
            ->json('data');

        $this->assertIsArray($mount);
        $this->assertSame(['v1', 'v2'], $mount['version_scope']);
    }

    /**
     * 🛑 A path prefix no request could match is refused. `/api` was stored
     * as sent, and every request below it was a 404 (RM-798, B17-15).
     */
    public function test_a_path_prefix_no_request_could_match_is_refused(): void
    {
        [$organisationId, $token, $project] = $this->tenantWithProject();

        $this->context->for($organisationId);
        $domain = app(Domains::class)->add($organisationId, 'prefix-'.bin2hex(random_bytes(4)).'.example');
        $this->context->forget();

        foreach (['/api', 'api/', 'a//b', '..', 'a/../b', '_', '_/search', '.well-known'] as $prefix) {
            $refused = $this->withToken($token)
                ->postJson('/api/v3/domains/'.$domain->uuid.'/mounts', ['project' => $project->slug, 'path_prefix' => $prefix]);

            $refused->assertStatus(422);
            $this->assertSame('domain.path_prefix_malformed', $refused->json('error'), $prefix);
        }

        $this->withToken($token)
            ->postJson('/api/v3/domains/'.$domain->uuid.'/mounts', ['project' => $project->slug, 'path_prefix' => 'docs/api'])
            ->assertCreated();
    }

    /**
     * 🛑 A project's default address cannot be released or proved through
     * the API, as the dashboard does not list it. A clean-up script deleting
     * every pending domain released them all, and nothing could create them
     * again (RM-798, B17-16).
     */
    public function test_a_default_subdomain_cannot_be_released_or_proved_through_the_api(): void
    {
        [, $token] = $this->tenantWithProject();

        $slug = 'kept-'.bin2hex(random_bytes(3));

        $this->withToken($token)
            ->postJson('/api/v3/projects', ['slug' => $slug, 'name' => 'Kept'])
            ->assertCreated();

        $domain = $this->context->acrossAllOrganisations(
            fn (): Domain => Domain::query()->where('host', $this->defaultHost($slug))->firstOrFail(),
        );

        $this->withToken($token)->deleteJson('/api/v3/domains/'.$domain->uuid)->assertNotFound();
        $this->withToken($token)->postJson('/api/v3/domains/'.$domain->uuid.'/verify')->assertNotFound();

        $this->assertTrue(
            app(RoutingSnapshotLoader::class)->load($this->defaultHost($slug))->servable,
            'the project lost its default address',
        );
    }

    // ------------------------------------------- §8.12.8's write-time refusal

    /**
     * 🛑 C-03: an exposure that would widen the project is refused when it is
     * written, and nothing is stored.
     *
     * §8.12.8: a per-domain "exposure override MUST be permitted only where it
     * narrows, enforced as an intersection and refused at write time
     * otherwise". Accepting it would store `public` on a `members` project and
     * answer 201. The read side's intersection would keep the project closed,
     * so the 201 would be untrue rather than unsafe, and an operator who
     * believed it would have no way to find out.
     */
    public function test_a_mount_exposure_that_would_widen_the_project_is_refused_with_422(): void
    {
        [$organisationId, $token, $project] = $this->tenantWithProject();
        $domain = $this->domainBeside($organisationId, $project, AccessLevel::Members);

        $refused = $this->withToken($token)
            ->postJson('/api/v3/domains/'.$domain->uuid.'/mounts', [
                'project' => $project->slug,
                'exposure' => 'public',
            ]);

        $refused->assertStatus(422);
        $this->assertSame(AbuseCorpus::expect('domain-001'), $refused->json('error'));

        $this->context->for($organisationId);
        $this->assertSame(0, DomainMount::query()->where('domain_id', $domain->id)->count());
        $this->context->forget();
    }

    /**
     * 🛑 Every value that narrows is accepted and reads back, including
     * `authenticated` and `restricted`, which the endpoint's old list refused
     * although §10.5 names both.
     *
     * Without this, a rule that refused every exposure would pass the test
     * above. One hostname per value, so no two of them share an origin.
     */
    public function test_every_exposure_that_narrows_is_accepted_and_read_back(): void
    {
        [$organisationId, $token, $project] = $this->tenantWithProject();

        foreach (MountExposure::VALUES as $exposure) {
            $domain = $this->domainBeside($organisationId, $project, AccessLevel::Public);

            $mount = $this->withToken($token)
                ->postJson('/api/v3/domains/'.$domain->uuid.'/mounts', [
                    'project' => $project->slug,
                    'exposure' => $exposure,
                ])
                ->assertCreated()
                ->json('data');

            $this->assertIsArray($mount);
            $this->assertSame($exposure, $mount['exposure']);
        }
    }

    /**
     * An exposure outside §10.5's vocabulary is a 422 naming it, not a 500.
     *
     * `private` was the endpoint's own word: no lattice value and no member of
     * the column's ENUM, so MySQL's strict mode refused the insert. The case
     * matters because the vocabulary is matched exactly, as the column does.
     */
    public function test_an_exposure_outside_the_vocabulary_is_refused_with_422(): void
    {
        [$organisationId, $token, $project] = $this->tenantWithProject();
        $domain = $this->domainBeside($organisationId, $project, AccessLevel::Public);

        foreach (['private', 'Public'] as $exposure) {
            $refused = $this->withToken($token)
                ->postJson('/api/v3/domains/'.$domain->uuid.'/mounts', [
                    'project' => $project->slug,
                    'exposure' => $exposure,
                ]);

            $refused->assertStatus(422);
            $this->assertSame('domain.exposure_unknown', $refused->json('error'), "[{$exposure}]");
        }

        $this->context->for($organisationId);
        $this->assertSame(0, DomainMount::query()->where('domain_id', $domain->id)->count());
        $this->context->forget();
    }

    // ----------------------------------------------------- the refusal contract

    /**
     * 🛑 Every §8.19.1 refusal is 422 with its **stable identifier**, from one
     * renderer.
     *
     * The alternative was a `catch` in every controller method, which is sixty
     * places for one of them to answer 500 instead — and a 500 is what an
     * operator's script retries. The exception **message** is deliberately not
     * published: service messages carry operator-facing detail (a colliding
     * index name, a hostname another tenant proved) and §8.2.2 does not want
     * that leaving the tenant.
     */
    public function test_a_service_refusal_becomes_a_422_naming_its_identifier(): void
    {
        [$organisationId, $token, $project] = $this->tenantWithProject();

        $refused = $this->withToken($token)
            ->postJson("/api/v3/projects/{$project->slug}/versions", ['slug' => 'Not A Slug']);

        $refused->assertStatus(422);
        $this->assertSame('version.slug_not_normalised', $refused->json('error'));

        /*
         * 🛑 The internal detail is absent. `VersionRefused` carries a message
         * naming what it refused; the body carries the identifier and the
         * catalogue's operator-facing sentence, and nothing else.
         */
        $this->assertArrayNotHasKey('exception', (array) $refused->json());
        $this->assertArrayNotHasKey('trace', (array) $refused->json());
    }

    /** 🛑 §8.2.2: another tenant's row is 404, and so is a malformed reference. */
    public function test_another_tenants_resource_and_a_malformed_reference_are_both_404(): void
    {
        [, $token] = $this->tenantWithProject();
        [$otherId, , $theirProject] = $this->tenantWithProject();

        $this->context->for($otherId);
        $theirComponent = Component::query()->create([
            'key' => 'theirs',
            'name' => 'Theirs',
            'min_access' => 'public',
        ]);
        $this->context->forget();

        foreach ([
            '/api/v3/projects/'.$theirProject->slug,
            '/api/v3/projects/'.Uuid::toText($theirProject->id),
            '/api/v3/components/'.$theirComponent->uuid,
            '/api/v3/components/not-a-uuid-at-all',
            '/api/v3/domains/also-not-one',
        ] as $path) {
            $response = $this->withToken($token)->getJson($path);

            $response->assertNotFound();
            $this->assertSame(
                'not_found',
                $response->json('error'),
                "[{$path}] answered 404 with a different body, so the two cases are distinguishable.",
            );
        }
    }

    // --------------------------------------------------------- §8.10.2's invariant

    /**
     * 🛑 Detaching the canonical mount promotes a successor rather than leaving
     * the project with none.
     *
     * §8.10.2 makes "exactly one canonical mount" true "from the moment a
     * project exists". A project left with two `serve` mounts and no canonical
     * one is reachable on both hostnames, indexable on neither, and emits
     * `rel=canonical` to a mount that is gone — a state no single request would
     * report as wrong.
     */
    public function test_detaching_the_canonical_mount_promotes_the_next_one(): void
    {
        [$organisationId, $token, $project] = $this->tenantWithProject();

        $this->context->for($organisationId);
        $first = app(Domains::class)->add($organisationId, 'first-'.bin2hex(random_bytes(4)).'.example');
        $second = app(Domains::class)->add($organisationId, 'second-'.bin2hex(random_bytes(4)).'.example');
        $this->context->forget();

        $canonical = $this->mountOn($token, $first, $project);
        $serving = $this->mountOn($token, $second, $project);

        $this->assertSame('canonical', $canonical['mode']);
        $this->assertSame('serve', $serving['mode']);

        $this->withToken($token)
            ->deleteJson('/api/v3/domains/'.$first->uuid.'/mounts/'.$canonical['id'])
            ->assertNoContent();

        $this->context->for($organisationId);
        $remaining = DomainMount::query()->where('project_id', $project->id)->get();
        $this->context->forget();

        $this->assertCount(1, $remaining);
        $this->assertSame('canonical', $remaining->first()?->mode);
    }

    /**
     * 🛑 RM-599 (§8.10.2): releasing the domain that holds a project's
     * canonical mount promotes its other mount, as detaching does, and
     * audits both. The foreign key removed the mount, nothing was promoted,
     * and every other address answered noindex.
     */
    public function test_releasing_the_canonical_domain_promotes_the_next_mount(): void
    {
        [$organisationId, $token, $project] = $this->tenantWithProject();

        $this->context->for($organisationId);
        $old = app(Domains::class)->add($organisationId, 'old-'.bin2hex(random_bytes(4)).'.example');
        $new = app(Domains::class)->add($organisationId, 'new-'.bin2hex(random_bytes(4)).'.example');
        $this->context->forget();

        $this->assertSame('canonical', $this->mountOn($token, $old, $project)['mode']);
        $this->mountOn($token, $new, $project);

        $this->context->for($organisationId);
        app(Domains::class)->release($old->refresh());

        $remaining = DomainMount::query()->where('project_id', $project->id)->get();
        $unmounted = DB::table('audit_events')->where('action', 'domain.unmounted')->where('organisation_id', $organisationId)->count();
        $this->context->forget();

        $this->assertCount(1, $remaining);
        $this->assertSame('canonical', $remaining->first()?->mode, '🛑 the project was left with no canonical address');
        $this->assertSame(1, $unmounted, 'the mount the release took was not audited');
    }

    // ------------------------------------------------------------------ fixtures

    /** `{slug}.{docs apex}`, the apex read from the configuration the container exports. */
    private function defaultHost(string $slug): string
    {
        $apex = Origins::normalise((string) config('docup.origins.docs'));

        $this->assertNotSame('', $apex, 'the installation needs a documentation apex');

        return $slug.'.'.$apex;
    }

    /**
     * A tenant, a token that may do everything §8.19.1 asks of one, and a project.
     *
     * @return array{0: string, 1: string, 2: Project}
     */
    private function tenantWithProject(): array
    {
        $this->context->spanAllOrganisations();

        $organisation = Organisation::query()->create([
            'name' => 'Res Co',
            'slug' => 'res-'.bin2hex(random_bytes(4)),
        ]);

        $this->context->for($organisation->id);

        /*
         * A slug unique per tenant, deliberately. Two tenants may legitimately
         * both own a project called `docs` (§8.2.1 scopes the slug to the
         * organisation) — and the first draft of the cross-tenant test used
         * that name for both, so `GET /projects/docs` resolved the caller's OWN
         * project and answered 200. The test was asserting nothing.
         */
        $project = Project::query()->create([
            'slug' => 'docs-'.bin2hex(random_bytes(3)),
            'name' => 'Docs',
        ]);
        $this->context->forget();

        return [$organisation->id, $this->mintFor(Uuid::toText($organisation->id)), $project];
    }

    /**
     * @return array<string, mixed>
     */
    private function mountOn(string $token, Domain $domain, Project $project): array
    {
        /** @var array<string, mixed> $data */
        $data = $this->withToken($token)
            ->postJson('/api/v3/domains/'.$domain->uuid.'/mounts', ['project' => $project->slug])
            ->assertCreated()
            ->json('data');

        return $data;
    }

    /**
     * A fresh hostname in the tenant, with the project set to a visibility
     * first.
     *
     * The visibility is written directly: it is the precondition of the
     * exposure question under test, and §8.12.8's question is the same
     * whichever path set it.
     */
    private function domainBeside(string $organisationId, Project $project, AccessLevel $visibility): Domain
    {
        $this->context->for($organisationId);

        $project->forceFill(['visibility' => $visibility])->save();

        $domain = app(Domains::class)->add($organisationId, 'exposure-'.bin2hex(random_bytes(4)).'.example');

        $this->context->forget();

        return $domain;
    }

    private function version(
        string $organisationId,
        Project $project,
        string $slug,
        string $kind,
    ): ProjectVersion {
        $version = new ProjectVersion;

        /*
         * 🛑 `forceFill`, because a `preview` version has no creation path:
         * {@see \App\Versions\VersionOperations::create()} refuses the kind
         * outright (§8.20.1 gives the pull-request machinery that job). The
         * fixture therefore writes what the machinery would write, which is the
         * only way to get a preview slug in front of the endpoint under test.
         */
        $version->forceFill([
            'organisation_id' => $organisationId,
            'project_id' => $project->id,
            'slug' => $slug,
            'kind' => $kind,
            'language' => 'en',
            'visibility' => 'public',
            'publish_mode' => ProjectVersion::defaultPublishModeFor($kind),
        ])->save();

        return $version;
    }

    /** A token holding every capability §8.19.1's floor needs. */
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
                Capability::OrganisationUpdate,
                Capability::OrganisationRepositoryManage,
                Capability::OrganisationComponentManage,
                Capability::OrganisationTeamManage,
                Capability::OrganisationDomainManage,
                Capability::ProjectView,
                Capability::ProjectCreate,
                Capability::ProjectUpdate,
                Capability::ProjectVisibilityUpdate,
                Capability::ProjectDelete,
                Capability::ProjectVersionPublish,
            ],
        );

        $this->context->forget();

        return (string) $plaintext;
    }
}
