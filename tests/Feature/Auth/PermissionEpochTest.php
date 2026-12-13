<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Auth\InstallationOwners;
use App\Auth\Invitations;
use App\Auth\OrganisationContext;
use App\Auth\Role;
use App\Auth\RoleAssignments;
use App\Auth\Scope;
use App\Auth\SessionStamps;
use App\Http\Middleware\EnforceSessionLifetime;
use App\Http\Middleware\RegenerateSessionOnPrivilegeChange;
use App\Listeners\StampAuthenticatedSession;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\RoleAssignment;
use App\Models\User;
use App\Organisations\Teams;
use Illuminate\Auth\Events\Login;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Session;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Readers\ReaderSessionTest;
use Tests\TestCase;

/**
 * 🛑 §10.8's `permission_epoch`, live since Phase 40 (RM-79, C-04).
 *
 * §8.13.3: "identifier regenerated on authentication and on privilege change,
 * with a permission epoch compared on every request". Three things have to be
 * true for that sentence, and each has its tests here:
 *
 * - **every privilege change bumps, as far as it reaches.** A role granted or
 *   revoked at each scope, through each path that writes one (the service, an
 *   invitation, the installer), a team joined or left, and §8.2.9's
 *   inheritance flag. Each moves the person's counter, which their dashboard
 *   sessions are stamped with, and the counter of every project whose readers
 *   it can re-level, which is a term of the grant. Nothing else moves, because
 *   a bump costs every reader of the project it touches one session read.
 * - **the dashboard compares on every request**, and gives the session a new
 *   identifier when its stamp is not the person's current epoch;
 * - **a login stamps the identifier it issues**, so there is something to
 *   compare.
 *
 * The reader half, a revoked role refused on the reader's next request, is
 * proved over real HTTP by
 * {@see ReaderSessionTest::test_a_dashboard_role_revoked_mid_session_denies_on_the_next_request()}.
 */
final class PermissionEpochTest extends TestCase
{
    use DatabaseTransactions;

    private OrganisationContext $context;

    private Organisation $organisation;

    private Project $docs;

    private Project $api;

    /** In another organisation, so an organisation-wide bump must miss it. */
    private Project $foreign;

    private User $holder;

    /** Never given anything, so every counter of theirs must stay put. */
    private User $bystander;

    protected function setUp(): void
    {
        parent::setUp();

        $this->context = app(OrganisationContext::class);
        $this->context->spanAllOrganisations();

        $nonce = bin2hex(random_bytes(4));

        $this->organisation = Organisation::query()->create([
            'name' => 'Permission Co',
            'slug' => 'permission-'.$nonce,
        ]);

        $elsewhere = Organisation::query()->create([
            'name' => 'Elsewhere Co',
            'slug' => 'elsewhere-'.$nonce,
        ]);

        $this->context->for($elsewhere->id);
        $this->foreign = Project::query()->create(['slug' => 'docs', 'name' => 'Docs']);

        /*
         * Left declared for this organisation: the invitation and team
         * services query organisation-scoped models, as their callers'
         * requests would have declared it.
         */
        $this->context->for($this->organisation->id);
        $this->docs = Project::query()->create(['slug' => 'docs', 'name' => 'Docs']);
        $this->api = Project::query()->create(['slug' => 'api', 'name' => 'API']);

        $this->holder = $this->user('holder-'.$nonce);
        $this->bystander = $this->user('bystander-'.$nonce);
    }

    protected function tearDown(): void
    {
        $this->context->forget();

        parent::tearDown();
    }

    // ------------------------------------------------- every change, its reach

    /**
     * 🛑 A project role reaches one project: its holder moves, and so does
     * that project, whose counter is the term the grant carries.
     */
    public function test_granting_a_project_role_bumps_its_holder_and_that_project_only(): void
    {
        $before = $this->epochs();

        $this->grantTo($this->holder, Role::ProjectReader, Scope::Project, $this->docs->id);

        $this->assertSame(
            ['holder' => 1, 'bystander' => 0, 'docs' => 1, 'api' => 0, 'foreign' => 0],
            $this->moved($before),
        );
    }

