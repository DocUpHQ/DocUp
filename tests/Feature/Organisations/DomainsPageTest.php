<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Organisations;

use App\Auth\Capability;
use App\Auth\OrganisationContext;
use App\Auth\Role;
use App\Auth\SessionStamps;
use App\Domains\AgreeingResolvers;
use App\Domains\DnsInstructions;
use App\Domains\Domains;
use App\Domains\DomainVerifier;
use App\Models\Domain;
use App\Models\DomainTombstone;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use App\Projects\RefusalWording;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Testing\AssertableInertia;
use Tests\Support\FakeDnsRecords;
use Tests\TestCase;

/**
 * The organisation's domains in the dashboard (§8.10, §17 P48 D3; RM-320).
 *
 * Read with `organisation.view`, changed with `organisation.domain.manage`
 * in §8.13.5's five-minute window, as the API splits them. These hold that
 * split, 404 for everyone else (§8.2.2), the tombstone on release (§8.10.9),
 * and that the list names no project the reader may not open.
 */
final class DomainsPageTest extends TestCase
{
    use DatabaseTransactions;

    private Organisation $organisation;

    private Domain $domain;

    protected function setUp(): void
    {
        parent::setUp();

        $context = app(OrganisationContext::class);
        $context->spanAllOrganisations();
        $this->organisation = Organisation::query()->create(['name' => 'Domains Co', 'slug' => 'domains-'.bin2hex(random_bytes(4))]);
        $context->for($this->organisation->id);
        $this->domain = app(Domains::class)->add($this->organisation->id, 'docs-'.bin2hex(random_bytes(3)).'.example.com');
        $context->forget();
    }

    /** A member sees the domains, and no record to publish and no change. */
    public function test_a_member_reads_the_domains_and_changes_nothing(): void
    {
        $member = $this->personWith(Role::OrgMember);

        $this->actingAs($member)->get($this->url())->assertOk()->assertInertia(
            fn (AssertableInertia $page): AssertableInertia => $page
                ->component('Organisations/Domains')
                ->has('domains', 1)
                ->where('domains.0.host', $this->domain->host)
                ->where('domains.0.state', 'pending')
                ->where('domains.0.dns', null)
                ->where('may', ['manage' => false])
                ->where('t.intro', fn (string $intro): bool => str_contains($intro, 'Domains Co')),
        );

        $this->actingAs($member)->post($this->url(), ['host' => 'other.example.com'])->assertNotFound();
        $this->actingAs($member)->delete($this->url('/'.$this->domain->uuid))->assertNotFound();
        $this->assertTrue(Domain::query()->withoutGlobalScopes()->whereKey($this->domain->id)->exists());
    }

    /** 🛑 §8.2.2: somebody from elsewhere is told none of it exists. */
    public function test_an_outsider_is_told_nothing_exists(): void
    {
        $outsider = User::factory()->create();

        $this->actingAs($outsider)->get($this->url())->assertNotFound();
        $this->actingAs($outsider)->post($this->url('/'.$this->domain->uuid.'/verify'))->assertNotFound();
    }

    /**
     * A manager sees the record a waiting domain needs, adds a domain, and
     * gives one up into a tombstone only this organisation may reclaim from.
     */
    public function test_a_manager_adds_and_gives_up_a_domain(): void
    {
        $admin = $this->personWith(Role::OrgAdmin);

        $this->actingAs($admin)->get($this->url())->assertInertia(
            fn (AssertableInertia $page): AssertableInertia => $page
                ->where('may', ['manage' => true])
                ->where('domains.0.dns.required.0.name', $this->domain->host)
                ->where('domains.0.waiting', true)
                ->where('t.release_question', fn (string $question): bool => str_contains($question, ':host') && ! str_contains($question, ':days')),
        );

        $this->actingAs($admin)->from($this->url())->post($this->url(), ['host' => 'Manual.Example.ORG'])
            ->assertRedirect($this->url())
            ->assertSessionHas('status');
        $added = Domain::query()->withoutGlobalScopes()->where('host', 'manual.example.org')->sole();
        $this->assertSame($this->organisation->id, $added->organisation_id);
        $this->assertSame(0, $added->mounts()->count(), 'added to the organisation, attached to no project');

        // Proved, as a domain that once served is: only that is held back (RM-499).
        $added->forceFill(['verified_at' => now(), 'state' => 'active'])->save();

        $this->actingAs($admin)->from($this->url())->delete($this->url('/'.$added->uuid))
            ->assertRedirect($this->url())
            ->assertSessionHas('status');

        $this->assertFalse(Domain::query()->withoutGlobalScopes()->where('host', 'manual.example.org')->exists());
        $this->assertSame(
            $this->organisation->id,
            DomainTombstone::query()->withoutGlobalScopes()->where('host', 'manual.example.org')->value('organisation_id'),
            '🛑 §8.10.9: released into a tombstone naming the organisation that may reclaim',
        );
    }

