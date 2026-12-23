<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Organisations;

use App\Audit\ActorType;
use App\Audit\Audit;
use App\Auth\OrganisationContext;
use App\Auth\Role;
use App\Http\Controllers\Organisations\AuditLogController;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * The organisation's audit log in the dashboard (§8.22.5, §17 P48 D3; RM-320).
 *
 * It reads the chain the API's `audit-events` reads, for the capability that
 * endpoint asks (§8.19.1). These hold who may read it (§8.2.2), that one
 * organisation never sees another's chain, and that the filters and the
 * paging find exactly what they say.
 */
final class AuditLogPageTest extends TestCase
{
    use DatabaseTransactions;

    private Organisation $organisation;

    private Organisation $other;

    protected function setUp(): void
    {
        parent::setUp();

        app(OrganisationContext::class)->spanAllOrganisations();

        $this->organisation = Organisation::query()->create(['name' => 'Audit Co', 'slug' => 'audit-'.bin2hex(random_bytes(4))]);
        $this->other = Organisation::query()->create(['name' => 'Other Co', 'slug' => 'other-'.bin2hex(random_bytes(4))]);

        app(OrganisationContext::class)->forget();
    }

    /**
     * Newest first, with who did it by name, and nothing from another
     * organisation's chain.
     */
    public function test_an_administrator_reads_the_organisations_own_chain_newest_first(): void
    {
        $admin = $this->personWith(Role::OrgAdmin);
        $this->event('token.minted', $admin->id, ['capabilities' => ['project.view']]);
        $this->event('project.created', null);
        $this->event('secret.other_chain', null, [], $this->other);

        $this->actingAs($admin)->get($this->url())->assertOk()->assertInertia(
            fn (AssertableInertia $page): AssertableInertia => $page
                ->component('Organisations/AuditLog')
                ->has('events', 2)
                ->where('events.0.action', 'project.created')
                ->where('events.0.actor_type', 'system')
                ->where('events.0.actor', null)
                ->where('events.1.action', 'token.minted')
                ->where('events.1.actor_type', 'user')
                ->where('events.1.actor', $admin->name)
                ->where('events.1.payload', fn (string $json): bool => str_contains($json, 'project.view'))
                ->where('older', null)
                ->where('paged', false)
                ->where('t.title', __('dashboard.audit_log.title')),
        );
    }

    /**
     * 🛑 §8.2.2: an auditor reads it; a member, a project administrator
     * (whose `audit.read` is their project's) and somebody from elsewhere
     * are told it does not exist.
     */
    public function test_only_somebody_who_reads_the_organisations_log_is_shown_it(): void
    {
        $this->actingAs($this->personWith(Role::OrgAuditor))->get($this->url())->assertOk();

        $this->actingAs($this->personWith(Role::OrgMember))->get($this->url())->assertNotFound();

        $context = app(OrganisationContext::class);
        $context->for($this->organisation->id);
        $project = Project::query()->create(['slug' => 'guide', 'name' => 'Guide', 'visibility' => 'members']);
        $context->forget();
        $this->actingAs($this->personWith(Role::ProjectAdmin, $project))->get($this->url())->assertNotFound();

        $this->actingAs(User::factory()->create())->get($this->url())->assertNotFound();
    }

    /**
     * An action finds itself and everything under it, and nothing that only
     * starts with the same letters. `_` is a letter, not a wildcard. Days are
     * inclusive at both ends.
     */
    public function test_the_filters_find_exactly_what_they_say(): void
    {
        $admin = $this->personWith(Role::OrgAdmin);
        $this->event('token.minted', null);
        $this->event('token.revoked', null);
        $this->event('tokenish.thing', null);
        $this->event('role_assign.granted', null);
        $this->event('roleXassign.granted', null);

        $this->assertSame(['token.revoked', 'token.minted'], $this->actions($admin, ['action' => 'token']));
        $this->assertSame(['token.minted'], $this->actions($admin, ['action' => 'token.minted']));
        $this->assertSame(['role_assign.granted'], $this->actions($admin, ['action' => 'role_assign']));

        $today = now()->toDateString();
        $this->assertCount(5, $this->actions($admin, ['from' => $today, 'to' => $today]));
        $this->assertSame([], $this->actions($admin, ['from' => now()->addDay()->toDateString()]));
        $this->assertSame([], $this->actions($admin, ['to' => now()->subDay()->toDateString()]));

        $this->actingAs($admin)->get($this->url().'?action='.rawurlencode('token%'))->assertSessionHasErrors('action');

        // RM-785 (B39-10): capitals and spaces are what a person types, not a refusal.
        $this->assertSame(['token.revoked', 'token.minted'], $this->actions($admin, ['action' => ' Token ']));
    }

    /** A page at a time; the older pages say so and offer the way back. */
    public function test_older_events_come_a_page_at_a_time(): void
    {
        $admin = $this->personWith(Role::OrgAdmin);

        for ($i = 0; $i < AuditLogController::PAGE + 3; $i++) {
            $this->event('step.'.$i, null);
        }

        $older = null;
        $this->actingAs($admin)->get($this->url())->assertInertia(
            function (AssertableInertia $page) use (&$older): AssertableInertia {
                return $page
                    ->has('events', AuditLogController::PAGE)
                    ->where('events.0.action', 'step.'.(AuditLogController::PAGE + 2))
                    ->where('older', function (int $sequence) use (&$older): bool {
                        $older = $sequence;

                        return true;
                    });
            },
        );

        $this->actingAs($admin)->get($this->url().'?before='.$older)->assertInertia(
            fn (AssertableInertia $page): AssertableInertia => $page
                ->has('events', 3)
                ->where('events.0.action', 'step.2')
                ->where('events.2.action', 'step.0')
                ->where('older', null)
                ->where('paged', true),
        );
    }

    private function url(): string
    {
        return '/o/'.$this->organisation->slug.'/audit';
    }

    /**
     * @param  array<string, string>  $filters
     * @return list<string>
     */
    private function actions(User $user, array $filters): array
    {
        $actions = [];

        $this->actingAs($user)->get($this->url().'?'.http_build_query($filters))->assertOk()->assertInertia(
            function (AssertableInertia $page) use (&$actions): AssertableInertia {
                return $page->where('events', function (Collection $events) use (&$actions): bool {
                    /** @var list<string> $found */
                    $found = $events->pluck('action')->all();
                    $actions = $found;

                    return true;
                });
            },
        );

        return $actions;
    }

    /** @param  array<string, mixed>  $payload */
    private function event(string $action, ?string $actorId, array $payload = [], ?Organisation $organisation = null): void
    {
        Audit::record(
            action: $action,
            actorType: $actorId === null ? ActorType::System : ActorType::User,
            organisationId: ($organisation ?? $this->organisation)->id,
            actorId: $actorId,
            payload: $payload,
        );
    }

    private function personWith(Role $role, ?Project $project = null): User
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