    /**
     * 🛑 The revoke Phase 40's exit criterion is about, at organisation scope:
     * every project of the organisation moves and no other organisation's
     * does. The row goes, and the revocation is audited by the service,
     * because nothing that calls it knows more about the revocation than it
     * does.
     */
    public function test_revoking_an_organisation_role_bumps_every_project_of_that_organisation(): void
    {
        $assignment = $this->grantTo($this->holder, Role::OrgMember, Scope::Organisation, $this->organisation->id);

        $before = $this->epochs();

        $this->assignments()->revoke($assignment, actorId: $this->bystander->id);

        $this->assertSame(
            ['holder' => 1, 'bystander' => 0, 'docs' => 1, 'api' => 1, 'foreign' => 0],
            $this->moved($before),
        );

        $this->assertFalse(RoleAssignment::query()->whereKey($assignment->id)->exists());

        $this->assertTrue(
            DB::table('audit_events')
                ->where('organisation_id', $this->organisation->id)
                ->where('action', 'role.revoked')
                ->where('subject_id', $assignment->id)
                ->exists(),
            '§8.22: a revoked role is an audited event',
        );
    }

    /**
     * An installation role reaches every project in every organisation, and
     * the installer's grant is one. Its re-run grants nothing, so it must move
     * nothing either.
     */
    public function test_the_installer_grant_bumps_every_project_once(): void
    {
        $owners = app(InstallationOwners::class);

        $before = $this->epochs();
        $owners->grant($this->holder, 'test');

        $this->assertSame(
            ['holder' => 1, 'bystander' => 0, 'docs' => 1, 'api' => 1, 'foreign' => 1],
            $this->moved($before),
        );

        $before = $this->epochs();
        $owners->grant($this->holder, 'test');

        $this->assertSame(
            ['holder' => 0, 'bystander' => 0, 'docs' => 0, 'api' => 0, 'foreign' => 0],
            $this->moved($before),
            'an idempotent re-run grants nothing, so it bumps nothing',
        );
    }

    /** An accepted invitation is a granted role: the newcomer and the project it names move. */
    public function test_accepting_an_invitation_bumps_the_newcomer_and_the_project_it_names(): void
    {
        // RM-189: the inviter must be able to grant the role. An administrator
        // made here, before the epochs are read, so the grant does not count.
        $inviter = $this->user('inviter-'.bin2hex(random_bytes(4)));
        $this->grantTo($inviter, Role::OrgAdmin, Scope::Organisation, $this->organisation->id);

        [, $code] = app(Invitations::class)->issue(
            $this->organisation,
            $this->holder->email,
            Role::ProjectWriter,
            $inviter,
            Scope::Project,
            $this->docs->id,
        );

        $before = $this->epochs();

        app(Invitations::class)->accept($code, $this->holder);

        $this->assertSame(
            ['holder' => 1, 'bystander' => 0, 'docs' => 1, 'api' => 0, 'foreign' => 0],
            $this->moved($before),
        );
    }

    /**
     * 🛑 §8.2.9's flag adds or removes every organisation role on a project
     * without touching a row of `role_assignments`. That is a privilege change
     * for each organisation-role holder and a level change for their readers,
     * so the holders and that project move.
     */
    public function test_changing_role_inheritance_bumps_the_project_and_the_organisation_role_holders(): void
    {
        $this->grantTo($this->holder, Role::OrgMember, Scope::Organisation, $this->organisation->id);

        $before = $this->epochs();

        $this->docs->setOrganisationRoleInheritance(false);

        $this->assertSame(
            ['holder' => 1, 'bystander' => 0, 'docs' => 1, 'api' => 0, 'foreign' => 0],
            $this->moved($before),
        );
    }

