<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Domains;

use App\Auth\OrganisationContext;
use App\Domains\DefaultSubdomain;
use App\Domains\DomainRefused;
use App\Domains\DomainRejection;
use App\Domains\Domains;
use App\Models\Domain;
use App\Models\DomainMount;
use App\Models\Organisation;
use App\Models\Project;
use App\Projects\ProjectRefused;
use App\Projects\ProjectRejection;
use App\Projects\Projects;
use App\Serving\RoutingSnapshotLoader;
use App\Serving\SnapshotMount;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/**
 * §8.10.1: a project is served at `{slug}.{docs apex}` with no DNS of its
 * own. {@see DefaultSubdomain} names that host and mounts the project there
 * once. It declines, rather than guessing, when no apex is configured or
 * another organisation already holds the host.
 */
final class DefaultSubdomainTest extends TestCase
{
    use DatabaseTransactions;

    private OrganisationContext $context;

    private Organisation $organisation;

    private Project $project;

    private DefaultSubdomain $subdomains;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('docup.origins.docs', 'https://Docs.Example.test:8443/');

        $this->context = app(OrganisationContext::class);
        $this->context->spanAllOrganisations();
        $this->organisation = $this->organisation('Acme');
        $this->context->for($this->organisation->id);
        $this->project = Project::query()->create(['slug' => 'guide-'.bin2hex(random_bytes(3)), 'name' => 'Guide']);
        $this->subdomains = app(DefaultSubdomain::class);
    }

    protected function tearDown(): void
    {
        $this->context->forget();

        parent::tearDown();
    }

    public function test_a_project_is_mounted_once_at_its_slug_under_the_docs_apex(): void
    {
        $host = $this->project->slug.'.docs.example.test';
        $this->assertSame($host, $this->subdomains->hostFor($this->project), 'the apex is the origin\'s host, lowercased, without its port or path');

        $mount = $this->subdomains->ensureFor($this->project);

        $this->assertInstanceOf(DomainMount::class, $mount);
        $this->assertSame('canonical', $mount->mode);
        $domain = $this->domain($host);
        $this->assertSame('default_subdomain', $domain->kind);
        $this->assertSame($domain->id, $mount->domain_id);

        $again = $this->subdomains->ensureFor($this->project);

        $this->assertSame($mount->id, $again?->id, 'the project\'s canonical mount, not a second one');
        $this->assertSame(1, $this->rowsIn(Domain::query()->where('host', $host)));
        $this->assertSame(1, $this->rowsIn(DomainMount::query()->where('project_id', $this->project->id)));
    }

    /** A host the organisation already holds, unmounted, is used rather than added again. */
    public function test_a_host_the_organisation_already_holds_is_reused(): void
    {
        $host = (string) $this->subdomains->hostFor($this->project);
        $held = app(Domains::class)->add($this->organisation->id, $host, 'default_subdomain');

        $mount = $this->subdomains->ensureFor($this->project);

        $this->assertSame($held->id, $mount?->domain_id);
        $this->assertSame(1, $this->rowsIn(Domain::query()->where('host', $host)));
    }

    /**
     * 🛑 §8.10.20: one hostname is one origin, so a host another organisation
     * holds is never mounted into. The project gets no default subdomain,
     * which an operator can see, rather than a mount on someone else's host.
     */
    public function test_a_host_another_organisation_holds_is_left_alone(): void
    {
        $host = (string) $this->subdomains->hostFor($this->project);
        $other = $this->organisation('Elsewhere');
        $this->context->for($other->id);
        app(Domains::class)->add($other->id, $host, 'default_subdomain');
        $this->context->for($this->organisation->id);

        $this->assertNull($this->subdomains->ensureFor($this->project));
        $this->assertSame(0, $this->rowsIn(DomainMount::query()->where('project_id', $this->project->id)));
    }

    /**
     * 🛑 A default subdomain is stored proven, so the unique index on the
     * proven host holds it for one organisation (RM-798, B17-14).
     */
    public function test_a_default_subdomain_is_stored_proven(): void
    {
        $mount = $this->subdomains->ensureFor($this->project);
        $this->assertInstanceOf(DomainMount::class, $mount);

        /** @var object{state: string, verified_at: string|null, claimed_host: string|null} $row */
        $row = DB::table('domains')->where('id', $mount->domain_id)->first(['state', 'verified_at', 'claimed_host']);

        $this->assertSame('active', $row->state);
        $this->assertNotNull($row->verified_at);
        $this->assertSame($this->subdomains->hostFor($this->project), $row->claimed_host);
    }

    /**
     * 🛑 Two organisations creating a project with the same short name at
     * once: the second finds no holder, and another organisation's row
     * lands before its own insert. Its project gets no mount, rather than a
     * second row for one hostname that serving would pick between (RM-798,
     * B17-14).
     */
    public function test_a_holder_that_commits_between_the_read_and_the_insert_leaves_no_mount(): void
    {
        $host = (string) $this->subdomains->hostFor($this->project);
        $other = $this->organisation('Racer');
        $raced = false;

        Event::listen('eloquent.creating: '.Domain::class, function (Domain $domain) use ($host, $other, &$raced): void {
            if ($raced || $domain->host !== $host) {
                return;
            }

            $raced = true;
            $this->context->for($other->id);
            app(Domains::class)->add($other->id, $host, 'default_subdomain');
            $this->context->for($this->organisation->id);
        });

        $this->assertNull($this->subdomains->ensureFor($this->project));
        $this->assertTrue($raced, 'the premise: the other organisation inserted first');
        $this->assertSame(0, $this->rowsIn(DomainMount::query()->where('project_id', $this->project->id)));
    }

    /** With no docs apex there is no host to name, and nothing is written. */
    public function test_no_docs_apex_names_no_host(): void
    {
        foreach ([null, '', '   ', 'https://', '.'] as $configured) {
            config()->set('docup.origins.docs', $configured);
            $case = (string) json_encode($configured);

            $this->assertNull($this->subdomains->hostFor($this->project), $case);
            $this->assertNull($this->subdomains->ensureFor($this->project), $case);
        }

        $this->assertSame(0, $this->rowsIn(DomainMount::query()->where('project_id', $this->project->id)));
    }

    // ------------------------------------------- §8.10.2/2 at creation

    /**
     * 🛑 §8.10.2/2: "from the moment a project exists" (RM-253). The project
     * and its host are written in one transaction, so the routing snapshot
     * finds the project at `{slug}.{apex}` with no other step.
     */
    public function test_a_created_project_answers_on_its_default_subdomain(): void
    {
        $slug = 'made-'.bin2hex(random_bytes(3));

        app(Projects::class)->create($this->organisation->id, $slug, 'Made');

        $snapshot = app(RoutingSnapshotLoader::class)->load($slug.'.docs.example.test');

        $this->assertTrue($snapshot->servable, 'the host resolves');
        $this->assertSame(
            [[$slug, 'canonical']],
            array_map(static fn (SnapshotMount $mount): array => [$mount->project->slug, $mount->mode], $snapshot->mounts),
        );
        $this->assertSame('default_subdomain', $this->domain($slug.'.docs.example.test')->kind);
    }

    /**
     * 🛑 A refused host refuses the project, in the same transaction. A host
     * another organisation released is kept from everyone else for §8.10.9's
     * 90 days, and a project created without its host would have no URL.
     */
    public function test_a_refused_default_subdomain_creates_no_project(): void
    {
        $slug = 'gone-'.bin2hex(random_bytes(3));
        $previous = $this->organisation('Previous');

        $this->context->for($previous->id);
        $domains = app(Domains::class);
        $domains->release($domains->add($previous->id, $slug.'.docs.example.test', 'default_subdomain'));
        $this->context->for($this->organisation->id);

        try {
            app(Projects::class)->create($this->organisation->id, $slug, 'Gone');
            $this->fail('a project was created on a host another organisation released');
        } catch (DomainRefused $refused) {
            $this->assertSame(DomainRejection::Tombstoned, $refused->rejection);
        }

        $this->assertSame(0, $this->rowsIn(Project::query()->where('slug', $slug)));
    }

    /**
     * {@see DefaultSubdomain::ensureFor()} declines a host another
     * organisation holds, and the project is still created: the slug is this
     * organisation's to use, and the host is not.
     */
    public function test_a_project_whose_host_another_organisation_holds_is_created_without_it(): void
    {
        $slug = 'held-'.bin2hex(random_bytes(3));
        $holder = $this->organisation('Holder');

        $this->context->for($holder->id);
        $theirs = app(Projects::class)->create($holder->id, $slug, 'Theirs');
        $this->context->for($this->organisation->id);

        $ours = app(Projects::class)->create($this->organisation->id, $slug, 'Ours');

        $this->assertSame(0, $this->rowsIn(DomainMount::query()->where('project_id', $ours->id)));
        $this->assertSame(1, $this->rowsIn(DomainMount::query()->where('project_id', $theirs->id)));
        $this->assertSame(1, $this->rowsIn(Domain::query()->where('host', $slug.'.docs.example.test')));
    }

    /**
     * A caller that gives the project its first mount itself says so, and
     * no host is written: a Read the Docs subproject's first mount is under
     * its superproject's host (§8.21.2).
     */
    public function test_a_caller_that_mounts_the_project_itself_gets_no_default_subdomain(): void
    {
        $slug = 'member-'.bin2hex(random_bytes(3));

        $project = app(Projects::class)->create($this->organisation->id, $slug, 'Member', defaultSubdomain: false);

        $this->assertSame(0, $this->rowsIn(DomainMount::query()->where('project_id', $project->id)));
        $this->assertSame(0, $this->rowsIn(Domain::query()->where('host', $slug.'.docs.example.test')));
    }

    private function organisation(string $name): Organisation
    {
        return Organisation::query()->create(['name' => $name, 'slug' => strtolower($name).'-'.bin2hex(random_bytes(4))]);
    }

    private function domain(string $host): Domain
    {
        return $this->context->acrossAllOrganisations(static fn (): Domain => Domain::query()->where('host', $host)->firstOrFail());
    }

    /**
     * 🛑 RM-45 (B-22, §8.8.10): the projects-per-organisation quota exists,
     * and a deleted project gives its slot back.
     */
    public function test_the_projects_per_organisation_quota_refuses_one_project_more(): void
    {
        $projects = app(Projects::class);
        $live = Project::query()->where('organisation_id', $this->organisation->id)->count();
        config()->set('artifacts.quotas.projects_per_organisation', $live + 1);

        $made = $projects->create($this->organisation->id, 'quota-'.bin2hex(random_bytes(3)), 'Within', defaultSubdomain: false);

        try {
            $projects->create($this->organisation->id, 'quota-'.bin2hex(random_bytes(3)), 'Over', defaultSubdomain: false);
            $this->fail('a project past the quota was created');
        } catch (ProjectRefused $refused) {
            $this->assertSame(ProjectRejection::QuotaExceeded, $refused->rejection);
            $this->assertSame('project.quota_exceeded', $refused->identifier());
        }

        // A soft-deleted project holds no slot.
        $made->delete();
        $projects->create($this->organisation->id, 'quota-'.bin2hex(random_bytes(3)), 'Freed', defaultSubdomain: false);

        // The control: unlimited by default.
        config()->set('artifacts.quotas.projects_per_organisation', null);
        $projects->create($this->organisation->id, 'quota-'.bin2hex(random_bytes(3)), 'Unbounded', defaultSubdomain: false);
        $this->assertSame($live + 2, Project::query()->where('organisation_id', $this->organisation->id)->count());
    }

    /**
     * Counted across every organisation, because the rows that matter here
     * may belong to one the current context cannot see.
     *
     * @param  Builder<covariant Model>  $query
     */
    private function rowsIn(Builder $query): int
    {
        return $this->context->acrossAllOrganisations(static fn (): int => $query->count());
    }
}
