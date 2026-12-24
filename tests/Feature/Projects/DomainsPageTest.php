<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Projects;

use App\Auth\OrganisationContext;
use App\Auth\Role;
use App\Auth\SessionStamps;
use App\Domains\DomainRejection;
use App\Domains\Domains;
use App\Models\Domain;
use App\Models\DomainMount;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use App\Projects\Projects;
use App\Projects\RefusalWording;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * RM-319 (§17 P48, D2): the addresses a project is served at, in the
 * dashboard.
 *
 * `DashboardWalkTest` adds a domain, proves it and reads a page there. These
 * hold what that walk does not: who is shown what, that a hostname is the
 * organisation's to change and not the project's (§12.2), 404 for everyone
 * else (§8.2.2), §8.13.5's five-minute window on every change, and that every
 * refusal a person can meet has words.
 */
final class DomainsPageTest extends TestCase
{
    use DatabaseTransactions;

    private Organisation $organisation;

    private Project $project;

    private Domain $custom;

    private DomainMount $mount;

    protected function setUp(): void
    {
        parent::setUp();

        $context = app(OrganisationContext::class);
        $context->spanAllOrganisations();

        $this->organisation = Organisation::query()->create([
            'name' => 'Domains Co',
            'slug' => 'domains-'.bin2hex(random_bytes(4)),
        ]);

        $context->for($this->organisation->id);
        $this->project = Project::query()->create(['slug' => 'guide', 'name' => 'Guide', 'visibility' => 'public']);

        // A domain of the organisation's own, added and not yet proved.
        $domains = app(Domains::class);
        $this->custom = $domains->add($this->organisation->id, 'docs.'.$this->organisation->slug.'.example');
        $this->mount = $domains->mount(domain: $this->custom, project: $this->project);

        $context->forget();
    }

    /**
     * Somebody who manages the organisation's domains is shown each address,
     * and the record a waiting domain needs (§8.10.8).
     */
    public function test_a_domain_manager_is_shown_the_addresses_and_the_record_to_publish(): void
    {
        $this->actingAs($this->personWith(Role::OrgAdmin, null));

        $this->get($this->url())->assertOk()->assertInertia(
            fn (AssertableInertia $inertia): AssertableInertia => $inertia
                ->component('Projects/Domains')
                ->where('organisation.slug', $this->organisation->slug)
                ->where('project.slug', 'guide')
                ->where('may', ['manage' => true])
                ->has('addresses', 1)
                ->where('addresses.0.host', $this->custom->host)
                ->where('addresses.0.mount', $this->mount->uuid)
                ->where('addresses.0.domain', $this->custom->uuid)
                ->where('addresses.0.kind', 'custom')
                ->where('addresses.0.state', 'pending')
                ->where('addresses.0.mode', 'canonical')
                ->where('addresses.0.waiting', true)
                ->where('addresses.0.dns.apex', false)
                ->where('addresses.0.dns.required.0.type', 'CNAME')
                ->where('addresses.0.dns.required.0.name', $this->custom->host)
                ->where('addresses.0.dns.alternatives.0.type', 'TXT')
                ->where('addresses.0.dns.alternatives.0.value', (string) $this->custom->verification_token)
                // The API's English notes are not sent: the page words its own.
                ->missing('addresses.0.dns.required.0.note')
                ->where('t.title', __('dashboard.domains.title')),
        );
    }

    /**
     * RM-319: a project's own subdomain is served from the moment it exists:
     * its proof is the installation's apex, and since RM-798 the row is
     * stored proven. The page says what a reader meets, live, and offers no
     * DNS record for it, by the edge's own rule
     * (`RoutingSnapshotLoader::canServe()`).
     */
    public function test_the_projects_own_subdomain_is_shown_live_with_no_record_to_publish(): void
    {
        $own = $this->inContext(fn (): Project => app(Projects::class)->create($this->organisation->id, 'own', 'Own'));

        $row = DB::table('domains')->where('organisation_id', $this->organisation->id)->where('kind', 'default_subdomain')->first();
        $this->assertNotNull($row);
        $this->assertSame('active', $row->state, 'a default subdomain is stored proven (RM-798)');
        $this->assertNotNull($row->verified_at);

        $this->actingAs($this->personWith(Role::OrgAdmin, null));

        $this->get('/o/'.$this->organisation->slug.'/projects/'.$own->slug.'/domains')->assertOk()->assertInertia(
            fn (AssertableInertia $inertia): AssertableInertia => $inertia
                ->has('addresses', 1)
                ->where('addresses.0.kind', 'default_subdomain')
                ->where('addresses.0.state', 'active')
                ->where('addresses.0.serving', true)
                ->where('addresses.0.dns', null),
        );

        // And a domain still waiting for its proof is neither.
        $this->get($this->url())->assertOk()->assertInertia(
            fn (AssertableInertia $inertia): AssertableInertia => $inertia
                ->where('addresses.0.state', 'pending')
                ->where('addresses.0.serving', false),
        );
    }

