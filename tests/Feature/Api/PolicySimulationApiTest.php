<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Access\PolicySimulator;
use App\Access\SimulationRefused;
use App\Auth\ApiTokens;
use App\Auth\Capability;
use App\Auth\OrganisationContext;
use App\Auth\Role;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * §8.12.25's simulator through a token, the endpoint §8.19.1's parity clause
 * required.
 *
 * The contract shape is {@see OpenApiTest}'s business; this is the behaviour
 * around it — the gate, the refusal identifier and the audit trail.
 *
 * The API and the dashboard give the same answer because both ask the one
 * {@see PolicySimulator}; this file does not call the dashboard, and once
 * said it compared them (RM-766, B50-5).
 * {@see self::test_the_api_and_the_dashboard_ask_the_same_simulator()} holds
 * the shared call.
 */
final class PolicySimulationApiTest extends TestCase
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
            'email' => 'sim-'.bin2hex(random_bytes(4)).'@example.test',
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
     * 🛑 A token without `project.policy.simulate` is refused by middleware.
     *
     * The capability is not decorative: the simulator answers questions about
     * **other identities'** access, so a credential that may read a project
     * must not thereby be able to enumerate which readers can reach which
     * pages — that is a map of the organisation's membership, assembled one
     * 200 at a time.
     */
    /**
     * Both surfaces answer through PolicySimulator::simulate(), which is
     * what makes them agree: a second implementation in either controller
     * would be a second answer.
     */
    public function test_the_api_and_the_dashboard_ask_the_same_simulator(): void
    {
        foreach ([
            'app/Http/Controllers/Api/PolicySimulationController.php',
            'app/Http/Controllers/PolicySimulatorController.php',
        ] as $controller) {
            $source = (string) file_get_contents(base_path($controller));

            $this->assertStringContainsString('use App\\Access\\PolicySimulator;', $source, $controller);
            $this->assertMatchesRegularExpression('/simulator->simulate\(/', $source, $controller.' answers without PolicySimulator::simulate()');
        }
    }

    public function test_a_token_without_the_capability_cannot_simulate(): void
    {
        [$project, $token] = $this->tenant([Capability::ProjectView]);

        $this->withToken($token)
            ->postJson('/api/v3/projects/'.$project.'/policy-simulations', [
                'host' => 'docs.example.test',
            ])
            ->assertStatus(403)
            ->assertJsonPath('error', 'forbidden');
    }

    /** A host with no routing snapshot is an honest answer, not an error. */
    public function test_an_unmounted_host_resolves_to_nothing_rather_than_failing(): void
    {
        [$project, $token] = $this->tenant();

        $body = $this->withToken($token)
            ->postJson('/api/v3/projects/'.$project.'/policy-simulations', [
                'host' => 'nothing-here.example.test',
                'path' => '/en/latest/',
            ])
            ->assertOk()
            ->json('data');

        $this->assertIsArray($body);
        $this->assertFalse($body['resolved'], 'an unmounted host must not resolve');
        $this->assertIsString($body['summary'], 'the answer is still a sentence an operator reads');
    }

    /**
     * 🛑 A named identity that does not exist is a 422 with its identifier, not
     * a `deny`.
     *
     * {@see SimulationRefused} exists because "deny" for an
     * identity the organisation has never heard of is a true-looking sentence
     * about the wrong subject, and §8.12.25's whole value is that an operator
     * can believe the answer. The identifier is what lets a script tell the
     * two apart; a 403 or a 404 here would read as "your token is wrong".
     */
    public function test_an_unknown_identity_is_a_422_naming_its_reason(): void
    {
        [$project, $token] = $this->tenant();

        $this->withToken($token)
            ->postJson('/api/v3/projects/'.$project.'/policy-simulations', [
                'host' => 'docs.example.test',
                'identity' => 'reader',
                'subject' => Uuid::toText(Uuid::v7()),
            ])
            ->assertStatus(422)
            ->assertJsonPath('error', 'no_such_identity');
    }

    /** A project in another organisation is 404, never 403 (§8.2.2). */
    public function test_another_tenants_project_is_not_found(): void
    {
        [, $token] = $this->tenant();
        [$elsewhere] = $this->tenant();

        $this->withToken($token)
            ->postJson('/api/v3/projects/'.$elsewhere.'/policy-simulations', [
                'host' => 'docs.example.test',
            ])
            ->assertNotFound();
    }

    /** 🛑 `host` is required: no answer must not look like "denied". */
    public function test_a_request_with_no_host_is_refused_rather_than_answered_emptily(): void
    {
        [$project, $token] = $this->tenant();

        $this->withToken($token)
            ->postJson('/api/v3/projects/'.$project.'/policy-simulations', [])
            ->assertStatus(422)
            ->assertJsonValidationErrors('host');
    }

    /**
     * 🛑 The simulation is audited, with the token as the actor.
     *
     * §8.22.5 records who asked what. The dashboard's simulator records the
     * same action with the same payload keys, because an operator reading "who
     * simulated what" must not have to know which surface was used — and a
     * credential that could ask the question without leaving the row would be
     * the surface an attacker prefers.
     */
    public function test_the_simulation_is_recorded_against_the_token(): void
    {
        [$project, $token] = $this->tenant();

        $this->withToken($token)
            ->postJson('/api/v3/projects/'.$project.'/policy-simulations', [
                'host' => 'docs.example.test',
                'path' => '/en/latest/',
            ])
            ->assertOk();

        $this->context->spanAllOrganisations();

        $row = DB::table('audit_events')
            ->where('action', 'policy.simulated')
            ->orderByDesc('id')
            ->first();

        $this->context->forget();

        $this->assertNotNull($row, 'no audit row for a simulation');
        $this->assertSame('api_token', $row->actor_type);
        $this->assertStringContainsString('identity_kind', (string) $row->payload);
    }

    // ------------------------------------------------------------------ fixtures

    /**
     * @param  list<Capability>|null  $capabilities
     * @return array{0: string, 1: string} the project uuid and a bearer token
     */
    private function tenant(?array $capabilities = null): array
    {
        $this->context->spanAllOrganisations();

        $organisation = Organisation::query()->create([
            'slug' => 'sim-'.bin2hex(random_bytes(4)),
            'name' => 'Simulator Co',
            'default_timezone' => 'UTC',
        ]);

        $this->context->for($organisation->id);

        $project = Project::query()->create([
            'organisation_id' => $organisation->id,
            'slug' => 'manual',
            'name' => 'The Manual',
        ]);

        [, $plaintext] = app(ApiTokens::class)->mint(
            user: $this->operator,
            organisation: $organisation,
            name: 'sim-'.bin2hex(random_bytes(3)),
            capabilities: $capabilities ?? [
                Capability::ProjectView,
                Capability::ProjectPolicySimulate,
            ],
        );

        $this->context->forget();

        return [Uuid::toText($project->id), (string) $plaintext];
    }
}
