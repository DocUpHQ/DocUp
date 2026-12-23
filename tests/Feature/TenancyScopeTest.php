<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature;

use App\Auth\Exceptions\TenancyContextMissing;
use App\Auth\OrganisationContext;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ReaderIdentity;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Support\AbuseCorpus;
use Tests\TestCase;

/**
 * The §8.2.1 global tenancy scope, and the data-layer half of §8.2.2.
 *
 * §8.2.2 requires cross-tenant access to return **404, never 403**, through the
 * UI, the API and direct identifier access alike. The endpoints are
 * `CrossTenantAccessTest`'s; the mechanism that delivers the rule is here: if
 * a row in another organisation is simply **not visible**, route binding
 * finds nothing and the framework renders 404 without any code choosing to.
 * A 403 would require code that first found the row, and finding it is
 * already the leak.
 */
final class TenancyScopeTest extends TestCase
{
    use DatabaseTransactions;

    private OrganisationContext $context;

    private Organisation $alpha;

    private Organisation $beta;

    protected function setUp(): void
    {
        parent::setUp();

        $this->context = app(OrganisationContext::class);

        // Creating the organisations themselves is installation-wide work:
        // Organisation is the tenancy root and carries no organisation_id.
        $this->context->spanAllOrganisations();

        $this->alpha = Organisation::query()->create([
            'name' => 'Alpha',
            'slug' => 'alpha-'.bin2hex(random_bytes(4)),
        ]);

        $this->beta = Organisation::query()->create([
            'name' => 'Beta',
            'slug' => 'beta-'.bin2hex(random_bytes(4)),
        ]);
    }

    protected function tearDown(): void
    {
        $this->context->forget();

        parent::tearDown();
    }

    /**
     * 🛑 The headline isolation property.
     */
    public function test_a_project_is_invisible_from_another_organisation(): void
    {
        $this->context->for($this->alpha->id);
        Project::query()->create(['slug' => 'docs', 'name' => 'Alpha Docs']);

        $this->context->for($this->beta->id);

        $this->assertSame(0, Project::query()->count(), "beta can see alpha's projects");
    }

    /**
     * 🛑 §8.2.2 "direct identifier access". Knowing the key must not help: the
     * lookup returns nothing, so the caller cannot distinguish "exists but
     * forbidden" from "does not exist".
     */
    public function test_finding_another_organisations_project_by_its_key_returns_nothing(): void
    {
        $this->context->for($this->alpha->id);
        $project = Project::query()->create(['slug' => 'private-docs', 'name' => 'Alpha Private']);
        $knownId = $project->id;

        $this->context->for($this->beta->id);

        $this->assertNull(
            Project::query()->find($knownId),
            'a known key from another organisation resolved; this is the 403-instead-of-404 leak'
        );
    }

    /**
     * 🛑 Fail loud, not open.
     *
     * The dangerous alternative is a scope that returns every row when nobody
     * declared a tenant. This asserts the exception rather than an empty set,
     * because "closed" would present as an inexplicably blank page and get
     * debugged for an hour before anyone suspected tenancy.
     */
    public function test_querying_with_no_declared_context_throws_rather_than_leaking(): void
    {
        $this->context->for($this->alpha->id);
        Project::query()->create(['slug' => 'docs', 'name' => 'Alpha Docs']);

        $this->context->forget();

        $this->expectException(TenancyContextMissing::class);

        Project::query()->count();
    }

    public function test_creating_a_project_with_no_context_throws(): void
    {
        $this->context->forget();

        $this->expectException(TenancyContextMissing::class);

        Project::query()->create(['slug' => 'orphan', 'name' => 'Orphan']);
    }

    /** The tenant is filled from the context rather than from the caller. */
    public function test_the_organisation_is_filled_in_on_create(): void
    {
        $this->context->for($this->beta->id);

        $project = Project::query()->create(['slug' => 'beta-docs', 'name' => 'Beta Docs']);

        $this->assertSame($this->beta->id, $project->organisation_id);
    }

    /**
     * 🛑 A DELIBERATE null is a declaration, and the hook leaves it alone.
     *
     * §8.12.3 scopes a binding at installation, organisation or project level,
     * and an installation-scoped one has no organisation -- so
     * `ReaderProvisioning` writes `organisation_id => null` on purpose, with
     * `ReaderIdentity`'s `#[Tenancy]` attribute saying "the identity inherits
     * that organisation". A `creating` hook that turned that declaration into
     * `require()` would throw, and an installation-scoped binding could not
     * provision a reader at all -- and installation scope is the only one
     * §8.12.4 permits for `ldap`, `mtls` and `header_trust`.
     *
     * `array_key_exists` is what distinguishes the two cases:
     * `forceFill(['organisation_id' => null])` leaves the key present and
     * omitting it does not.
     */
    public function test_a_deliberate_null_organisation_is_left_alone(): void
    {
        // The corpus says what is required, and this is it (RM-772, B71-2).
        $this->assertSame('admitted', AbuseCorpus::expect('provider-030'));

        /*
         * 🛑 `binary: true`, because `subject_hash` is `varbinary(32)` -- the
         * raw digest and not its hex. 64 hex characters are refused with
         * "Data too long", which is the schema being clear about what it
         * holds and worth one line here so the next fixture does not fight
         * it as well.
         */
        $this->context->spanAllOrganisations();

        $identity = new ReaderIdentity;

        $identity->forceFill([
            'id' => Uuid::v7(),
            'organisation_id' => null,
            'binding_id' => $this->installationBinding(),
            'subject_hash' => hash('sha256', 'installation-scoped-reader', binary: true),
            'display_label' => 'Reader',
            'last_seen_at' => now(),
        ])->save();

        $stored = $this->context->acrossAllOrganisations(
            static fn (): ?ReaderIdentity => ReaderIdentity::query()->whereKey($identity->id)->first(),
        );

        $this->assertNotNull($stored, 'the row was not written');
        $this->assertNull($stored->organisation_id, 'the hook overwrote a deliberate null');
    }

