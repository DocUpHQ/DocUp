<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Cli;

use App\Auth\OrganisationContext;
use App\Auth\Role;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\PendingCommand;
use Tests\TestCase;

/**
 * The operator commands (O-01, RM-22): the third way in, beside the
 * dashboard and the API, onto the same services.
 *
 * Each test drives a command as an operator would and checks what the
 * service recorded, so a command that printed success and did nothing fails
 * here. The refusals are the point as much as the successes: a command must
 * refuse exactly what the API refuses, with the same reason code.
 */
final class AccessCommandsTest extends TestCase
{
    use DatabaseTransactions;

    private OrganisationContext $context;

    private User $owner;

    private Organisation $organisation;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->context = app(OrganisationContext::class);
        $this->context->spanAllOrganisations();

        $this->owner = User::query()->create([
            'name' => 'Owner',
            'email' => 'cli-owner-'.bin2hex(random_bytes(4)).'@example.test',
            'password' => 'x',
        ]);
        $this->grant($this->owner, Role::InstallationOwner, null, null);

        $this->organisation = Organisation::query()->create([
            'slug' => 'cli-'.bin2hex(random_bytes(4)),
            'name' => 'CLI Co',
            'default_timezone' => 'UTC',
        ]);

        $this->context->for($this->organisation->id);
        $this->project = Project::query()->create([
            'slug' => 'manual-'.bin2hex(random_bytes(3)),
            'name' => 'The Manual',
            'visibility' => 'public',
        ]);

