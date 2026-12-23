<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Readers;

use App\Actions\Fortify\ResetUserPassword;
use App\Auth\ApiTokens;
use App\Auth\Capability;
use App\Auth\OrganisationContext;
use App\Auth\Providers\Bindings;
use App\Auth\Providers\Federation\ReaderSubject;
use App\Auth\Role;
use App\Auth\SessionStamps;
use App\Domains\Domains;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ReaderIdentity;
use App\Models\User;
use App\Support\SecretToken;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\PendingCommand;
use Tests\TestCase;

/**
 * RM-373: an operator can end reader sessions now (§8.12.15).
 *
 * `ReaderSessions::revokeProject()` had no caller, and `revokeIdentity()` was
 * reached only by identity-provider deprovisioning and a password rotation. So
 * an operator who learned that a reader's account was compromised, or that a
 * private project leaked, could not end those sessions. These hold the three
 * ways now offered (the command, the API and the Access page), the capability
 * each asks, that each ends exactly the sessions it names, and the audit.
 */
final class ReaderSessionRevocationTest extends TestCase
{
    use DatabaseTransactions;

    private const string SUBJECT = 'reader@example.test';

    private OrganisationContext $context;

    private Organisation $organisation;

    private Project $project;

    private Project $other;

    private ReaderIdentity $reader;

    private string $bindingId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Cache::flush();
        $this->context = app(OrganisationContext::class);
        $this->context->spanAllOrganisations();

        $this->organisation = Organisation::query()->create([
            'name' => 'Revocation Co',
            'slug' => 'revoke-'.bin2hex(random_bytes(4)),
        ]);
        $this->context->for($this->organisation->id);

        $this->project = Project::query()->create(['slug' => 'leaked-'.bin2hex(random_bytes(3)), 'name' => 'Leaked', 'visibility' => 'members']);
        $this->other = Project::query()->create(['slug' => 'other-'.bin2hex(random_bytes(3)), 'name' => 'Other', 'visibility' => 'members']);

        $this->bindingId = app(Bindings::class)->create(
            scopeType: 'project',
            scopeId: $this->project->id,
            type: 'password',
            name: 'readers',
            secrets: ['password' => 'Reading-Room-42'],
            organisationId: $this->organisation->id,
        );

        $this->reader = $this->identity(self::SUBJECT);