    /**
     * 🛑 And an OMISSION still throws, which is the guard's whole purpose.
     *
     * The asymmetry is the point: "there is no tenant" is a statement an
     * installation-scoped caller is entitled to make, and "I forgot to say" is
     * not. A hook that accepted both would let a row be written into no tenant
     * by omission, which is §14's top finding.
     */
    public function test_omitting_the_organisation_while_spanning_all_still_throws(): void
    {
        $this->context->spanAllOrganisations();

        $this->expectException(TenancyContextMissing::class);

        $identity = new ReaderIdentity;

        $identity->forceFill([
            'id' => Uuid::v7(),
            'binding_id' => $this->installationBinding(),
            'subject_hash' => hash('sha256', 'reader-with-no-tenant-named', binary: true),
            'display_label' => 'Reader',
            'last_seen_at' => now(),
        ])->save();
    }

    /**
     * Installation-wide work sees every tenant, which is the whole purpose.
     *
     * 🛑 Narrowed to the two organisations this test created rather than
     * counting the installation. The suite runs under `DatabaseTransactions`
     * against a long-lived database, so an installation-wide count also
     * asserts that nothing was ever left behind in that database -- a
     * property of the fixture, not of the scope. It has failed on one project
     * row a manual API walk had committed, which said nothing about tenancy
     * and cost an afternoon to read.
     *
     * The claim still needs spanning to hold: under either organisation's
     * context the global scope ANDs `organisation_id`, so a scoped query
     * answers with one slug and this assertion fails.
     */
    public function test_spanning_all_organisations_sees_every_project(): void
    {
        $this->context->for($this->alpha->id);
        Project::query()->create(['slug' => 'a', 'name' => 'A']);

        $this->context->for($this->beta->id);
        Project::query()->create(['slug' => 'b', 'name' => 'B']);

        $this->context->spanAllOrganisations();

        $seen = Project::query()
            ->whereIn('organisation_id', [$this->alpha->id, $this->beta->id])
            ->orderBy('slug')
            ->pluck('slug')
            ->all();

        $this->assertSame(['a', 'b'], $seen);
    }

    /**
     * Restoration matters more than it looks: without it one system-wide
     * operation inside a tenant-scoped request would leave the remainder of
     * that request unscoped — a leak introduced by a helper, far from any code
     * that looks like it concerns tenancy.
     */
    public function test_spanning_all_organisations_temporarily_restores_the_previous_tenant(): void
    {
        $this->context->for($this->alpha->id);

        $seen = $this->context->acrossAllOrganisations(function (): bool {
            return app(OrganisationContext::class)->spansAllOrganisations();
        });

        $this->assertTrue($seen, 'the callback did not run with an unscoped context');
        $this->assertSame($this->alpha->id, $this->context->current(), 'the previous tenant was not restored');
        $this->assertFalse($this->context->spansAllOrganisations());
    }

    /**
     * 🛑 §8.2.10: visibility defaults to the strongest level. A project that is
     * public by default leaks on the operator's first mistake, and the default
     * is the setting nobody reviews.
     */
    public function test_a_new_project_is_restricted_until_someone_says_otherwise(): void
    {
        $this->context->for($this->alpha->id);

        $project = Project::query()->create(['slug' => 'fresh', 'name' => 'Fresh']);

        $this->assertSame('restricted', $project->visibility->value);
        $this->assertFalse($project->isPubliclyVisible());
    }

    /** §8.2.9 defaults to inheriting; the surprising state is a project nobody can administer. */
    public function test_a_new_project_inherits_organisation_roles(): void
    {
        $this->context->for($this->alpha->id);

        $project = Project::query()->create(['slug' => 'inherits', 'name' => 'Inherits']);

        $this->assertTrue($project->inherit_organisation_roles);
    }

    /**
     * An installation-scoped binding row, because `reader_identities.binding_id`
     * carries a foreign key with `ON DELETE RESTRICT` -- §8.12.19's "a
     * referenced binding MUST NOT be deletable" as a database constraint. A
     * fabricated id passes every assertion above and fails the insert.
     */
    private function installationBinding(): string
    {
        $id = Uuid::v7();

        DB::table('auth_provider_bindings')->insert([
            'id' => $id,
            'organisation_id' => null,
            'scope_type' => 'installation',
            'scope_id' => null,
            'type' => 'ldap',
            'name' => 'Corporate directory',
            'config' => '{}',
            'state' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $id;
    }
}
