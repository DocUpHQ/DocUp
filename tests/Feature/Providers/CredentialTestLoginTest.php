<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Providers;

use App\Auth\ApiTokens;
use App\Auth\Capability;
use App\Auth\OrganisationContext;
use App\Auth\Role;
use App\Auth\SessionStamps;
use App\Models\Organisation;
use App\Models\User;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\PendingCommand;
use Tests\TestCase;

/**
 * 🛑 §8.12.19's human test login for the credential drivers (Phase 42, RM-2).
 *
 * > "`verifying → active` requires a passed probe **and** a human test login."
 *
 * Before Phase 42 nothing but a fixture could supply the second half, so a
 * share-link, reader-token or password binding could never be made active
 * through any interface. These tests drive the API the way an operator
 * would: issue a credential on the binding while it is in `verifying`,
 * present it, and only then activate — and they prove the negative on every
 * branch, because a test login that passes on a wrong credential is a
 * rubber stamp, not a test.
 */
final class CredentialTestLoginTest extends TestCase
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
            'email' => 'credtest-'.bin2hex(random_bytes(4)).'@example.test',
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

    public function test_a_share_link_binding_is_activated_by_presenting_a_link_issued_on_it(): void
    {
        [$token, $project] = $this->projectOf();
        $binding = $this->verifyingBinding($token, $project, 'shared_link');

        $refused = $this->withToken($token)
            ->postJson($this->bindingUrl($project, $binding).'/transition', ['state' => 'active'])
            ->assertStatus(422);
        $this->assertSame('binding.transition_not_permitted', $refused->json('error'));

        $secret = $this->issue($token, $project, $binding, 'shared_link');

        $this->withToken($token)
            ->postJson($this->bindingUrl($project, $binding).'/test-login', ['credential' => $secret])
            ->assertCreated()
            ->assertJsonPath('test_login.completed', true);

        $this->assertNotNull(DB::table('auth_provider_bindings')->where('id', Uuid::toBytes($binding))->value('verified_at'));

        $this->withToken($token)
            ->postJson($this->bindingUrl($project, $binding).'/transition', ['state' => 'active'])
            ->assertOk()
            ->assertJsonPath('data.state', 'active');
    }

    public function test_a_wrong_or_missing_credential_records_nothing(): void
    {
        [$token, $project] = $this->projectOf();
        $binding = $this->verifyingBinding($token, $project, 'shared_link');
        $this->issue($token, $project, $binding, 'shared_link');

        foreach ([[], ['credential' => 'docup_link_'.str_repeat('a', 40)]] as $body) {
            $failed = $this->withToken($token)
                ->postJson($this->bindingUrl($project, $binding).'/test-login', $body)
                ->assertStatus(422);
            $this->assertSame('binding.test_login_failed', $failed->json('error'));
        }

        $this->assertNull(DB::table('auth_provider_bindings')->where('id', Uuid::toBytes($binding))->value('verified_at'));
    }

    /**
     * 🛑 A link issued on another binding of the same project does not test
     * this one: the credential has to belong to the binding being proven, or
     * one working link would vouch for every binding on the project.
     */
    public function test_a_link_from_another_binding_does_not_vouch_for_this_one(): void
    {
        [$token, $project] = $this->projectOf();
        $binding = $this->verifyingBinding($token, $project, 'shared_link');
        $other = $this->verifyingBinding($token, $project, 'shared_link');
        $secret = $this->issue($token, $project, $other, 'shared_link');

        $this->withToken($token)
            ->postJson($this->bindingUrl($project, $binding).'/test-login', ['credential' => $secret])
            ->assertStatus(422)
            ->assertJsonPath('error', 'binding.test_login_failed');
    }

    public function test_a_revoked_link_does_not_pass_a_test_login(): void
    {
        [$token, $project] = $this->projectOf();
        $binding = $this->verifyingBinding($token, $project, 'shared_link');
        $secret = $this->issue($token, $project, $binding, 'shared_link');

        DB::table('reader_credentials')->update(['revoked_at' => now()]);

        $this->withToken($token)
            ->postJson($this->bindingUrl($project, $binding).'/test-login', ['credential' => $secret])
            ->assertStatus(422)
            ->assertJsonPath('error', 'binding.test_login_failed');
    }

    public function test_a_passworded_link_needs_its_password(): void
    {
        [$token, $project] = $this->projectOf();
        $binding = $this->verifyingBinding($token, $project, 'shared_link');
        $secret = $this->issue($token, $project, $binding, 'shared_link', password: 'a long link password 1');
        $url = $this->bindingUrl($project, $binding).'/test-login';

        $this->withToken($token)->postJson($url, ['credential' => $secret])->assertStatus(422);
        $this->withToken($token)->postJson($url, ['credential' => $secret, 'password' => 'not it'])->assertStatus(422);
        $this->withToken($token)
            ->postJson($url, ['credential' => $secret, 'password' => 'a long link password 1'])
            ->assertCreated();
    }

    public function test_a_reader_token_binding_is_tested_with_a_reader_token(): void
    {
        [$token, $project] = $this->projectOf();
        $binding = $this->verifyingBinding($token, $project, 'reader_token');
        $secret = $this->issue($token, $project, $binding, 'reader_token');
        $this->assertStringStartsWith('docup_rtok', $secret);

        $this->withToken($token)
            ->postJson($this->bindingUrl($project, $binding).'/test-login', ['credential' => $secret])
            ->assertCreated()
            ->assertJsonPath('test_login.completed', true);
    }

    public function test_a_password_binding_is_tested_with_its_password(): void
    {
        [$token, $project] = $this->projectOf();
        $binding = $this->verifyingBinding(
            $token,
            $project,
            'password',
            secrets: ['password' => 'the binding password 42'],
        );
        $url = $this->bindingUrl($project, $binding).'/test-login';

        $this->withToken($token)
            ->postJson($url, ['password' => 'wrong'])
            ->assertStatus(422)
            ->assertJsonPath('error', 'binding.test_login_failed');

        $this->withToken($token)
            ->postJson($url, ['password' => 'the binding password 42'])
            ->assertCreated();
    }

    /** Outside `verifying` there is nothing to prove; the refusal says why. */
    public function test_a_draft_binding_cannot_be_test_logged_in(): void
    {
        [$token, $project] = $this->projectOf();

        $binding = (string) $this->withToken($token)
            ->postJson('/api/v3/projects/'.$project.'/bindings', [
                'type' => 'shared_link',
                'name' => 'draft link',
                'shareable' => true,
            ])
            ->assertCreated()
            ->json('data.id');

        $this->withToken($token)
            ->postJson($this->bindingUrl($project, $binding).'/test-login', ['credential' => 'docup_link_x'])
            ->assertStatus(422)
            ->assertJsonPath('error', 'binding.transition_not_permitted');
    }

    /**
     * The same test login from the CLI, the credential read from standard
     * input rather than an argument, so it never lands in a shell history.
     */
    public function test_the_cli_tests_a_share_link_binding(): void
    {
        [$token, $project] = $this->projectOf();
        $binding = $this->verifyingBinding($token, $project, 'shared_link');
        $secret = $this->issue($token, $project, $binding, 'shared_link');

        $pending = $this->artisan('docup:auth:test-login', [
            'binding' => $binding,
            '--as' => $this->operator->email,
            '--credential' => true,
        ]);
        $this->assertInstanceOf(PendingCommand::class, $pending);
        $pending->expectsQuestion('credential', 'docup_link_'.str_repeat('z', 40))->assertFailed()->run();

        $pending = $this->artisan('docup:auth:test-login', [
            'binding' => $binding,
            '--as' => $this->operator->email,
            '--credential' => true,
        ]);
        $this->assertInstanceOf(PendingCommand::class, $pending);
        $pending->expectsQuestion('credential', $secret)->assertSuccessful()->run();

        $this->assertNotNull(DB::table('auth_provider_bindings')->where('id', Uuid::toBytes($binding))->value('verified_at'));
    }

    /** And from the dashboard's Access screen, which answers with a status. */
    public function test_the_dashboard_tests_a_share_link_binding(): void
    {
        [$token, $project] = $this->projectOf();
        $binding = $this->verifyingBinding($token, $project, 'shared_link');
        $secret = $this->issue($token, $project, $binding, 'shared_link');

        $this->context->spanAllOrganisations();
        $row = DB::table('projects')->where('id', Uuid::toBytes($project))->first(['slug', 'organisation_id']);
        $this->assertNotNull($row);
        $organisation = Organisation::query()->whereKey($row->organisation_id)->firstOrFail();
        $this->context->forget();

        $access = '/o/'.$organisation->slug.'/projects/'.$row->slug.'/access';

        $this->actingAs($this->operator)
            ->withSession(SessionStamps::fresh())
            ->from($access)
            ->post($access.'/bindings/'.$binding.'/test-login', ['credential' => 'docup_link_'.str_repeat('q', 40)])
            ->assertRedirect($access)
            ->assertSessionHasErrors('binding');

        $this->actingAs($this->operator)
            ->withSession(SessionStamps::fresh())
            ->from($access)
            ->post($access.'/bindings/'.$binding.'/test-login', ['credential' => $secret])
            ->assertRedirect($access)
            ->assertSessionHas('status', 'binding-test-login-passed');
    }

    /** @return array{0: string, 1: string} the token and the project's id */
    private function projectOf(): array
    {
        $this->context->spanAllOrganisations();

        $organisation = Organisation::query()->create([
            'slug' => 'credtest-'.bin2hex(random_bytes(4)),
            'name' => 'Credential Co',
            'default_timezone' => 'UTC',
        ]);

        $this->context->for($organisation->id);

        [, $plaintext] = app(ApiTokens::class)->mint(
            user: $this->operator,
            organisation: $organisation,
            name: 'credtest',
            capabilities: [
                Capability::OrganisationView,
                Capability::ProjectView,
                Capability::ProjectCreate,
                Capability::ProjectVisibilityUpdate,
            ],
        );

        $this->context->forget();

        $project = $this->withToken((string) $plaintext)
            ->postJson('/api/v3/projects', ['slug' => 'manual', 'name' => 'The Manual'])
            ->assertCreated()
            ->json('data.id');

        return [(string) $plaintext, (string) $project];
    }

    /**
     * A binding created, probed and moved to `verifying` through the API.
     *
     * @param  array<string, string>  $secrets
     */
    private function verifyingBinding(string $token, string $project, string $type, array $secrets = []): string
    {
        $binding = (string) $this->withToken($token)
            ->postJson('/api/v3/projects/'.$project.'/bindings', array_filter([
                'type' => $type,
                'name' => $type.' '.bin2hex(random_bytes(3)),
                'shareable' => $type === 'shared_link' ? true : null,
                'secrets' => $secrets === [] ? null : $secrets,
            ], static fn (mixed $value): bool => $value !== null))
            ->assertCreated()
            ->json('data.id');

        $this->withToken($token)
            ->postJson($this->bindingUrl($project, $binding).'/transition', ['state' => 'verifying'])
            ->assertOk();

        $this->withToken($token)
            ->postJson($this->bindingUrl($project, $binding).'/probe')
            ->assertOk();

        return $binding;
    }

    private function issue(
        string $token,
        string $project,
        string $binding,
        string $kind,
        ?string $password = null,
    ): string {
        return (string) $this->withToken($token)
            ->postJson('/api/v3/projects/'.$project.'/share-credentials', array_filter([
                'binding_id' => $binding,
                'kind' => $kind,
                'label' => 'test login',
                'expires_at' => now()->addDay()->toIso8601String(),
                'password' => $password,
            ], static fn (mixed $value): bool => $value !== null))
            ->assertCreated()
            ->json('secret');
    }

    private function bindingUrl(string $project, string $binding): string
    {
        return '/api/v3/projects/'.$project.'/bindings/'.$binding;
    }
}
