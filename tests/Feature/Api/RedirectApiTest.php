<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Auth\ApiTokens;
use App\Auth\Capability;
use App\Auth\OrganisationContext;
use App\Auth\Role;
use App\Models\Organisation;
use App\Models\RedirectRule;
use App\Models\User;
use App\Redirects\RedirectKind;
use App\Redirects\Redirects;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * §8.11.2's redirect rules through the API (§8.19.1).
 *
 * 🛑 **A redirect rule is a traffic primitive, not a convenience.** §8.11.2:
 * "an absolute `http(s)://` target MUST be either refused at save time or
 * permitted only to a hostname the same organisation has verified, so a
 * redirect rule cannot become an open redirect or a traffic-exfiltration
 * primitive." Phase 20 built that refusal; this is the first request path that
 * can reach it, and an endpoint that forgot to go through {@see Redirects}
 * would be an open redirect on every documentation hostname in the
 * installation.
 *
 * The service's own rules have Phase 20's tests. What is asserted here is what
 * the endpoint adds: that it goes through the service at all, that an unknown
 * enum value is a 422 rather than a 500, that the published sets are the
 * enforced ones, and that another tenant's rule is a 404.
 */
final class RedirectApiTest extends TestCase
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
            'email' => 'redirects-'.bin2hex(random_bytes(4)).'@example.test',
            'password' => 'x',
        ]);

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

    /**
     * 🛑 §8.11.2's open-redirect refusal, reached through the endpoint. A rule
     * pointing at a hostname the organisation has not proved is traffic sent
     * somewhere else from a URL readers trust.
     */
    public function test_a_target_the_organisation_has_not_proven_is_refused(): void
    {
        [, $token, $project] = $this->projectOf();

        foreach ([
            'https://evil.example/collect',
            'http://evil.example/',
            '//evil.example/collect',
        ] as $exfiltration) {
            $this->withToken($token)
                ->postJson('/api/v3/projects/'.$project.'/redirects', [
                    'kind' => 'exact',
                    'from' => '/guide/',
                    'to' => $exfiltration,
                ])
                ->assertStatus(422);
        }

        $this->assertSame(0, RedirectRule::query()->count(), 'nothing was stored');

        // A root-relative target on the same origin is accepted, so the
        // refusals above were the host and not the request.
        $this->withToken($token)
            ->postJson('/api/v3/projects/'.$project.'/redirects', [
                'kind' => 'exact',
                'from' => '/guide/',
                'to' => '/handbook/',
            ])
            ->assertCreated()
            ->assertJsonPath('data.to_target', '/handbook/')
            ->assertJsonPath('data.status', 301);
    }

    /** 🛑 §8.11.3's cycle detection, reached through the endpoint. */
    public function test_a_rule_that_would_close_a_loop_is_refused(): void
    {
        [, $token, $project] = $this->projectOf();

        $this->withToken($token)
            ->postJson('/api/v3/projects/'.$project.'/redirects', [
                'kind' => 'exact',
                'from' => '/a/',
                'to' => '/b/',
            ])
            ->assertCreated();

        $this->withToken($token)
            ->postJson('/api/v3/projects/'.$project.'/redirects', [
                'kind' => 'exact',
                'from' => '/b/',
                'to' => '/a/',
            ])
            ->assertStatus(422)
            ->assertJsonPath('error', 'redirect.cycle_detected');

        $this->assertSame(1, RedirectRule::query()->count());
    }

    /**
     * An unknown enum value is a 422 that names the permitted set, not a 500
     * from `RedirectKind::from()`.
     */
    public function test_an_unknown_kind_names_the_permitted_set(): void
    {
        [, $token, $project] = $this->projectOf();

        $this->withToken($token)
            ->postJson('/api/v3/projects/'.$project.'/redirects', [
                'kind' => 'wildcard',
                'from' => '/a/',
                'to' => '/b/',
            ])
            ->assertStatus(422)
            ->assertJsonPath('error', 'redirect.pattern_malformed');
    }

    /** A status outside §8.11.2's four, refused by the service's own set. */
    public function test_a_status_outside_the_permitted_four_is_refused(): void
    {
        [, $token, $project] = $this->projectOf();

        $this->withToken($token)
            ->postJson('/api/v3/projects/'.$project.'/redirects', [
                'kind' => 'exact',
                'from' => '/a/',
                'to' => '/b/',
                'status' => 303,
            ])
            ->assertStatus(422)
            ->assertJsonPath('error', 'redirect.status_refused');

        foreach (Redirects::PERMITTED_STATUSES as $i => $status) {
            $this->withToken($token)
                ->postJson('/api/v3/projects/'.$project.'/redirects', [
                    'kind' => 'exact',
                    'from' => '/from-'.$i.'/',
                    'to' => '/to-'.$i.'/',
                    'status' => $status,
                ])
                ->assertCreated()
                ->assertJsonPath('data.status', $status);
        }
    }

    /**
     * 🛑 The published sets are the enforced ones. A client builds its form
     * from these, so a second copy of either would be a form whose valid
     * values are refused.
     */
    public function test_the_kinds_statuses_and_cap_are_published(): void
    {
        [, $token, $project] = $this->projectOf();

        $body = $this->withToken($token)
            ->getJson('/api/v3/projects/'.$project.'/redirects')
            ->assertOk()
            ->json();

        $this->assertIsArray($body);
        $this->assertSame([], $body['data']);

        $this->assertSame(
            array_map(static fn (RedirectKind $k): string => $k->value, RedirectKind::cases()),
            $body['kinds'],
        );
        $this->assertSame(Redirects::PERMITTED_STATUSES, $body['statuses']);
        // §8.8.10's default, which is what an installation enforces (RM-45).
        $this->assertSame(200, $body['limits']['max_rules_per_project']);
    }

    /**
     * The one in-place change the service offers, and the absence of the other
     * one: a pattern is changed by deleting and creating.
     */
    public function test_a_rule_is_disabled_and_re_enabled_and_then_replaced(): void
    {
        [, $token, $project] = $this->projectOf();

        $created = $this->withToken($token)
            ->postJson('/api/v3/projects/'.$project.'/redirects', [
                'kind' => 'prefix',
                'from' => '/guide/:splat',
                'to' => '/handbook/:splat',
                'description' => 'the 2026 reorganisation',
            ])
            ->assertCreated()
            ->json('data');

        $this->assertIsArray($created);

        $id = (string) $created['id'];

        $this->withToken($token)
            ->patchJson('/api/v3/projects/'.$project.'/redirects/'.$id, ['enabled' => false])
            ->assertOk()
            ->assertJsonPath('data.enabled', false);

        $this->withToken($token)
            ->getJson('/api/v3/projects/'.$project.'/redirects/'.$id)
            ->assertOk()
            ->assertJsonPath('data.enabled', false)
            ->assertJsonPath('data.description', 'the 2026 reorganisation');

        $this->withToken($token)
            ->patchJson('/api/v3/projects/'.$project.'/redirects/'.$id, ['enabled' => true])
            ->assertOk()
            ->assertJsonPath('data.enabled', true);

        // Changing where it points: delete, then create. The position comes
        // back free, which is why `enabled` exists for the other case.
        $this->withToken($token)
            ->deleteJson('/api/v3/projects/'.$project.'/redirects/'.$id)
            ->assertNoContent();

        $this->withToken($token)
            ->postJson('/api/v3/projects/'.$project.'/redirects', [
                'kind' => 'prefix',
                'from' => '/guide/:splat',
                'to' => '/manual/:splat',
            ])
            ->assertCreated()
            ->assertJsonPath('data.to_target', '/manual/:splat');

        $this->assertSame(1, RedirectRule::query()->count());
    }

    /** Another tenant's rule is absent, not forbidden. */
    public function test_another_tenants_rule_is_a_404(): void
    {
        [, $tokenA, $projectA] = $this->projectOf();
        [, $tokenB, $projectB] = $this->projectOf();

        $mine = $this->withToken($tokenA)
            ->postJson('/api/v3/projects/'.$projectA.'/redirects', [
                'kind' => 'exact',
                'from' => '/a/',
                'to' => '/b/',
            ])
            ->assertCreated()
            ->json('data.id');

        $this->withToken($tokenB)
            ->getJson('/api/v3/projects/'.$projectB.'/redirects/'.$mine)
            ->assertNotFound();

        $this->withToken($tokenB)
            ->deleteJson('/api/v3/projects/'.$projectB.'/redirects/'.$mine)
            ->assertNotFound();

        /*
         * Across both tenants, which needs the span: the last request was
         * tenant B's, so the organisation scope would otherwise count B's
         * rows and find none — which is the scope working, not the rule
         * having been deleted.
         */
        $this->context->spanAllOrganisations();

        $this->assertSame(1, RedirectRule::query()->count(), 'the other tenant still has it');
    }

    /** A read-only token may list and may not write. */
    public function test_a_token_without_project_update_cannot_create_one(): void
    {
        [$organisation, , $project] = $this->projectOf();

        $readOnly = $this->mintFor($organisation, [
            Capability::OrganisationView,
            Capability::ProjectView,
        ]);

        $this->withToken($readOnly)
            ->getJson('/api/v3/projects/'.$project.'/redirects')
            ->assertOk();

        $this->withToken($readOnly)
            ->postJson('/api/v3/projects/'.$project.'/redirects', [
                'kind' => 'exact',
                'from' => '/a/',
                'to' => '/b/',
            ])
            ->assertStatus(403);

        $this->assertSame(0, RedirectRule::query()->count());
    }

    /**
     * @return array{0: Organisation, 1: string, 2: string}
     */
    private function projectOf(): array
    {
        $this->context->spanAllOrganisations();

        $organisation = Organisation::query()->create([
            'slug' => 'redir-'.bin2hex(random_bytes(4)),
            'name' => 'Redirect Co',
            'default_timezone' => 'UTC',
        ]);

        $this->context->forget();

        $token = $this->mintFor($organisation);

        $project = $this->withToken($token)
            ->postJson('/api/v3/projects', ['slug' => 'widget', 'name' => 'Widget'])
            ->assertCreated()
            ->json('data.slug');

        return [$organisation, $token, (string) $project];
    }

    /**
     * @param  list<Capability>|null  $capabilities
     */
    private function mintFor(Organisation $organisation, ?array $capabilities = null): string
    {
        $this->context->for($organisation->id);

        [, $plaintext] = app(ApiTokens::class)->mint(
            user: $this->operator,
            organisation: $organisation,
            name: 'redir-'.bin2hex(random_bytes(3)),
            capabilities: $capabilities ?? [
                Capability::OrganisationView,
                Capability::ProjectView,
                Capability::ProjectCreate,
                Capability::ProjectUpdate,
            ],
        );

        $this->context->forget();

        return (string) $plaintext;
    }
}