    /**
     * 🛑 §8.2.2: another organisation's domain, sent to this organisation's
     * URL by its own administrator, is 404 and untouched. Tenant scoping
     * refuses it today; nothing here would have noticed it stop (RM-771,
     * B60-10).
     */
    public function test_another_organisations_domain_is_not_found_here(): void
    {
        $context = app(OrganisationContext::class);
        $context->spanAllOrganisations();
        $other = Organisation::query()->create(['name' => 'Elsewhere', 'slug' => 'elsewhere-'.bin2hex(random_bytes(4))]);
        $context->for($other->id);
        $theirs = app(Domains::class)->add($other->id, 'theirs-'.bin2hex(random_bytes(3)).'.example.com');
        $context->forget();

        $admin = $this->personWith(Role::OrgAdmin);

        $this->actingAs($admin)->delete($this->url('/'.$theirs->uuid))->assertNotFound();
        $this->actingAs($admin)->post($this->url('/'.$theirs->uuid.'/verify'))->assertNotFound();

        $row = Domain::query()->withoutGlobalScopes()->whereKey($theirs->id)->sole();
        $this->assertSame($other->id, $row->organisation_id);
        $this->assertSame($theirs->state, $row->state, 'unchanged');
        $this->assertFalse(DomainTombstone::query()->withoutGlobalScopes()->where('host', $theirs->host)->exists());
    }

    /**
     * 🛑 RM-499: a hostname nobody proved leaves no tombstone, so another
     * organisation that does own it can add it and prove it at once.
     */
    public function test_an_unproven_hostname_is_released_without_a_hold(): void
    {
        $admin = $this->personWith(Role::OrgAdmin);
        $host = $this->domain->host;

        $this->actingAs($admin)->from($this->url())->delete($this->url('/'.$this->domain->uuid))
            ->assertRedirect($this->url())
            ->assertSessionHas('status', __('dashboard.org_domains.released_unproven', ['host' => $host]));

        $this->assertFalse(DomainTombstone::query()->withoutGlobalScopes()->where('host', $host)->exists());

        $context = app(OrganisationContext::class);
        $context->spanAllOrganisations();
        $owner = Organisation::query()->create(['name' => 'Real owner', 'slug' => 'owner-'.bin2hex(random_bytes(4))]);
        $context->for($owner->id);
        $this->assertSame($host, app(Domains::class)->add($owner->id, $host)->host, 'the real owner can add it');
        $context->forget();
    }

    /** A refused hostname and a missing DNS record are both said in words. */
    public function test_refusals_are_worded(): void
    {
        $admin = $this->personWith(Role::OrgAdmin);

        $this->actingAs($admin)->from($this->url())->post($this->url(), ['host' => 'not a hostname'])
            ->assertSessionHasErrors(['host' => RefusalWording::domain('domain.host_malformed')]);

        $this->dnsAnswers(withTheRecord: false);

        $this->actingAs($admin)->from($this->url())->post($this->url('/'.$this->domain->uuid.'/verify'))
            ->assertSessionHasErrors(['verify' => RefusalWording::domain('domain.proof_missing')]);
    }

    /** "Check DNS now" proves a domain whose record is published. */
    public function test_checking_dns_proves_a_domain_whose_record_is_published(): void
    {
        $this->dnsAnswers(withTheRecord: true);

        $this->actingAs($this->personWith(Role::OrgAdmin))->from($this->url())
            ->post($this->url('/'.$this->domain->uuid.'/verify'))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status', __('dashboard.org_domains.verified', ['host' => $this->domain->host]));

        $this->assertNotSame('pending', $this->domain->refresh()->state);
    }

    /**
     * 🛑 The address DocUp gives a project is not the organisation's to give
     * up: it answers 404, as a domain of another organisation does.
     */
    public function test_the_address_docup_gives_a_project_cannot_be_given_up(): void
    {
        $admin = $this->personWith(Role::OrgAdmin);
        $given = Domain::query()->withoutGlobalScopes()->whereKey($this->domain->id)->sole();
        $given->forceFill(['kind' => 'default_subdomain'])->save();

        $this->actingAs($admin)->delete($this->url('/'.$given->uuid))->assertNotFound();
        $this->actingAs($admin)->post($this->url('/'.$given->uuid.'/verify'))->assertNotFound();
        $this->assertTrue(Domain::query()->withoutGlobalScopes()->whereKey($given->id)->exists());
    }

    /**
     * RM-343: the address DocUp gives a project is served from the moment it
     * exists, so it reads as live, with no record to add. Its row stays
     * `pending` underneath; shown raw, the page sent an owner looking for a
     * DNS record that does not exist.
     */
    public function test_the_address_docup_gives_a_project_reads_as_live(): void
    {
        $admin = $this->personWith(Role::OrgAdmin);
        $given = Domain::query()->withoutGlobalScopes()->whereKey($this->domain->id)->sole();
        $given->forceFill(['kind' => 'default_subdomain'])->save();
        $this->assertSame('pending', $given->refresh()->state);

        $this->actingAs($admin)->get($this->url())->assertOk()->assertInertia(
            fn (AssertableInertia $page): AssertableInertia => $page
                ->where('domains.0.state', 'active')
                ->where('domains.0.dns', null)
                ->where('domains.0.waiting', false),
        );
    }