    /**
     * 🛑 §12.2: a hostname is the organisation's. A project's administrator
     * is shown where the project is served and is not given the record, the
     * form or any route that changes an address (§8.2.2: 404, never 403).
     */
    public function test_a_project_administrator_reads_the_list_and_changes_nothing(): void
    {
        $this->actingAs($this->personWith(Role::ProjectAdmin, $this->project));

        $this->get($this->url())->assertOk()->assertInertia(
            fn (AssertableInertia $inertia): AssertableInertia => $inertia
                ->where('may', ['manage' => false])
                ->has('addresses', 1)
                ->where('addresses.0.host', $this->custom->host)
                ->where('addresses.0.dns', null),
        );

        $this->post($this->url(), ['host' => 'more.example'])->assertNotFound();
        $this->post($this->url('/'.$this->custom->uuid.'/verify'))->assertNotFound();
        $this->delete($this->url('/mounts/'.$this->mount->uuid))->assertNotFound();

        $this->assertSame(1, $this->mounts());
        $this->assertSame(1, $this->domains());
    }

    /** 🛑 §8.2.2: the page does not exist for somebody who may not view the project. */
    public function test_somebody_who_may_not_view_the_project_gets_404(): void
    {
        $other = $this->inContext(fn (): Project => Project::query()->create([
            'slug' => 'sealed', 'name' => 'Sealed', 'visibility' => 'restricted',
        ]));

        $this->actingAs($this->personWith(Role::ProjectReader, $other));

        $this->get($this->url())->assertNotFound();
    }

    /** A hostname DocUp will not take comes back on the field, in words, and nothing is added. */
    public function test_a_refused_hostname_comes_back_in_words_and_adds_nothing(): void
    {
        $this->actingAs($this->personWith(Role::OrgAdmin, null));

        $this->post($this->url(), ['host' => 'not a hostname'])
            ->assertSessionHasErrors(['host' => RefusalWording::domain(DomainRejection::HostMalformed->identifier())]);

        $this->post($this->url(), [])->assertSessionHasErrors(['host']);

        $this->assertSame(1, $this->domains());
        $this->assertSame(1, $this->mounts());
    }

    /**
     * 🛑 At the project's domain limit the hostname is refused and not kept.
     * The domain was added and committed before the mount was refused, so
     * the organisation held a pending domain and a ledger entry for a
     * hostname the page said it had refused (RM-806, B21-17).
     */
    public function test_a_hostname_refused_at_the_domain_limit_is_not_claimed(): void
    {
        $this->actingAs($this->personWith(Role::OrgAdmin, null));
        config(['artifacts.quotas.domains_per_project' => $this->mounts()]);

        $this->post($this->url(), ['host' => 'one-too-many.example.test'])
            ->assertSessionHasErrors(['host' => RefusalWording::domain(DomainRejection::QuotaExceeded->identifier())]);

        $this->assertSame(0, DB::table('domains')->where('host', 'one-too-many.example.test')->count(), 'the refused hostname was kept');
        $this->assertSame(0, DB::table('domain_events')->where('host', 'one-too-many.example.test')->count(), 'the ledger says the refused hostname was claimed');
    }

    /** Asking for a hostname the project already has is refused, and adds no second address. */
    public function test_the_same_hostname_twice_is_refused(): void
    {
        $this->actingAs($this->personWith(Role::OrgAdmin, null));

        $this->post($this->url(), ['host' => $this->custom->host])->assertSessionHasErrors(['host']);

        $this->assertSame(1, $this->domains());
        $this->assertSame(1, $this->mounts());
    }

    /**
     * 🛑 §8.13.5: a change to a domain needs a password typed in the last five
     * minutes. Ten minutes ago is sent to confirm, and nothing changes.
     */
    public function test_every_change_needs_a_password_typed_in_the_last_five_minutes(): void
    {
        $admin = $this->personWith(Role::OrgAdmin, null);
        $tenMinutesAgo = [...SessionStamps::fresh(), SessionStamps::CONFIRMED_AT => now()->subMinutes(10)->getTimestamp()];

        /*
         * To the confirmation page, each one: a refused verify of a domain
         * with no record also redirects back and leaves it pending, so a
         * plain redirect passed with no step-up at all (RM-767, B61-5).
         */
        $this->actingAs($admin)->withSession($tenMinutesAgo)
            ->post($this->url(), ['host' => 'late.'.$this->organisation->slug.'.example'])
            ->assertRedirect(route('password.confirm'));
        $this->actingAs($admin)->withSession($tenMinutesAgo)
            ->post($this->url('/'.$this->custom->uuid.'/verify'))
            ->assertRedirect(route('password.confirm'));
        $this->actingAs($admin)->withSession($tenMinutesAgo)
            ->delete($this->url('/mounts/'.$this->mount->uuid))
            ->assertRedirect(route('password.confirm'));

        $this->assertSame(1, $this->domains());
        $this->assertSame(1, $this->mounts());
        $this->assertSame('pending', $this->custom->refresh()->state);
    }