    /**
     * A team membership is a privilege, because §8.7.8 decides component
     * mounts by it, so joining, leaving and the team's deletion each move the
     * member. No project moves: §12.3 reads no team, so no reader's level can
     * depend on one.
     */
    public function test_team_membership_changes_bump_the_member_and_no_project(): void
    {
        // Teams admits only somebody who already holds a role in the organisation.
        $this->grantTo($this->holder, Role::OrgMember, Scope::Organisation, $this->organisation->id);

        $teams = app(Teams::class);
        $team = $teams->create($this->organisation->id, 'Writers', 'writers');
        $memberOnly = ['holder' => 1, 'bystander' => 0, 'docs' => 0, 'api' => 0, 'foreign' => 0];

        $before = $this->epochs();
        $member = $teams->addMember($team, $this->holder);
        $this->assertSame($memberOnly, $this->moved($before), 'joining');

        $before = $this->epochs();
        $teams->removeMember($member);
        $this->assertSame($memberOnly, $this->moved($before), 'leaving');

        $teams->addMember($team, $this->holder);

        $before = $this->epochs();
        $teams->delete($team);
        $this->assertSame($memberOnly, $this->moved($before), 'the team going');
    }

    /** §10.1's CHECK constraint, refused before the write rather than by it. */
    public function test_a_scope_without_its_identifier_is_refused_before_anything_moves(): void
    {
        $before = $this->epochs();

        try {
            $this->grantTo($this->holder, Role::ProjectReader, Scope::Project, null);

            $this->fail('a project-scope grant naming no project was written');
        } catch (\InvalidArgumentException) {
            // Refused, which is the point; what follows is what it left behind.
        }

        $this->assertFalse(RoleAssignment::query()->where('subject_id', $this->holder->id)->exists());
        $this->assertSame(
            ['holder' => 0, 'bystander' => 0, 'docs' => 0, 'api' => 0, 'foreign' => 0],
            $this->moved($before),
        );
    }

    /** §8.22.5: the bump is audited with fixed vocabulary and a count, never the people. */
    public function test_the_bump_is_audited_with_its_cause_and_reach(): void
    {
        $this->grantTo($this->holder, Role::ProjectReader, Scope::Project, $this->docs->id);

        $event = DB::table('audit_events')
            ->where('organisation_id', $this->organisation->id)
            ->where('action', 'epoch.bumped')
            ->orderByDesc('sequence')
            ->first();

        $this->assertNotNull($event);
        $this->assertSame('project', $event->subject_type);
        $this->assertSame($this->docs->id, $event->subject_id);

        /** @var array<string, mixed> $payload */
        $payload = json_decode((string) $event->payload, true);

        $this->assertSame('permission_epoch', $payload['epoch'] ?? null);
        $this->assertSame(RoleAssignments::CAUSE, $payload['cause'] ?? null);
        $this->assertSame('project', $payload['reach'] ?? null);
        $this->assertSame(1, $payload['users'] ?? null);
        $this->assertStringNotContainsString(bin2hex($this->holder->id), (string) $event->payload);
    }

    // ------------------------------------------------ compared on every request

    /**
     * 🛑 §8.13.3: a session issued under an older epoch gets a new identifier,
     * and the old one stops existing. The person stays signed in; the
     * identifier they were signed in under does not.
     */
    public function test_a_session_stamped_under_an_older_epoch_is_regenerated(): void
    {
        $user = $this->holder->refresh();
        [$handler, $session, $request] = $this->sessionStamped(SessionStamps::permissionEpochOf($user));
        $issued = $session->getId();
        $token = $session->token();

        // Somebody else's request changes this person's privileges.
        $this->grantTo($user, Role::ProjectReader, Scope::Project, $this->docs->id);

        $this->be($user->refresh());
        $this->through($request);

        $this->assertNotSame($issued, $session->getId(), '🛑 §8.13.3: the identifier changes with the privilege');
        $this->assertSame('', $handler->read($issued), '🛑 and the old identifier no longer opens the session');
        $this->assertNotSame($token, $session->token(), 'the CSRF token goes with it, as at login');
        $this->assertSame(SessionStamps::permissionEpochOf($user), $session->get(SessionStamps::PERMISSION_EPOCH));
        $this->assertSame('kept', $session->get('docup.test.marker'), 'the attributes survive: nobody is signed out');
    }