    /**
     * RM-343 note 4: a proved domain's records stay to hand, because DocUp
     * re-checks them daily (§8.10.6); only the panel under the list goes.
     */
    public function test_a_proved_domain_keeps_its_records_to_hand(): void
    {
        $admin = $this->personWith(Role::OrgAdmin);
        Domain::query()->withoutGlobalScopes()->whereKey($this->domain->id)->sole()
            ->forceFill(['state' => 'active', 'verified_at' => now()])->save();

        $this->actingAs($admin)->get($this->url())->assertOk()->assertInertia(
            fn (AssertableInertia $page): AssertableInertia => $page
                ->where('domains.0.state', 'active')
                ->where('domains.0.waiting', false)
                ->where('domains.0.dns.required.0.name', $this->domain->host),
        );
    }

    /** 🛑 A project the reader may not open is not named beside its domain (§8.2.2). */
    public function test_a_project_the_reader_cannot_open_is_not_named(): void
    {
        $member = $this->personWith(Role::OrgMember);
        $project = $this->project();
        $context = app(OrganisationContext::class);
        $context->for($this->organisation->id);
        app(Domains::class)->mount(domain: $this->domain, project: $project);
        $context->forget();

        $this->actingAs($member)->get($this->url())->assertInertia(
            fn (AssertableInertia $page): AssertableInertia => $page->where('domains.0.projects', [['slug' => $project->slug, 'name' => $project->name]]),
        );

        /*
         * Every role that opens this page today may also open every project
         * in it, so the case is reached by refusing `project.view` at the
         * gate: whatever rule refuses it later, the page asks the gate.
         */
        Gate::before(static fn (User $user, string $ability): ?bool => $ability === Capability::ProjectView->value ? false : null);

        $this->actingAs($member)->get($this->url())->assertInertia(
            fn (AssertableInertia $page): AssertableInertia => $page->where('domains.0.projects', []),
        );
    }

    /**
     * The refusal states the configured hold. With 365 days it said "less than
     * 90 days ago", and told a person to expect the hostname back too soon
     * (RM-784, B38-6).
     */
    public function test_a_tombstoned_refusal_states_the_configured_hold(): void
    {
        config(['retention.classes.domain_tombstones.days' => 365]);

        $sentence = RefusalWording::domain('domain.tombstoned');

        $this->assertStringContainsString('less than 365 days ago', $sentence);
        $this->assertStringNotContainsString('90', $sentence);
    }

    /** 🛑 §8.13.5: a change needs a password typed in the last five minutes. */
    public function test_every_change_needs_a_recent_password(): void
    {
        $admin = $this->personWith(Role::OrgAdmin);
        $stale = [...SessionStamps::fresh(), SessionStamps::CONFIRMED_AT => now()->subMinutes(10)->getTimestamp()];

        $this->actingAs($admin)->withSession($stale)->post($this->url(), ['host' => 'late.example.com'])->assertRedirect();
        $this->actingAs($admin)->withSession($stale)->delete($this->url('/'.$this->domain->uuid))->assertRedirect();
        $this->actingAs($admin)->withSession($stale)->get($this->url())->assertOk();

        $this->assertFalse(Domain::query()->withoutGlobalScopes()->where('host', 'late.example.com')->exists());
        $this->assertTrue(Domain::query()->withoutGlobalScopes()->whereKey($this->domain->id)->exists());
    }

    private function url(string $path = ''): string
    {
        return '/o/'.$this->organisation->slug.'/domains'.$path;
    }

    /** A project of the organisation's, with the default visibility. */
    private function project(): Project
    {
        $context = app(OrganisationContext::class);
        $context->for($this->organisation->id);
        $project = Project::query()->create(['slug' => 'handbook-'.bin2hex(random_bytes(3)), 'name' => 'Handbook']);
        $context->forget();

        return $project;
    }

    /** Two DNS servers that agree, with or without the record the domain needs. */
    private function dnsAnswers(bool $withTheRecord): void
    {
        $apex = config('docup.origins.docs');
        $apex = is_string($apex) && $apex !== '' ? $apex : 'docup-docs.test';
        $record = DnsInstructions::for($this->domain, $apex)->records[0];

        $resolvers = [];

        foreach (['alpha', 'beta'] as $label) {
            $fake = new FakeDnsRecords($label);
            $resolvers[] = ! $withTheRecord ? $fake : ($record['type'] === 'TXT'
                ? $fake->withTxt($record['name'], [$record['value']])
                : $fake->withCname($record['name'], $record['value']));
        }

        $this->app->bind(
            DomainVerifier::class,
            static fn (): DomainVerifier => new DomainVerifier(new AgreeingResolvers($resolvers), $apex),
        );
    }

    private function personWith(Role $role): User
    {
        $user = User::factory()->create();

        DB::table('role_assignments')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'subject_type' => 'user',
            'subject_id' => $user->id,
            'role' => $role->value,
            'scope_type' => 'organisation',
            'scope_id' => $this->organisation->id,
            'source' => 'manual',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $user;
    }
}
