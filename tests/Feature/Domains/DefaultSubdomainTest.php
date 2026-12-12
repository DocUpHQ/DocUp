<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Domains;

use App\Auth\OrganisationContext;
use App\Domains\DefaultSubdomain;
use App\Domains\Domains;
use App\Models\Domain;
use App\Models\DomainMount;
use App\Models\Organisation;
use App\Models\Project;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\DatabaseTransactions;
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

    private function organisation(string $name): Organisation
    {
        return Organisation::query()->create(['name' => $name, 'slug' => strtolower($name).'-'.bin2hex(random_bytes(4))]);
    }

    private function domain(string $host): Domain
    {
        return $this->context->acrossAllOrganisations(static fn (): Domain => Domain::query()->where('host', $host)->firstOrFail());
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