        // Two of the reader's sessions on the leaked project and one elsewhere,
        // and another reader's session on the leaked project.
        $this->openSession($this->project, $this->reader);
        $this->openSession($this->project, $this->reader);
        $this->openSession($this->other, $this->reader);
        $this->openSession($this->project, $this->identity('someone-else@example.test'));
    }

    protected function tearDown(): void
    {
        $this->context->forget();

        parent::tearDown();
    }

    /** 🛑 By project: every session on it ends, and no session on another project. */
    public function test_the_command_signs_every_reader_of_a_project_out(): void
    {
        [$project, $other] = [$this->epoch($this->project), $this->epoch($this->other)];

        $this->revoke(['--project' => $this->project->slug])
            ->expectsOutput('sessions_revoked=3')
            ->assertSuccessful();

        $this->assertSame(0, $this->live($this->project));
        $this->assertSame(1, $this->live($this->other), 'another project\'s readers are untouched');
        // 🛑 RM-747 (§8.12.15): the epoch is what ends grants already in cookies.
        $this->assertGreaterThan($project, $this->epoch($this->project), '🛑 the grants minted before the revocation still verify');
        $this->assertSame($other, $this->epoch($this->other), 'another project\'s grants are untouched');
        $this->assertTrue(DB::table('audit_events')->where('action', 'reader.session.revoked_all')->where('subject_id', $this->project->id)->exists());
    }

    /**
     * 🛑 RM-639 (§8.12.15): a slug two organisations use names no project.
     * The bare slug picked whichever the database returned first, and signed
     * out the wrong organisation's readers while the leaked sessions stayed.
     */
    public function test_a_slug_two_organisations_use_is_refused_and_organisation_slash_project_is_not(): void
    {
        $this->context->spanAllOrganisations();
        $elsewhere = Organisation::query()->create(['name' => 'Elsewhere', 'slug' => 'elsewhere-'.bin2hex(random_bytes(4))]);
        $this->context->for($elsewhere->id);
        Project::query()->create(['slug' => $this->project->slug, 'name' => 'Namesake', 'visibility' => 'members']);
        $this->context->for($this->organisation->id);

        $this->revoke(['--project' => $this->project->slug])->assertFailed();
        $this->assertSame(3, $this->live($this->project), '🛑 an ambiguous slug ended sessions');

        $this->revoke(['--project' => $this->organisation->slug.'/'.$this->project->slug])
            ->expectsOutput('project='.$this->organisation->slug.'/'.$this->project->slug)
            ->expectsOutput('sessions_revoked=3')
            ->assertSuccessful();
    }

    /**
     * 🛑 By the reader as the binding knows them: every session they hold,
     * anywhere, and nobody else's. The subject is digested as sign-in does,
     * because the identity table never holds it.
     */
    public function test_the_command_signs_one_reader_out_by_the_subject_the_binding_knows(): void
    {
        [$project, $other] = [$this->epoch($this->project), $this->epoch($this->other)];

        $this->revoke(['--binding' => Uuid::toText($this->bindingId), '--subject' => self::SUBJECT])
            ->expectsOutput('sessions_revoked=3')
            ->assertSuccessful();

        $this->assertSame(1, $this->live($this->project), 'the other reader keeps reading');
        $this->assertSame(0, $this->live($this->other));
        // 🛑 RM-747: both projects the reader held a session on move.
        $this->assertGreaterThan($project, $this->epoch($this->project));
        $this->assertGreaterThan($other, $this->epoch($this->other));
    }

    /**
     * 🛑 RM-491: a dashboard user's documentation sessions end when their
     * password is reset or changed, on every project, and nobody else's do.
     * The command ends them by the person's email address too.
     */
    public function test_a_password_change_ends_the_users_documentation_sessions(): void
    {
        $user = $this->userWithRole(Role::OrgMember);
        $this->openUserSession($this->project, $user);
        $this->openUserSession($this->other, $user);
        $before = $this->live($this->project);
        [$project, $other] = [$this->epoch($this->project), $this->epoch($this->other)];

        app(ResetUserPassword::class)->reset($user, ['password' => 'Fresh-password-42!', 'password_confirmation' => 'Fresh-password-42!']);

        $this->assertSame(0, DB::table('docs_sessions')->where('user_id', $user->id)->whereNull('revoked_at')->count());
        $this->assertSame($before - 1, $this->live($this->project), 'the readers stay signed in');
        $this->assertTrue(DB::table('audit_events')->where('action', 'reader.session.revoked_user')->where('subject_id', $user->id)->exists());
        // 🛑 RM-747: each project the person held a session on moves.
        $this->assertGreaterThan($project, $this->epoch($this->project));
        $this->assertGreaterThan($other, $this->epoch($this->other));

        $this->openUserSession($this->project, $user);
        $this->revoke(['--user' => $user->email])->expectsOutput('sessions_revoked=1')->assertSuccessful();
        $this->assertSame(0, DB::table('docs_sessions')->where('user_id', $user->id)->whereNull('revoked_at')->count());
    }

    /** The command ends an identity's sessions by its id too, and refuses what it cannot match. */
    public function test_the_command_takes_an_identity_and_refuses_an_ambiguous_or_unknown_one(): void
    {
        $this->revoke(['--identity' => Uuid::toText($this->reader->id)])
            ->expectsOutput('sessions_revoked=3')
            ->assertSuccessful();

        $this->revoke(['--binding' => Uuid::toText($this->bindingId), '--subject' => 'nobody@example.test'])
            ->assertFailed();
        $this->revoke(['--project' => $this->project->slug, '--identity' => Uuid::toText($this->reader->id)])
            ->assertExitCode(2);
        $this->revoke(['--binding' => Uuid::toText($this->bindingId)])
            ->assertExitCode(2);
    }

    /** 🛑 The API ends a project's sessions under `project.visibility.update`, and refuses a token without it. */
    public function test_the_api_signs_every_reader_of_a_project_out(): void
    {
        $url = '/api/v3/projects/'.$this->project->slug.'/reader-sessions/revoke';

        $this->withToken($this->token([Capability::OrganisationView, Capability::ProjectView]))
            ->postJson($url)
            ->assertForbidden();
        $this->assertSame(3, $this->live($this->project));

        $this->withToken($this->token([Capability::OrganisationView, Capability::ProjectView, Capability::ProjectVisibilityUpdate]))
            ->postJson($url, ['reason' => 'leaked link'])
            ->assertOk()
            ->assertExactJson(['data' => ['sessions_revoked' => 3]]);

        $this->assertSame(0, $this->live($this->project));
        $this->assertSame('leaked link', DB::table('docs_sessions')->where('project_id', $this->project->id)->value('revoked_reason'));
    }

    /**
     * 🛑 The API ends one reader's sessions under `organisation.update`, names the
     * person who did it, and answers 404 for another organisation's reader.
     */
    public function test_the_api_signs_one_reader_out_and_names_who_did_it(): void
    {
        $token = $this->token([Capability::OrganisationView, Capability::OrganisationUpdate]);

        $this->withToken($token)
            ->postJson('/api/v3/reader-identities/'.Uuid::toText($this->reader->id).'/sessions/revoke')
            ->assertOk()
            ->assertExactJson(['data' => ['sessions_revoked' => 3]]);

        $audit = DB::table('audit_events')->where('action', 'reader.session.revoked_identity')->where('subject_id', $this->reader->id)->first();
        $this->assertNotNull($audit);
        $this->assertSame('user', $audit->actor_type, 'an operator\'s revocation is theirs, not the system\'s');

        $elsewhere = $this->foreignIdentity();
        $this->withToken($token)
            ->postJson('/api/v3/reader-identities/'.Uuid::toText($elsewhere).'/sessions/revoke')
            ->assertNotFound();
    }

    /** The Access page signs every reader out, for somebody who may change who reads; a member gets 404. */
    public function test_the_access_page_signs_every_reader_out(): void
    {
        $url = '/o/'.$this->organisation->slug.'/projects/'.$this->project->slug.'/access';

        $this->as($this->userWithRole(Role::OrgMember))->post($url.'/reader-sessions/revoke')->assertNotFound();
        $this->assertSame(3, $this->live($this->project));

        $this->as($this->userWithRole(Role::OrgAdmin))->from($url)->post($url.'/reader-sessions/revoke')
            ->assertRedirect($url)
            ->assertSessionHas('status', 'readers-signed-out');

        $this->assertSame(0, $this->live($this->project));
        $this->assertSame(1, $this->live($this->other));
    }

    /**
     * The command, run as the test runs it.
     *
     * Typed here because `artisan()` answers `PendingCommand|int` and §9.4's
     * level 8 refuses a method call on the union.
     *
     * @param  array<string, string>  $options
     */
    private function revoke(array $options): PendingCommand
    {
        /** @var PendingCommand $command */
        $command = $this->artisan('docup:readers:revoke', $options);

        return $command;
    }

    private function identity(string $subject): ReaderIdentity
    {
        $identity = new ReaderIdentity;
        $identity->forceFill([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'binding_id' => $this->bindingId,
            'subject_hash' => ReaderSubject::hash($this->bindingId, $subject),
            'created_at' => now(),
            'updated_at' => now(),
        ])->save();

        return $identity;
    }

    /** @return string raw 16 bytes: a reader identity of another organisation */
    private function foreignIdentity(): string
    {
        $this->context->spanAllOrganisations();
        $elsewhere = Organisation::query()->create(['name' => 'Elsewhere', 'slug' => 'elsewhere-'.bin2hex(random_bytes(4))]);
        $id = Uuid::v7();
        DB::table('reader_identities')->insert([
            'id' => $id,
            'organisation_id' => $elsewhere->id,
            'binding_id' => $this->bindingId,
            'subject_hash' => random_bytes(32),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->context->for($this->organisation->id);

        return $id;
    }

    private function openSession(Project $project, ReaderIdentity $reader): void
    {
        $handle = SecretToken::generate('docup_rsess');

        DB::table('docs_sessions')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'project_id' => $project->id,
            'domain_id' => $this->domainFor($project),
            'reader_identity_id' => $reader->id,
            'handle_hash' => SecretToken::hash($handle),
            'handle_hash_prefix' => SecretToken::prefix($handle),
            'idle_expires_at' => now()->addHour()->format('Y-m-d H:i:s.v'),
            'absolute_expires_at' => now()->addDay()->format('Y-m-d H:i:s.v'),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function openUserSession(Project $project, User $user): void
    {
        $handle = SecretToken::generate('docup_rsess');

        DB::table('docs_sessions')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'project_id' => $project->id,
            'domain_id' => $this->domainFor($project),
            'user_id' => $user->id,
            'handle_hash' => SecretToken::hash($handle),
            'handle_hash_prefix' => SecretToken::prefix($handle),
            'idle_expires_at' => now()->addHour()->format('Y-m-d H:i:s.v'),
            'absolute_expires_at' => now()->addDay()->format('Y-m-d H:i:s.v'),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** @return string raw 16 bytes */
    private function domainFor(Project $project): string
    {
        $host = $project->slug.'.revoke.example.test';
        $existing = DB::table('domains')->where('host', $host)->value('id');

        return is_string($existing) ? $existing : app(Domains::class)->add($this->organisation->id, $host)->id;
    }

    /** The project's `identity_epoch` (§10.8), a term of every grant's combined epoch. */
    private function epoch(Project $project): int
    {
        return (int) DB::table('projects')->where('id', $project->id)->value('identity_epoch');
    }

    private function live(Project $project): int
    {
        return DB::table('docs_sessions')->where('project_id', $project->id)->whereNull('revoked_at')->count();
    }

    /** @param  list<Capability>  $capabilities */
    private function token(array $capabilities): string
    {
        [, $plaintext] = app(ApiTokens::class)->mint(
            user: $this->userWithRole(Role::OrgAdmin),
            organisation: $this->organisation,
            name: 'revoke-'.bin2hex(random_bytes(3)),
            capabilities: $capabilities,
        );

        return (string) $plaintext;
    }

    /** A signed-in request with a fresh step-up stamp, as a session that just signed in has. */
    private function as(User $user): static
    {
        return $this->actingAs($user)->withSession(SessionStamps::fresh());
    }

    private function userWithRole(Role $role): User
    {
        $user = User::factory()->create();
        DB::table('role_assignments')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'subject_type' => 'user',
            'subject_id' => $user->id,
            'role' => $role->value,
            'scope_type' => 'organisation',
            'scope_id' => $this->organisation->id,
            'source' => 'manual',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $user;
    }
}