        $this->context->forget();
    }

    protected function tearDown(): void
    {
        $this->context->forget();

        parent::tearDown();
    }

    /**
     * The access walk through the CLI: a binding is created in draft and
     * cannot be activated without a test login; a policy and a rule are
     * written and the rule removed; a share link is issued once and revoked.
     */
    public function test_the_access_walk_runs_through_the_commands(): void
    {
        $binding = $this->createBinding();

        $this->command('docup:auth:transition', ['binding' => $binding, 'state' => 'verifying'])->assertSuccessful();
        $this->command('docup:auth:transition', ['binding' => $binding, 'state' => 'active'])
            ->expectsOutputToContain('binding.transition_not_permitted')
            ->assertFailed();
        $this->assertSame('verifying', DB::table('auth_provider_bindings')->where('id', Uuid::toBytes($binding))->value('state'));

        $this->command('docup:policy:create', ['project' => $this->reference(), '--as' => $this->owner->email])->assertSuccessful();
        $this->assertSame(1, DB::table('reader_policies')->where('project_id', $this->project->id)->count());

        $generation = $this->generation();
        $this->assertSame(0, Artisan::call('docup:policy:rule-add', [
            'project' => $this->reference(),
            'label' => 'everyone',
            '--requirement' => '{"leaf":"public"}',
            '--json' => true,
        ]));
        $rule = json_decode(Artisan::output(), true);
        $this->assertIsArray($rule);
        $this->assertSame('everyone', $rule['data']['label'] ?? null);
        $this->assertGreaterThan($generation, $this->generation(), 'a rule write moves the policy generation');

        $this->command('docup:policy:rule-remove', ['project' => $this->reference(), 'rule' => $rule['data']['id']])->assertSuccessful();
        $policy = DB::table('reader_policies')->where('project_id', $this->project->id)->value('id');
        $this->assertSame(0, DB::table('reader_policy_rules')->where('policy_id', $policy)->count());

        $this->command('docup:share-links:issue', [
            'project' => $this->reference(),
            'binding' => $binding,
            'label' => 'no expiry',
        ])->expectsOutputToContain('credential.share_link_needs_expiry')->assertFailed();

        $this->assertSame(0, Artisan::call('docup:share-links:issue', [
            'project' => $this->reference(),
            'binding' => $binding,
            'label' => 'for the auditors',
            '--expires' => '+7 days',
            '--json' => true,
        ]));
        $issued = json_decode(Artisan::output(), true);
        $this->assertIsArray($issued);
        $this->assertStringStartsWith('docup_link', (string) ($issued['secret'] ?? ''));

        $stored = DB::table('reader_credentials')->where('id', Uuid::toBytes((string) $issued['id']))->first();
        $this->assertNotNull($stored);
        $this->assertStringNotContainsString((string) $issued['secret'], json_encode((array) $stored, JSON_INVALID_UTF8_SUBSTITUTE) ?: '', '🛑 only the hash is stored');

        $this->command('docup:share-links:revoke', ['project' => $this->reference(), 'credential' => $issued['id']])->assertSuccessful();
        $this->assertNotNull(DB::table('reader_credentials')->where('id', Uuid::toBytes((string) $issued['id']))->value('revoked_at'));
    }

    /**
     * 🛑 RM-640 (§8.12.16): a protection asked for and not readable refuses
     * the command. An empty password and `--max-uses=five` were dropped, and
     * a working link to private documentation was printed with neither.
     */
    public function test_an_unreadable_password_or_limit_issues_no_link(): void
    {
        $binding = $this->createBinding();
        $issue = ['project' => $this->reference(), 'binding' => $binding, 'label' => 'guarded', '--expires' => '+7 days'];

        $this->command('docup:share-links:issue', [...$issue, '--password' => true])
            ->expectsQuestion('password', '')
            ->expectsOutputToContain('no password was read')
            ->assertExitCode(2);

        $this->command('docup:share-links:issue', [...$issue, '--max-uses' => 'five'])
            ->expectsOutputToContain('--max-uses must be a whole number')
            ->assertExitCode(2);

        $this->assertSame(0, DB::table('reader_credentials')->where('project_id', $this->project->id)->count(), '🛑 an unguarded link was issued');

        $this->command('docup:policy:create', ['project' => $this->reference()])->assertSuccessful();
        $this->command('docup:policy:rule-add', [
            'project' => $this->reference(),
            'label' => 'first',
            '--requirement' => '{"leaf":"public"}',
            '--position' => 'first',
        ])->assertExitCode(2);

        $policy = DB::table('reader_policies')->where('project_id', $this->project->id)->value('id');
        $this->assertSame(0, DB::table('reader_policy_rules')->where('policy_id', $policy)->count());
    }

    /** 🛑 §8.12.7: the CLI refuses an unsatisfiable rule with the API's reason code, and stores nothing. */
    public function test_an_unsatisfiable_rule_is_refused_with_its_reason(): void
    {
        $this->command('docup:policy:create', ['project' => $this->reference()])->assertSuccessful();

        $this->command('docup:policy:rule-add', [
            'project' => $this->reference(),
            'label' => 'nobody can meet this',
            '--requirement' => '{"leaf":"no-such-leaf"}',
        ])->expectsOutputToContain('requirement.malformed')->assertFailed();

        $policy = DB::table('reader_policies')->where('project_id', $this->project->id)->value('id');
        $this->assertSame(0, DB::table('reader_policy_rules')->where('policy_id', $policy)->count());
    }

    /** 🛑 A secret is read from a prompt, never from the command line, and never printed back. */
    public function test_a_binding_secret_is_read_and_sealed(): void
    {
        $canary = 'canary-'.bin2hex(random_bytes(8));

        $this->command('docup:auth:create', [
            'project' => $this->reference(),
            'type' => 'shared_link',
            'name' => 'sealed',
            '--shareable' => true,
            '--secret' => ['note'],
        ])
            ->expectsQuestion('note', $canary)
            ->doesntExpectOutputToContain($canary)
            ->assertSuccessful();

        $row = DB::table('auth_provider_bindings')->where('name', 'sealed')->first(['ciphertext']);
        $this->assertNotNull($row);
        $this->assertIsString($row->ciphertext);
        $this->assertStringNotContainsString($canary, $row->ciphertext);
    }

    /** 🛑 §8.13.6: the first token is minted by supported means, and never exceeds its holder. */
    public function test_a_token_is_minted_within_its_holders_authority(): void
    {
        $member = User::query()->create([
            'name' => 'Member',
            'email' => 'cli-member-'.bin2hex(random_bytes(4)).'@example.test',
            'password' => 'x',
        ]);
        $this->grant($member, Role::OrgMember, $this->organisation->id, $this->organisation->id);

        $this->command('docup:tokens:create', [
            'email' => $member->email,
            'organisation' => $this->organisation->slug,
            '--capability' => ['project.visibility.update'],
        ])->assertFailed();

        $this->assertSame(0, Artisan::call('docup:tokens:create', [
            'email' => $member->email,
            'organisation' => $this->organisation->slug,
            '--capability' => ['organisation.view', 'project.view'],
            '--json' => true,
        ]));
        $minted = json_decode(Artisan::output(), true);
        $this->assertIsArray($minted);

        $this->withToken((string) $minted['token'])->getJson('/api/v3/projects')->assertOk();
    }

    /**
     * 🛑 §8.2.4: an invitation from the CLI is accepted through its page — the
     * account created, the role granted from the invitation, the link spent.
     */
    public function test_an_invitation_is_issued_and_accepted(): void
    {
        $email = 'cli-invitee-'.bin2hex(random_bytes(4)).'@example.test';
        $url = $this->invite($email, 'org_admin');
        $path = (string) parse_url($url, PHP_URL_PATH);

        $this->get($path)->assertOk()->assertSee('Auth\/AcceptInvitation', false);

        $this->post($path, ['name' => 'Invitee', 'password' => 'A long and unusual passphrase 42', 'password_confirmation' => 'A long and unusual passphrase 42'])
            ->assertRedirect(route('dashboard'));

        $user = User::query()->where('email', $email)->first();
        $this->assertNotNull($user);
        $this->assertAuthenticatedAs($user);
        $this->assertTrue(
            DB::table('role_assignments')
                ->where('subject_id', $user->id)
                ->where('role', 'org_admin')
                ->where('source', 'invite')
                ->exists(),
        );

        auth()->logout();
        $this->get($path)->assertNotFound();
    }

    /** 🛑 The link is not a password reset: an existing account must sign in first. */
    public function test_an_invitation_never_sets_a_password_on_an_existing_account(): void
    {
        $existing = User::query()->create([
            'name' => 'Existing',
            'email' => 'cli-existing-'.bin2hex(random_bytes(4)).'@example.test',
            'password' => Hash::make('the original password'),
        ]);
        $path = (string) parse_url($this->invite($existing->email, 'org_member'), PHP_URL_PATH);

        $this->post($path, ['name' => 'Attacker', 'password' => 'a password the holder chose'])
            ->assertRedirect(route('login'));

        $existing->refresh();
        $this->assertTrue(Hash::check('the original password', $existing->password));
        $this->assertGuest();
    }

    /** 🛑 §8.2.4: a forwarded link grants the person it was forwarded to nothing. */
    public function test_an_invitation_for_another_address_grants_nothing(): void
    {
        $path = (string) parse_url($this->invite('cli-someone-'.bin2hex(random_bytes(4)).'@example.test', 'org_admin'), PHP_URL_PATH);
        $other = User::query()->create([
            'name' => 'Other',
            'email' => 'cli-other-'.bin2hex(random_bytes(4)).'@example.test',
            'password' => 'x',
        ]);

        $this->actingAs($other)->post($path)->assertSessionHasErrors('invitation');

        $this->assertFalse(DB::table('role_assignments')->where('subject_id', $other->id)->exists());
    }

    public function test_an_ambiguous_project_slug_is_refused(): void
    {
        $this->context->spanAllOrganisations();
        $second = Organisation::query()->create([
            'slug' => 'cli-b-'.bin2hex(random_bytes(4)),
            'name' => 'CLI B',
            'default_timezone' => 'UTC',
        ]);
        $this->context->for($second->id);
        Project::query()->create(['slug' => $this->project->slug, 'name' => 'Same slug', 'visibility' => 'public']);
        $this->context->forget();

        $this->command('docup:policy:show', ['project' => $this->project->slug])
            ->expectsOutputToContain('organisation/project')
            ->assertFailed();

        $this->command('docup:policy:show', ['project' => $this->reference()])->assertSuccessful();
    }

    private function createBinding(): string
    {
        $this->assertSame(0, Artisan::call('docup:auth:create', [
            'project' => $this->reference(),
            'type' => 'shared_link',
            'name' => 'auditors',
            '--shareable' => true,
            '--json' => true,
        ]));
        $created = json_decode(Artisan::output(), true);
        $this->assertIsArray($created);
        $this->assertSame('draft', $created['data']['state'] ?? null);

        return (string) $created['data']['id'];
    }

    private function invite(string $email, string $role): string
    {
        $this->assertSame(0, Artisan::call('docup:users:invite', [
            'email' => $email,
            'organisation' => $this->organisation->slug,
            'role' => $role,
            '--as' => $this->owner->email,
            '--json' => true,
        ]));
        $issued = json_decode(Artisan::output(), true);
        $this->assertIsArray($issued);

        return (string) $issued['url'];
    }

    private function reference(): string
    {
        return $this->organisation->slug.'/'.$this->project->slug;
    }

    private function generation(): int
    {
        return (int) DB::table('projects')->where('id', $this->project->id)->value('policy_generation');
    }

    private function grant(User $user, Role $role, ?string $organisationId, ?string $scopeId): void
    {
        DB::table('role_assignments')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => $organisationId,
            'subject_type' => 'user',
            'subject_id' => $user->id,
            'scope_type' => $role->scope()->value,
            'scope_id' => $scopeId,
            'role' => $role->value,
            'source' => 'manual',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * `$this->artisan()`, narrowed: it answers an int only when output mocking
     * is off, which it never is here.
     *
     * @param  array<string, mixed>  $parameters
     */
    private function command(string $name, array $parameters = []): PendingCommand
    {
        $pending = $this->artisan($name, $parameters);
        $this->assertInstanceOf(PendingCommand::class, $pending);

        return $pending;
    }
}