    /**
     * 🛑 §8.2.2: an address is found only on the project in the address bar.
     * Another project's mount and domain, named under this one, do not exist.
     */
    public function test_an_address_is_found_only_on_its_own_project(): void
    {
        [$theirDomain, $theirMount] = $this->inContext(function (): array {
            $other = Project::query()->create(['slug' => 'other', 'name' => 'Other', 'visibility' => 'public']);
            $domain = app(Domains::class)->add($this->organisation->id, 'other.'.$this->organisation->slug.'.example');

            return [$domain, app(Domains::class)->mount(domain: $domain, project: $other)];
        });

        $this->actingAs($this->personWith(Role::OrgAdmin, null));

        $this->post($this->url('/'.$theirDomain->uuid.'/verify'))->assertNotFound();
        $this->delete($this->url('/mounts/'.$theirMount->uuid))->assertNotFound();
        $this->post($this->url('/not-a-domain/verify'))->assertNotFound();
        $this->delete($this->url('/mounts/not-a-mount'))->assertNotFound();

        $this->assertSame(2, $this->mounts());
    }

    /** Removing an address stops serving the project there and leaves the hostname with the organisation. */
    public function test_removing_an_address_keeps_the_hostname(): void
    {
        $this->actingAs($this->personWith(Role::OrgAdmin, null));

        $this->from($this->url())
            ->delete($this->url('/mounts/'.$this->mount->uuid))
            ->assertRedirect($this->url())
            ->assertSessionHas('status', __('dashboard.domains.removed', ['host' => $this->custom->host]));

        $this->assertSame(0, $this->mounts());
        $this->assertSame(1, $this->domains(), 'the hostname is still the organisation’s');
    }

    /**
     * Every refusal the page words is a refusal DocUp can give, in English
     * and in French alike, and each ends with the identifier the API answers
     * with. A refusal nobody has worded still names its identifier.
     */
    public function test_every_worded_refusal_is_a_real_one_in_both_languages(): void
    {
        $real = array_map(static fn (DomainRejection $case): string => $case->identifier(), DomainRejection::cases());

        foreach (['en', 'fr'] as $locale) {
            app()->setLocale($locale);

            $worded = array_diff(array_keys((array) __('dashboard.domains.refused')), ['other']);
            $this->assertNotEmpty($worded);

            foreach ($worded as $key) {
                $identifier = 'domain.'.substr((string) $key, strlen('domain_'));

                $this->assertContains($identifier, $real, $locale.': '.$key.' words a refusal that does not exist');
                $this->assertStringEndsWith(' ('.$identifier.')', RefusalWording::domain($identifier));
            }
        }

        // What somebody adding a domain by hand meets first.
        foreach ([DomainRejection::HostMalformed, DomainRejection::HostReserved, DomainRejection::HostClaimed, DomainRejection::ProofMissing, DomainRejection::Tombstoned] as $case) {
            foreach (['en', 'fr'] as $locale) {
                app()->setLocale($locale);
                $this->assertStringEndsWith(' ('.$case->identifier().')', RefusalWording::domain($case->identifier()), $locale);
            }
        }

        app()->setLocale('en');
        $this->assertSame(
            __('dashboard.domains.refused.other', ['code' => 'domain.not_a_refusal']),
            RefusalWording::domain('domain.not_a_refusal'),
        );
    }

    private function url(string $path = ''): string
    {
        return '/o/'.$this->organisation->slug.'/projects/guide/domains'.$path;
    }

    private function mounts(): int
    {
        return DB::table('domain_mounts')->where('organisation_id', $this->organisation->id)->count();
    }

    private function domains(): int
    {
        return DB::table('domains')->where('organisation_id', $this->organisation->id)->count();
    }

    /**
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    private function inContext(callable $work): mixed
    {
        $context = app(OrganisationContext::class);
        $context->for($this->organisation->id);

        try {
            return $work();
        } finally {
            $context->forget();
        }
    }

    /** A role on the organisation when no project is given, on that project otherwise. */
    private function personWith(Role $role, ?Project $project): User
    {
        $user = User::factory()->create();

        DB::table('role_assignments')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'subject_type' => 'user',
            'subject_id' => $user->id,
            'role' => $role->value,
            'scope_type' => $project === null ? 'organisation' : 'project',
            'scope_id' => $project === null ? $this->organisation->id : $project->id,
            'source' => 'manual',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $user;
    }
}
