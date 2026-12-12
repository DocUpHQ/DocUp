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
use App\Models\User;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Support\AbuseCorpus;
use Tests\TestCase;

/**
 * §8.19.1's three access families over the API (RM-2 C-01, RM-26):
 * a project's authentication bindings, its reader policy and its share
 * credentials.
 *
 * The OpenAPI live walk proves each response is the declared shape. This file
 * proves the behaviour a shape cannot show: a secret goes in and never comes
 * out, `verifying → active` stays a person's act, a write needs the
 * "who can read" capability, and another tenant's identifier is a 404.
 */
final class AccessApiTest extends TestCase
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
            'email' => 'access-'.bin2hex(random_bytes(4)).'@example.test',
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
     * 🛑 §8.12.2: secrets are sealed on the way in and never answered. The
     * binding says only that it has some — not in the 201, not on a read, not
     * after the secrets are replaced.
     */
    public function test_a_binding_secret_goes_in_and_never_comes_out(): void
    {
        [, $token, $project] = $this->projectOf();
        $canary = 'canary-'.bin2hex(random_bytes(8));

        $created = $this->withToken($token)
            ->postJson('/api/v3/projects/'.$project.'/bindings', [
                'type' => 'shared_link',
                'name' => 'the engagement link',
                'shareable' => true,
                'secrets' => ['note' => $canary],
            ])
            ->assertCreated();

        $this->assertSame('draft', $created->json('data.state'));
        $this->assertTrue($created->json('data.has_secrets'));
        $this->assertStringNotContainsString($canary, (string) $created->getContent());

        $binding = (string) $created->json('data.id');
        $url = '/api/v3/projects/'.$project.'/bindings/'.$binding;

        $replaced = $this->withToken($token)
            ->putJson($url.'/secrets', ['secrets' => ['note' => $canary.'-2']])
            ->assertOk();
        $this->assertStringNotContainsString($canary, (string) $replaced->getContent());

        foreach ([$url, '/api/v3/projects/'.$project.'/bindings'] as $read) {
            $body = (string) $this->withToken($token)->getJson($read)->assertOk()->getContent();
            $this->assertStringNotContainsString($canary, $body, $read.' answered the secret.');
        }

        // Sealed at rest too: the column holds ciphertext, not the plaintext.
        $stored = DB::table('auth_provider_bindings')->where('id', Uuid::toBytes($binding))->value('ciphertext');
        $this->assertIsString($stored);
        $this->assertStringNotContainsString($canary, $stored);
    }

    /**
     * 🛑 §8.12.19: a token may take a binding as far as `verifying`, and no
     * further. `verifying → active` needs a human test login, which a bearer
     * token is not, so the API answers the state machine's own refusal and the
     * binding stays where it was.
     */
    public function test_a_token_cannot_activate_a_binding_nobody_has_signed_in_through(): void
    {
        [, $token, $project] = $this->projectOf();
        $url = '/api/v3/projects/'.$project.'/bindings/'.$this->bindingOn($token, $project);

        $this->withToken($token)->postJson($url.'/probe')->assertOk();

        $this->withToken($token)
            ->postJson($url.'/transition', ['state' => 'verifying'])
            ->assertOk()
            ->assertJsonPath('data.state', 'verifying');

        $this->withToken($token)
            ->postJson($url.'/transition', ['state' => 'active'])
            ->assertStatus(422)
            ->assertJsonPath('error', 'binding.transition_not_permitted');

        $this->withToken($token)->getJson($url)->assertOk()->assertJsonPath('data.state', 'verifying');
    }

    public function test_an_unknown_state_is_a_validation_error_not_a_transition(): void
    {
        [, $token, $project] = $this->projectOf();
        $url = '/api/v3/projects/'.$project.'/bindings/'.$this->bindingOn($token, $project);

        $this->withToken($token)
            ->postJson($url.'/transition', ['state' => 'enabled'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('state');
    }

    public function test_an_unknown_driver_is_refused_with_its_reason_code(): void
    {
        [, $token, $project] = $this->projectOf();

        $this->withToken($token)
            ->postJson('/api/v3/projects/'.$project.'/bindings', ['type' => 'kerberos', 'name' => 'nope'])
            ->assertStatus(422)
            ->assertJsonPath('error', 'binding.unknown_driver');

        $this->assertSame(0, DB::table('auth_provider_bindings')->where('name', 'nope')->count());
    }

    public function test_a_binding_is_deleted_and_then_gone(): void
    {
        [, $token, $project] = $this->projectOf();
        $url = '/api/v3/projects/'.$project.'/bindings/'.$this->bindingOn($token, $project);

        $this->withToken($token)->deleteJson($url)->assertNoContent();
        $this->withToken($token)->getJson($url)->assertNotFound();
    }

    /**
     * 🛑 The policy's first write gives it the fail-closed, default-deny shape
     * §8.12.9 fixes; a second is idempotent, not a second policy.
     */
    public function test_a_policy_is_created_once_and_a_repeat_is_idempotent(): void
    {
        [, $token, $project] = $this->projectOf();
        $url = '/api/v3/projects/'.$project.'/reader-policy';

        $this->withToken($token)->getJson($url)->assertNotFound();

        $this->withToken($token)
            ->postJson($url)
            ->assertCreated()
            ->assertJsonPath('data.fail_mode', 'closed')
            ->assertJsonPath('data.default_effect', 'deny');

        $this->withToken($token)->postJson($url)->assertOk();

        $this->assertSame(
            1,
            DB::table('reader_policies')->where('project_id', Uuid::toBytes($project))->count(),
        );
    }

    /**
     * 🛑 Removing a rule is a change in who can read: the project's policy
     * generation and authorisation epoch move (so no cached decision outlives
     * it) and the removal is audited.
     */
    public function test_a_rule_is_added_and_removed_and_each_moves_the_epoch(): void
    {
        [, $token, $project] = $this->projectOf();
        $url = '/api/v3/projects/'.$project.'/reader-policy';
        $this->withToken($token)->postJson($url)->assertCreated();

        $before = $this->epochOf($project);

        $rule = (string) $this->withToken($token)
            ->postJson($url.'/rules', [
                'label' => 'everyone reads v1',
                'effect' => 'allow',
                'requirement' => ['leaf' => 'public'],
                'versions' => ['v1'],
            ])
            ->assertCreated()
            ->assertJsonPath('data.position', 1)
            ->assertJsonPath('data.versions', ['v1'])
            ->json('data.id');

        $afterAdd = $this->epochOf($project);
        $this->assertGreaterThan($before, $afterAdd);
        $this->withToken($token)->getJson($url)->assertOk()->assertJsonPath('data.policy_generation', $afterAdd);

        $this->withToken($token)->getJson($url.'/rules')->assertOk()->assertJsonCount(1, 'data');

        $this->withToken($token)->deleteJson($url.'/rules/'.$rule)->assertNoContent();

        $this->assertGreaterThan($afterAdd, $this->epochOf($project));
        $this->withToken($token)->getJson($url.'/rules')->assertOk()->assertJsonCount(0, 'data');
        $this->assertTrue(
            DB::table('audit_events')->where('action', 'reader_policy_rule.deleted')->exists(),
            'The rule removal was not audited.',
        );

        // A second removal of the same rule is "no such rule".
        $this->withToken($token)->deleteJson($url.'/rules/'.$rule)->assertNotFound();
        $this->withToken($token)->deleteJson($url.'/rules/not-a-uuid')->assertNotFound();
    }

    /**
     * 🛑 §8.12.7: the service's refusals reach the API as their reason codes,
     * so a script learns why its rule was refused rather than seeing a 500.
     */
    public function test_an_unsatisfiable_rule_is_refused_with_its_reason_code(): void
    {
        [, $token, $project] = $this->projectOf();
        $url = '/api/v3/projects/'.$project.'/reader-policy';
        $this->withToken($token)->postJson($url)->assertCreated();

        $refused = $this->withToken($token)
            ->postJson($url.'/rules', [
                'label' => 'nonsense',
                'effect' => 'allow',
                'requirement' => ['leaf' => 'no-such-leaf'],
            ])
            ->assertStatus(422);

        $this->assertSame('requirement.malformed', $refused->json('error'));
        $this->withToken($token)->getJson($url.'/rules')->assertOk()->assertJsonCount(0, 'data');
    }

    /**
     * 🛑 §9.1.4 / §8.12.14: the share link's secret is answered once, in the
     * 201, and never again; only its hash is stored.
     */
    public function test_a_share_link_secret_is_answered_once(): void
    {
        [, $token, $project] = $this->projectOf();
        $binding = $this->bindingOn($token, $project);
        $url = '/api/v3/projects/'.$project.'/share-credentials';

        $issued = $this->withToken($token)
            ->postJson($url, [
                'binding_id' => $binding,
                'kind' => 'shared_link',
                'label' => 'for the auditors',
                'expires_at' => now()->addDays(3)->toIso8601String(),
                'max_uses' => 10,
            ])
            ->assertCreated();

        $secret = (string) $issued->json('secret');
        $this->assertStringStartsWith('docup_link', $secret);
        $this->assertSame(0, $issued->json('data.uses'));

        $listing = (string) $this->withToken($token)->getJson($url)->assertOk()->assertJsonCount(1, 'data')->getContent();
        $this->assertStringNotContainsString($secret, $listing);
        $this->assertStringNotContainsString('secret', $listing);

        $stored = DB::table('reader_credentials')->where('id', Uuid::toBytes((string) $issued->json('data.id')))->first();
        $this->assertNotNull($stored);
        $this->assertNotSame($secret, $stored->secret_hash);
    }

    /** 🛑 §8.12.16: a share link must expire; there is no "never". */
    public function test_a_share_link_without_an_expiry_is_refused(): void
    {
        [, $token, $project] = $this->projectOf();

        $this->withToken($token)
            ->postJson('/api/v3/projects/'.$project.'/share-credentials', [
                'binding_id' => $this->bindingOn($token, $project),
                'kind' => 'shared_link',
                'label' => 'forever',
            ])
            ->assertStatus(422)
            ->assertJsonPath('error', 'credential.share_link_needs_expiry');
    }

    /**
     * 🛑 §8.12.16: a password belongs to a share link. A reader token asked
     * for with one is refused with a 422 the caller can read. Before the
     * refusal existed, the table's own check constraint caught it, and the
     * caller got a 500.
     */
    public function test_a_reader_token_with_a_password_is_refused(): void
    {
        [, $token, $project] = $this->projectOf();

        $this->withToken($token)
            ->postJson('/api/v3/projects/'.$project.'/share-credentials', [
                'binding_id' => $this->bindingOn($token, $project, 'reader_token'),
                'kind' => 'reader_token',
                'label' => 'with a password',
                'password' => 'a long enough password',
            ])
            ->assertStatus(422)
            ->assertJsonPath('error', 'binding.config_invalid');

        $this->assertSame(0, DB::table('reader_credentials')->where('label', 'with a password')->count());
    }

    public function test_a_revoked_link_stays_listed_as_revoked(): void
    {
        [, $token, $project] = $this->projectOf();
        $url = '/api/v3/projects/'.$project.'/share-credentials';

        $id = (string) $this->withToken($token)
            ->postJson($url, [
                'binding_id' => $this->bindingOn($token, $project),
                'kind' => 'shared_link',
                'label' => 'short-lived',
                'expires_at' => now()->addDay()->toIso8601String(),
            ])
            ->assertCreated()
            ->json('data.id');

        $this->withToken($token)->deleteJson($url.'/'.$id)->assertNoContent();

        $listed = $this->withToken($token)->getJson($url)->assertOk()->json('data.0');
        $this->assertIsArray($listed);
        $this->assertNotNull($listed['revoked_at']);
    }

    /**
     * 🛑 A credential is minted against a binding the project can reach. An
     * identifier from another organisation is "no such binding" — never a
     * link that authenticates through someone else's provider.
     */
    public function test_a_link_cannot_be_issued_against_another_tenants_binding(): void
    {
        [, $token, $project] = $this->projectOf();
        [, $theirToken, $theirProject] = $this->projectOf();
        $theirBinding = $this->bindingOn($theirToken, $theirProject);

        $this->withToken($token)
            ->postJson('/api/v3/projects/'.$project.'/share-credentials', [
                'binding_id' => $theirBinding,
                'kind' => 'shared_link',
                'label' => 'borrowed',
                'expires_at' => now()->addDay()->toIso8601String(),
            ])
            ->assertStatus(422)
            ->assertJsonPath('error', AbuseCorpus::expect('provider-027'));

        $this->assertSame(0, DB::table('reader_credentials')->where('label', 'borrowed')->count());
    }

    /**
     * 🛑 §8.2.2: another organisation's project, and another project's
     * binding, are "not found" — never "forbidden", which would confirm they
     * exist.
     */
    public function test_another_tenants_access_configuration_is_not_found(): void
    {
        [, $token, $project] = $this->projectOf();
        [, $theirToken, $theirProject] = $this->projectOf();
        $theirBinding = $this->bindingOn($theirToken, $theirProject);

        foreach ([
            '/api/v3/projects/'.$theirProject.'/bindings',
            '/api/v3/projects/'.$theirProject.'/reader-policy/rules',
            '/api/v3/projects/'.$theirProject.'/share-credentials',
            '/api/v3/projects/'.$project.'/bindings/'.$theirBinding,
        ] as $url) {
            $this->withToken($token)->getJson($url)->assertNotFound();
        }

        $this->withToken($token)
            ->deleteJson('/api/v3/projects/'.$project.'/bindings/'.$theirBinding)
            ->assertNotFound();

        $this->assertTrue(
            DB::table('auth_provider_bindings')->where('id', Uuid::toBytes($theirBinding))->exists(),
        );
    }

    /**
     * 🛑 Every write needs `project.visibility.update`. A token that may only
     * read the project reads its access configuration and changes none of it.
     */
    public function test_a_read_only_token_reads_and_writes_nothing(): void
    {
        [$organisation, $token, $project] = $this->projectOf();
        $binding = $this->bindingOn($token, $project);
        $readOnly = $this->mintFor($organisation, [Capability::OrganisationView, Capability::ProjectView]);

        $this->withToken($readOnly)->getJson('/api/v3/projects/'.$project.'/bindings')->assertOk();
        $this->withToken($readOnly)->getJson('/api/v3/projects/'.$project.'/share-credentials')->assertOk();

        $this->withToken($readOnly)
            ->postJson('/api/v3/projects/'.$project.'/bindings', ['type' => 'shared_link', 'name' => 'mine'])
            ->assertForbidden();
        $this->withToken($readOnly)
            ->postJson('/api/v3/projects/'.$project.'/reader-policy')
            ->assertForbidden();
        $this->withToken($readOnly)
            ->postJson('/api/v3/projects/'.$project.'/share-credentials', [
                'binding_id' => $binding,
                'kind' => 'shared_link',
                'label' => 'mine',
                'expires_at' => now()->addDay()->toIso8601String(),
            ])
            ->assertForbidden();
        $this->withToken($readOnly)
            ->deleteJson('/api/v3/projects/'.$project.'/bindings/'.$binding)
            ->assertForbidden();

        $this->assertSame(0, DB::table('auth_provider_bindings')->where('name', 'mine')->count());
        $this->assertSame(0, DB::table('reader_credentials')->where('label', 'mine')->count());
        $this->assertSame(0, DB::table('reader_policies')->where('project_id', Uuid::toBytes($project))->count());
    }

    /**
     * @return array{0: Organisation, 1: string, 2: string}
     */
    private function projectOf(): array
    {
        $this->context->spanAllOrganisations();

        $organisation = Organisation::query()->create([
            'slug' => 'access-'.bin2hex(random_bytes(4)),
            'name' => 'Access Co',
            'default_timezone' => 'UTC',
        ]);

        $this->context->forget();

        $token = $this->mintFor($organisation);

        $project = $this->withToken($token)
            ->postJson('/api/v3/projects', ['slug' => 'manual', 'name' => 'The Manual'])
            ->assertCreated()
            ->json('data.id');

        return [$organisation, $token, (string) $project];
    }

    /** @param  'shared_link'|'reader_token'  $type */
    private function bindingOn(string $token, string $project, string $type = 'shared_link'): string
    {
        return (string) $this->withToken($token)
            ->postJson('/api/v3/projects/'.$project.'/bindings', [
                'type' => $type,
                'name' => 'link '.bin2hex(random_bytes(3)),
                'shareable' => $type === 'shared_link',
            ])
            ->assertCreated()
            ->json('data.id');
    }

    /** The project's policy generation, which every policy write moves (§10.8). */
    private function epochOf(string $project): int
    {
        return (int) DB::table('projects')->where('id', Uuid::toBytes($project))->value('policy_generation');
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
            name: 'access-'.bin2hex(random_bytes(3)),
            capabilities: $capabilities ?? [
                Capability::OrganisationView,
                Capability::ProjectView,
                Capability::ProjectCreate,
                Capability::ProjectVisibilityUpdate,
            ],
        );

        $this->context->forget();

        return (string) $plaintext;
    }
}
