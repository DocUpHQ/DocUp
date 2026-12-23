<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Providers;

use App\Auth\OrganisationContext;
use App\Auth\Providers\Bindings;
use App\Auth\Providers\BindingState;
use App\Models\Organisation;
use App\Models\Project;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 🛑 §8.12.3: the binding that bears on a project is the most specific of
 * its type — project over organisation over installation — and a binding of
 * one type never shadows another (RM-197).
 *
 * The review found the resolution in {@see Bindings::forProject()} tested only
 * for types coexisting; nothing showed a same-type project binding displacing
 * an organisation one, or an organisation one an installation one. That is
 * the rule that decides which identity provider a reader of a project meets,
 * so getting it backwards sends a project's readers to its organisation's
 * provider — or the installation's.
 */
final class BindingPrecedenceTest extends TestCase
{
    use DatabaseTransactions;

    private OrganisationContext $context;

    private Bindings $bindings;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();

        $this->context = app(OrganisationContext::class);
        $this->context->spanAllOrganisations();
        $this->bindings = app(Bindings::class);
    }

    protected function tearDown(): void
    {
        $this->context->forget();

        parent::tearDown();
    }

    public function test_the_most_specific_binding_of_each_type_bears_on_a_project(): void
    {
        $organisation = $this->organisation();
        $withItsOwn = $this->project($organisation);
        $withoutItsOwn = $this->project($organisation);
        $elsewhere = $this->project($this->organisation());

        $this->allowlist('installation', null, null, 'the installation');
        $this->allowlist('organisation', $organisation->id, $organisation->id, 'the organisation');
        $this->allowlist('project', $withItsOwn->id, $organisation->id, 'the project');

        $this->assertSame('the project', $this->resolved($withItsOwn, 'ip_allowlist'));
        $this->assertSame('the organisation', $this->resolved($withoutItsOwn, 'ip_allowlist'));
        $this->assertSame('the installation', $this->resolved($elsewhere, 'ip_allowlist'));
    }

    /** One per type, and a binding of another type is not displaced by it. */
    public function test_a_binding_never_shadows_another_type(): void
    {
        $organisation = $this->organisation();
        $project = $this->project($organisation);

        $this->allowlist('project', $project->id, $organisation->id, 'the project');
        $this->bindings->create(
            scopeType: 'installation',
            scopeId: null,
            type: 'password',
            name: 'the installation password',
        );
        DB::table('auth_provider_bindings')->where('type', 'password')->update(['state' => 'active']);

        $rows = $this->rows($project);
        $types = array_map(static fn (array $row): string => (string) $row['type'], $rows);
        sort($types);

        $this->assertSame(['ip_allowlist', 'password'], $types);
        $this->assertSame('the installation password', $this->resolved($project, 'password'));
    }

    // ------------------------------------------------------------------ helpers

    /**
     * 🛑 §8.12.3 (RM-438): only a method in service can hide another. A project
     * that began to set up its own, or had disabled one, lost the working
     * method it was using, and nobody could sign in.
     */
    public function test_a_method_that_serves_nobody_hides_nothing(): void
    {
        $organisation = $this->organisation();

        foreach ([BindingState::Draft, BindingState::Verifying, BindingState::Disabled] as $state) {
            $project = $this->project($organisation);
            $this->allowlist('project', $project->id, $organisation->id, 'not in service', $state);
            DB::table('auth_provider_bindings')->where('scope_type', 'installation')->delete();
            $this->allowlist('installation', null, null, 'the working one');

            $this->assertSame(['the working one'], array_column($this->rows($project), 'name'), $state->value);
        }
    }

    /** 🛑 §8.12.19: a provider that is down keeps its place. Falling back from it is what is forbidden. */
    public function test_a_degraded_method_is_not_fallen_back_from(): void
    {
        $organisation = $this->organisation();
        $project = $this->project($organisation);
        $this->allowlist('installation', null, null, 'the installation');
        $this->allowlist('project', $project->id, $organisation->id, 'down', BindingState::Degraded);

        $this->assertSame(['down'], array_column($this->rows($project), 'name'));
    }

    /** A provider being replaced: the disabled one is not chosen, and two in service are both in force. */
    public function test_two_of_a_type_at_one_scope(): void
    {
        $organisation = $this->organisation();
        $project = $this->project($organisation);
        $old = $this->allowlist('project', $project->id, $organisation->id, 'the old one');
        $this->allowlist('project', $project->id, $organisation->id, 'the new one');

        $this->assertSame(['the old one', 'the new one'], array_column($this->rows($project), 'name'), 'a rule may name either');

        DB::table('auth_provider_bindings')->where('id', $old)->update(['state' => 'disabled']);
        $this->assertSame(['the new one'], array_column($this->rows($project), 'name'));
    }

    /** @param  'installation'|'organisation'|'project'  $scope */
    private function allowlist(string $scope, ?string $scopeId, ?string $organisationId, string $name, BindingState $state = BindingState::Active): string
    {
        $id = $this->bindings->create(
            scopeType: $scope,
            scopeId: $scopeId,
            type: 'ip_allowlist',
            name: $name,
            config: ['ranges' => ['10.0.0.0/8']],
            organisationId: $organisationId,
        );
        DB::table('auth_provider_bindings')->where('id', $id)->update(['state' => $state->value]);

        return $id;
    }

    private function resolved(Project $project, string $type): ?string
    {
        foreach ($this->rows($project) as $row) {
            if ($row['type'] === $type) {
                return (string) $row['name'];
            }
        }

        return null;
    }

    /** @return list<array<string, mixed>> */
    private function rows(Project $project): array
    {
        // A fresh epoch each time: the resolution is cached on it (§10.8).
        return $this->bindings->forProject($project->id, $project->organisation_id, random_int(1, PHP_INT_MAX));
    }

    private function organisation(): Organisation
    {
        return Organisation::query()->create([
            'name' => 'Precedence Co',
            'slug' => 'prec-'.bin2hex(random_bytes(4)),
        ]);
    }

    private function project(Organisation $organisation): Project
    {
        $this->context->for($organisation->id);

        $project = Project::query()->create([
            'slug' => 'prec-'.bin2hex(random_bytes(4)),
            'name' => 'Precedence',
            'visibility' => 'public',
        ]);

        $this->context->spanAllOrganisations();

        return $project;
    }
}