    /** A current stamp keeps its identifier: no change, no churn. */
    public function test_a_session_stamped_with_the_current_epoch_keeps_its_identifier(): void
    {
        $user = $this->holder->refresh();
        [, $session, $request] = $this->sessionStamped(SessionStamps::permissionEpochOf($user));
        $issued = $session->getId();
        $token = $session->token();

        $this->be($user);
        $this->through($request);

        $this->assertSame($issued, $session->getId());
        $this->assertSame($token, $session->token());
    }

    /**
     * 🛑 No stamp at all reads as a change: a session issued before this
     * control existed, or by a path that forgot to stamp. {@see SessionStamps}
     * promises the fail-closed reading of every stamp it names.
     */
    public function test_a_session_with_no_permission_stamp_is_regenerated(): void
    {
        $user = $this->holder->refresh();
        [$handler, $session, $request] = $this->sessionStamped(null);
        $issued = $session->getId();

        $this->be($user);
        $this->through($request);

        $this->assertNotSame($issued, $session->getId());
        $this->assertSame('', $handler->read($issued));
        $this->assertSame(SessionStamps::permissionEpochOf($user), $session->get(SessionStamps::PERMISSION_EPOCH));
    }

    /** Nobody signed in, nothing to regenerate and nothing written. */
    public function test_a_guest_session_is_left_alone(): void
    {
        [, $session, $request] = $this->sessionStamped(null);
        $issued = $session->getId();

        $this->through($request);

        $this->assertSame($issued, $session->getId());
        $this->assertFalse($session->has(SessionStamps::PERMISSION_EPOCH));
    }

    /**
     * 🛑 "Compared on every request": registered on the whole `web` group, and
     * after the lifetime check, because an expired session is ended rather
     * than given a new identifier.
     */
    public function test_the_comparison_is_on_the_whole_dashboard_group_after_the_lifetime_check(): void
    {
        // The HTTP kernel copies its groups to the router when it is built,
        // and a test that sends no request has not built it yet.
        app(Kernel::class);

        $web = app(Router::class)->getMiddlewareGroups()['web'] ?? [];

        $this->assertContains(RegenerateSessionOnPrivilegeChange::class, $web);
        $this->assertGreaterThan(
            array_search(EnforceSessionLifetime::class, $web, true),
            array_search(RegenerateSessionOnPrivilegeChange::class, $web, true),
        );
    }

    /**
     * 🛑 The whole path, through the `web` group: a privilege change made in
     * somebody else's request regenerates this person's session on their next
     * request, and a request with no change does not. Observed through the
     * CSRF token, which `regenerate()` replaces along with the identifier and
     * which nothing else on this path touches.
     */
    public function test_a_privilege_change_regenerates_the_dashboard_session_on_the_next_request(): void
    {
        $this->grantTo($this->holder, Role::OrgAdmin, Scope::Organisation, $this->organisation->id);

        $this->context->forget();
        $this->actingAs($this->holder->refresh());

        $url = "/o/{$this->organisation->slug}/projects/docs";

        // The facade, not the `session()` helper. The helper returns the
        // SessionManager, and Larastan works out a manager's forwarded
        // methods by building its driver: an encrypted session store, which
        // needs APP_KEY. CI runs static analysis before it generates a key,
        // so the helper made that job stop with an internal error. The
        // facade declares `token()`, so nothing is built to analyse it.
        $this->get($url)->assertOk();
        $issued = Session::token();

        $this->get($url)->assertOk();
        $this->assertSame($issued, Session::token(), 'no privilege change, no new identifier');

        $this->grantTo($this->holder, Role::ProjectAdmin, Scope::Project, $this->docs->id);

        // The session guard reads the user row afresh on every request. This
        // test's guard holds this instance, so it is refreshed in place.
        $this->holder->refresh();

        $this->get($url)->assertOk();

        $this->assertNotSame($issued, Session::token(), '🛑 §8.13.3: regenerated on privilege change');
        $this->assertSame(
            SessionStamps::permissionEpochOf($this->holder),
            session(SessionStamps::PERMISSION_EPOCH),
        );
    }

    /**
     * 🛑 A login stamps the identifier it issues with the person's epoch, so
     * the first request after it compares equal and keeps that identifier.
     */
    public function test_logging_in_stamps_the_session_with_the_persons_epoch(): void
    {
        // Moved off the column's default, so a stamp of the default would fail.
        $this->grantTo($this->holder, Role::ProjectReader, Scope::Project, $this->docs->id);
        $user = $this->holder->refresh();

        (new StampAuthenticatedSession)->handle(new Login('web', $user, false));

        $this->assertSame(SessionStamps::permissionEpochOf($user), Session::get(SessionStamps::PERMISSION_EPOCH));
        $this->assertSame(
            (int) DB::table('users')->where('id', $user->id)->value('permission_epoch'),
            Session::get(SessionStamps::PERMISSION_EPOCH),
        );
    }

    // ---------------------------------------------------------------- fixtures

    private function assignments(): RoleAssignments
    {
        return app(RoleAssignments::class);
    }

    /** @param  string|null  $scopeId  raw 16 bytes */
    private function grantTo(User $user, Role $role, Scope $scope, ?string $scopeId): RoleAssignment
    {
        return $this->assignments()->grant(
            user: $user,
            role: $role,
            scope: $scope,
            scopeId: $scopeId,
            organisationId: $this->organisation->id,
            source: 'manual',
        );
    }

    /**
     * Every counter this file asserts about, by name.
     *
     * @return array<string, int>
     */
    private function epochs(): array
    {
        $ofUser = static fn (User $user): int => (int) DB::table('users')
            ->where('id', $user->id)
            ->value('permission_epoch');

        $ofProject = static fn (Project $project): int => (int) DB::table('projects')
            ->where('id', $project->id)
            ->value('permission_epoch');

        return [
            'holder' => $ofUser($this->holder),
            'bystander' => $ofUser($this->bystander),
            'docs' => $ofProject($this->docs),
            'api' => $ofProject($this->api),
            'foreign' => $ofProject($this->foreign),
        ];
    }

    /**
     * How far each counter has moved since `$before`.
     *
     * @param  array<string, int>  $before
     * @return array<string, int>
     */
    private function moved(array $before): array
    {
        $moved = [];

        foreach ($this->epochs() as $counter => $value) {
            $moved[$counter] = $value - ($before[$counter] ?? 0);
        }

        return $moved;
    }

    /**
     * A session as the previous request left it: started, carrying a marker
     * and the given stamp, saved under its identifier, and started again,
     * with a request that holds it.
     *
     * @return array{0: ArraySessionHandler, 1: Store, 2: Request}
     */
    private function sessionStamped(?int $stamp): array
    {
        $handler = new ArraySessionHandler(120);
        $session = new Store('docup_test_session', $handler);

        $session->start();
        $session->put('docup.test.marker', 'kept');

        if ($stamp !== null) {
            $session->put(SessionStamps::PERMISSION_EPOCH, $stamp);
        }

        $session->save();
        $session->start();

        $request = Request::create('/');
        $request->setLaravelSession($session);

        return [$handler, $session, $request];
    }

    private function through(Request $request): void
    {
        (new RegenerateSessionOnPrivilegeChange)->handle(
            $request,
            static fn (Request $passed): Response => new Response('passed'),
        );
    }

    private function user(string $label): User
    {
        return User::query()->create([
            'name' => ucfirst($label),
            'email' => $label.'@example.test',
            'password' => 'x',
        ]);
    }
}
