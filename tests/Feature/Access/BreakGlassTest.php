<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Access;

use App\Access\AccessReason;
use App\Access\AccessRequest;
use App\Access\AccessSurface;
use App\Access\BreakGlass;
use App\Access\BreakGlassRefused;
use App\Access\BreakGlassRejection;
use App\Access\ComponentCeiling;
use App\Access\EffectiveAccess;
use App\Access\ReaderContext;
use App\Access\ReaderPolicy;
use App\Auth\AccessLevel;
use App\Auth\OrganisationContext;
use App\Auth\Role;
use App\Auth\RoleAssignments;
use App\Auth\SessionStamps;
use App\Models\BreakGlassGrant;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\RoleAssignment;
use App\Models\User;
use App\Notifications\BreakGlassOpened;
use App\Support\Uuid;
use Illuminate\Auth\Events\Login;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Session;
use Inertia\Testing\AssertableInertia;
use Laravel\Fortify\Events\TwoFactorAuthenticationConfirmed;
use PragmaRX\Google2FA\Google2FA;
use Tests\Support\AbuseCorpus;
use Tests\TestCase;

/**
 * 🛑 §8.12.20's break-glass read override, and §17's exit criterion:
 * "Break-glass requires MFA, step-up and a reason, is rate-limited to 3/hour
 * and alerts."
 *
 * > "An installation-owner **break-glass** read override MUST exist behind MFA,
 * > step-up re-authentication and a mandatory reason, rate-limited to 3/hour,
 * > raising an operator alert and audited."
 *
 * Five requirements in one sentence, and this file asserts each of them refuses
 * when unmet — plus the three things about the *decision* side that keep the
 * override honest: it is distinguishable from an ordinary allow, it can never
 * be publicly cached, and it cannot override an outage.
 */
final class BreakGlassTest extends TestCase
{
    use DatabaseTransactions;

    private OrganisationContext $context;

    private Organisation $organisation;

    private Project $project;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();

        $this->context = app(OrganisationContext::class);
        $this->context->spanAllOrganisations();

        $this->organisation = Organisation::query()->create([
            'name' => 'Break Glass Fixture',
            'slug' => 'bg-'.bin2hex(random_bytes(4)),
        ]);

        $this->context->for($this->organisation->id);

        $this->project = Project::query()->create([
            'organisation_id' => $this->organisation->id,
            'name' => 'Handbook',
            'slug' => 'handbook-'.bin2hex(random_bytes(4)),
            'visibility' => 'members',
        ]);

        $this->owner = $this->ownerWithEverything();
    }

    protected function tearDown(): void
    {
        $this->context->forget();

        parent::tearDown();
    }

    // ----------------------------------------- C-17: the design notes

    /**
     * 🛑 §8.12.20's "behind MFA" is asked of the SESSION (C-17, §9.4's
     * `authz-009`).
     *
     * `two_factor_confirmed_at` says the account has a second factor. Were
     * that all break-glass asked, a session that began before its owner
     * enrolled, or one a remember-me cookie restored, would open a window on
     * a password alone.
     */
    public function test_an_enrolled_owner_whose_session_never_used_the_factor_is_refused(): void
    {
        $this->assertSame(
            BreakGlassRejection::SecondFactorNotProven->value,
            AbuseCorpus::expect('authz-009'),
        );

        Session::forget(SessionStamps::SECOND_FACTOR_AT);

        $this->refuses(
            $this->owner,
            BreakGlassRejection::SecondFactorNotProven,
            'an enrolled owner opened a window from a session that never presented the factor',
        );

        /* The positive control: the same owner, once the session has used it. */
        $this->proveSecondFactor();

        $grant = app(BreakGlass::class)->open($this->owner, $this->project, $this->reason());

        $this->assertNull($grant->closed_at);
    }

    /**
     * 🛑 The stamp comes from the second factor and from nothing else.
     *
     * A real Fortify challenge, answered with a real TOTP code, stamps the
     * session; so does the code that confirms enrolment. A password sign-in
     * fires `Login` and must not, because that is exactly the session
     * §8.12.20 refuses.
     */
    public function test_only_the_second_factor_stamps_the_session(): void
    {
        Session::forget(SessionStamps::SECOND_FACTOR_AT);

        event(new Login('web', $this->owner, false));

        $this->assertNull(
            Session::get(SessionStamps::SECOND_FACTOR_AT),
            '🛑 a password sign-in was recorded as a second factor',
        );

        event(new TwoFactorAuthenticationConfirmed($this->owner));

        $this->assertIsInt(Session::get(SessionStamps::SECOND_FACTOR_AT), 'confirming enrolment proves the factor');

        Session::forget(SessionStamps::SECOND_FACTOR_AT);
        $this->context->forget();

        $google = app(Google2FA::class);
        $secret = $google->generateSecretKey();

        $this->owner->forceFill([
            'two_factor_secret' => encrypt($secret),
            'two_factor_confirmed_at' => now(),
        ])->save();

        $response = $this
            ->withSession(['login.id' => $this->owner->getKey(), 'login.remember' => false])
            ->post('/two-factor-challenge', ['code' => $google->getCurrentOtp($secret)]);

        $response->assertRedirect();
        $this->assertAuthenticatedAs($this->owner);
        $this->assertIsInt(
            session(SessionStamps::SECOND_FACTOR_AT),
            'a session that answered the challenge is not recorded as having used the factor',
        );
    }

    /**
     * 🛑 §8.12.20's "3/hour" is read under the actor's lock, inside the
     * transaction that inserts the grant (C-17).
     *
     * Counted before that transaction, two concurrent opens by one owner
     * would each read two grants and each insert a third. A single PHP
     * process cannot run two requests at once, so this asserts the order the
     * database sees instead: the locking read of the owner's row, then the
     * count, then the insert, with the lock's transaction never committed in
     * between. Moving the count out of the transaction, or dropping the lock,
     * fails it.
     */
    public function test_the_hourly_count_is_read_under_the_owners_lock_in_the_inserting_transaction(): void
    {
        $base = DB::transactionLevel();

        /** @var list<array{0: string, 1: int, 2?: string}> $trail */
        $trail = [];

        Event::listen(TransactionBeginning::class, static function () use (&$trail): void {
            $trail[] = ['begin', DB::transactionLevel()];
        });
        Event::listen(TransactionCommitted::class, static function () use (&$trail): void {
            $trail[] = ['commit', DB::transactionLevel()];
        });
        DB::listen(static function (QueryExecuted $query) use (&$trail): void {
            $trail[] = ['query', DB::transactionLevel(), strtolower($query->sql)];
        });

        app(BreakGlass::class)->open($this->owner, $this->project, $this->reason());

        $find = static function (callable $matches) use (&$trail): ?int {
            foreach ($trail as $at => $entry) {
                if ($entry[0] === 'query' && $matches($entry[2] ?? '')) {
                    return $at;
                }
            }

            return null;
        };

        $lock = $find(static fn (string $sql): bool => str_contains($sql, 'from `users`') && str_contains($sql, 'for update'));
        $count = $find(static fn (string $sql): bool => str_contains($sql, 'count(') && str_contains($sql, '`break_glass_grants`'));
        $insert = $find(static fn (string $sql): bool => str_starts_with($sql, 'insert into `break_glass_grants`'));

        $this->assertNotNull($lock, '🛑 the owner\'s row is not locked before the hourly count');
        $this->assertNotNull($count, 'the hourly count was not read');
        $this->assertNotNull($insert, 'no grant was inserted');
        $this->assertTrue($lock < $count && $count < $insert, '🛑 the lock, the count and the insert are out of order');

        $level = $trail[$lock][1];

        $this->assertGreaterThan($base, $level, '🛑 the lock is taken outside any transaction, so it ends with its statement');
        $this->assertSame($level, $trail[$count][1], '🛑 the count runs outside the locking transaction');
        $this->assertSame($level, $trail[$insert][1], '🛑 the insert runs outside the locking transaction');

        for ($at = $lock + 1; $at < $insert; $at++) {
            $this->assertFalse(
                $trail[$at][0] === 'commit' && $trail[$at][1] < $level,
                '🛑 the locking transaction committed between the count and the insert',
            );
        }
    }

    /**
     * 🛑 The route, not only the service (C-17).
     *
     * A test that calls {@see BreakGlass} directly proves nothing about the
     * controller, the tenant middleware and `stepup:5`: that they let a
     * qualified owner through, or that a refusal reaches the client as its
     * reason rather than as a 500.
     */
    public function test_the_route_opens_a_window_and_reports_a_refusal_by_its_reason(): void
    {
        $this->context->forget();

        /*
         * `withSession()` adds to the session the test already holds rather
         * than replacing it, so the stamp setUp() wrote is removed here: the
         * refusal must come from its absence, not from a missing step-up.
         */
        Session::forget(SessionStamps::SECOND_FACTOR_AT);

        $refused = $this->actingAs($this->owner)
            ->withSession($this->signedInSession(secondFactor: false))
            ->postJson($this->openUrl(), ['reason' => $this->reason()]);

        $refused->assertStatus(422);
        $refused->assertJsonPath('reason', BreakGlassRejection::SecondFactorNotProven->value);

        $opened = $this->actingAs($this->owner)
            ->withSession($this->signedInSession())
            ->postJson($this->openUrl(), ['reason' => $this->reason()]);

        $opened->assertCreated();
        $opened->assertJsonPath('window_minutes', BreakGlass::WINDOW_MINUTES);

        $this->assertSame(
            1,
            DB::table('break_glass_grants')->where('user_id', $this->owner->id)->whereNull('closed_at')->count(),
        );

        /*
         * 🛑 And the identifier it answers closes it. It was hex, which the
         * close route does not bind, so a JSON client got a 404 and the
         * window stayed open its full fifteen minutes (RM-806, B20-8).
         */
        $grant = $opened->json('grant');
        $this->assertIsString($grant);

        $this->actingAs($this->owner)
            ->withSession($this->signedInSession())
            ->deleteJson(route('organisations.break-glass.destroy', ['organisation' => $this->organisation->slug, 'grant' => $grant]))
            ->assertOk();

        $this->assertSame(
            0,
            DB::table('break_glass_grants')->where('user_id', $this->owner->id)->whereNull('closed_at')->count(),
            'the grant the open answered did not close the window',
        );
    }

    /**
     * 🛑 Only the holder, or another installation owner, may close a window
     * (C-17).
     *
     * Closing takes no step-up, because it narrows access. Were it to take
     * nothing else either, any signed-in member of the organisation who could
     * name a grant could end an owner's window mid-incident (§9.4's
     * `authz-010`).
     */
    public function test_only_the_holder_or_an_installation_owner_may_close_a_window(): void
    {
        $this->assertSame(BreakGlassRejection::NotTheHolder->value, AbuseCorpus::expect('authz-010'));

        $grant = app(BreakGlass::class)->open($this->owner, $this->project, $this->reason());
        $member = $this->userWith(Role::OrgAdmin, mfa: true);

        $this->context->forget();

        $url = route('organisations.break-glass.destroy', [
            'organisation' => $this->organisation->slug,
            'grant' => $grant,
        ]);

        $refused = $this->actingAs($member)
            ->withSession($this->signedInSession())
            ->deleteJson($url);

        $refused->assertForbidden();
        $refused->assertJsonPath('reason', BreakGlassRejection::NotTheHolder->value);

        $this->assertNull(
            BreakGlassGrant::query()->withoutGlobalScopes()->findOrFail($grant->id)->closed_at,
            '🛑 a member who is not the holder closed an owner\'s window',
        );

        $this->assertSame(
            1,
            DB::table('audit_events')
                ->where('action', BreakGlassRejection::NotTheHolder->auditAction())
                ->where('actor_id', $member->id)
                ->count(),
            'a refused close is audited like a refused open',
        );

        $this->actingAs($this->owner)
            ->withSession($this->signedInSession())
            ->deleteJson($url)
            ->assertOk();

        $this->assertNotNull(BreakGlassGrant::query()->withoutGlobalScopes()->findOrFail($grant->id)->closed_at);
    }

    /**
     * 🛑 RM-239: the control is on the project page, for installation owners
     * and nobody else, and it shows the windows already open.
     *
     * An owner in an incident used to have to call the route by hand, with a
     * CSRF token and a step-up, at the moment they could least afford to.
     */
    public function test_the_project_page_offers_the_control_to_an_owner_only(): void
    {
        /*
         * The page's shell, not the built front end: the abuse-corpus job runs
         * this file with no `npm run build`, and the props are what is tested.
         */
        $this->withoutVite();

        $grant = app(BreakGlass::class)->open($this->owner, $this->project, $this->reason());
        $member = $this->userWith(Role::OrgAdmin, mfa: true);

        $this->context->forget();

        $page = '/o/'.$this->organisation->slug.'/projects/'.$this->project->slug;

        $this->actingAs($this->owner)
            ->withSession($this->signedInSession())
            ->get($page)
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $view) => $view
                ->component('Projects/Show')
                ->where('breakGlass.window_minutes', BreakGlass::WINDOW_MINUTES)
                ->where('breakGlass.min_reason', BreakGlass::MIN_REASON)
                ->where('breakGlass.opened_this_hour', 1)
                ->has('breakGlass.open', 1)
                ->where('breakGlass.open.0.uuid', (string) $grant->uuid)
                ->where('breakGlass.open.0.mine', true)
                ->where('breakGlass.open.0.reason', $this->reason()));

        // RM-346 note 3: the maintainer's own wording, as the page puts it together.
        $this->assertSame(
            'In an emergency, you can read this project’s documentation for 15 minutes even if its access rules would not normally let you. '
            .'Installation owners are notified, and your reason is logged. You need 2FA enabled, and to have confirmed your password in the last five minutes. '
            .'Emergency access has been opened 1 of 3 times allowed this hour.',
            __('dashboard.project.break_glass_intro', ['minutes' => BreakGlass::WINDOW_MINUTES])
                .' '.__('dashboard.project.break_glass_used', ['used' => 1, 'max' => 3]),
        );

        $this->actingAs($member)
            ->withSession($this->signedInSession())
            ->get($page)
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $view) => $view
                ->component('Projects/Show')
                ->where('breakGlass', null));
    }

    /**
     * RM-239: a refusal through the dashboard carries its identifier beside
     * its message, as the JSON client's does, so the page can say which
     * precondition failed.
     */
    public function test_a_refusal_through_the_dashboard_carries_its_reason(): void
    {
        $this->context->forget();
        Session::forget(SessionStamps::SECOND_FACTOR_AT);

        $this->actingAs($this->owner)
            ->withSession($this->signedInSession(secondFactor: false))
            ->from('/o/'.$this->organisation->slug.'/projects/'.$this->project->slug)
            ->post($this->openUrl(), ['reason' => $this->reason()])
            ->assertRedirect()
            ->assertSessionHasErrors(['refusal' => BreakGlassRejection::SecondFactorNotProven->value]);

        $this->assertSame(0, DB::table('break_glass_grants')->where('user_id', $this->owner->id)->count());
    }

    // -------------------------------------------- §8.12.20's five preconditions

    /** 🛑 A fully-qualified owner opens a window, and everything is recorded. */
    public function test_an_installation_owner_with_mfa_and_step_up_may_open_a_window(): void
    {
        $grant = app(BreakGlass::class)->open($this->owner, $this->project, $this->reason());

        $this->assertTrue($grant->isOpen());
        $this->assertSame($this->project->id, $grant->project_id);
        $this->assertSame($this->owner->id, $grant->user_id);

        /* The window is §8.13.3's dashboard idle timeout, argued in the service. */
        $this->assertSame(
            BreakGlass::WINDOW_MINUTES * 60,
            $grant->expires_at->getTimestamp() - $grant->opened_at->getTimestamp(),
        );

        /*
         * 🛑 Audited (§8.12.20), naming the grant, and with the typed reason in
         * the grant row only (§8.22.5, RM-520): it is free text that may name
         * a person, and in the insert-only chain erasure could never reach it.
         */
        $event = DB::table('audit_events')
            ->where('action', 'authz.break_glass.opened')
            ->orderByDesc('id')
            ->first();

        $this->assertNotNull($event);
        $this->assertSame($grant->id, $event->subject_id);
        $this->assertStringNotContainsString($this->reason(), (string) ($event->payload ?? ''));
        $this->assertSame($this->reason(), $grant->reason);

        /* 🛑 And alerted (§8.12.20). */
        Notification::assertSentTo($this->owner, BreakGlassOpened::class);
    }

    /**
     * 🛑 §8.12.20 says "installation-**owner**", and
     * `installation_security_admin` deliberately does not hold it.
     *
     * §8.13.2 makes that role a separation of duty over "IdP configuration and
     * audit export" — the power to change who can get in and to read the record
     * of who did. One person who can both read everything and export the record
     * of it is not a separation.
     */
    public function test_only_an_installation_owner_may_open_a_window(): void
    {
        foreach ([Role::InstallationSecurityAdmin, Role::OrgAdmin, Role::ProjectAdmin] as $role) {
            $user = $this->userWith($role, mfa: true);

            $this->stepUp();

            $this->refuses(
                $user,
                BreakGlassRejection::NotAnInstallationOwner,
                $role->value.' opened a break-glass window',
            );
        }
    }

    /**
     * 🛑 §8.12.20's "behind MFA" is about **enrolment** on the account doing the
     * override, not about the installation's policy.
     *
     * An owner on an installation that has not switched MFA on would otherwise
     * pass a check written as "is MFA required and satisfied".
     */
    public function test_an_owner_without_a_second_factor_is_refused(): void
    {
        $user = $this->userWith(Role::InstallationOwner, mfa: false);

        $this->stepUp();

        $this->refuses($user, BreakGlassRejection::MfaNotEnrolled);
    }

    /**
     * 🛑 §8.12.20's "step-up re-authentication", in §8.13.5's **five-minute**
     * window — not the routine fifteen.
     *
     * Reading every document on the installation is at least as sensitive as
     * the mutations §8.13.5 reserves the short window for.
     */
    public function test_a_stale_step_up_is_refused(): void
    {
        /* No confirmation at all. */
        Session::forget(SessionStamps::CONFIRMED_AT);
        $this->refuses($this->owner, BreakGlassRejection::StepUpRequired);

        /* And one just outside the five-minute window. */
        Session::put(SessionStamps::CONFIRMED_AT, time() - (5 * 60 + 1));
        $this->refuses($this->owner, BreakGlassRejection::StepUpRequired);

        /* Inside it, and the window opens. */
        Session::put(SessionStamps::CONFIRMED_AT, time() - 60);
        $this->assertTrue(
            app(BreakGlass::class)->open($this->owner, $this->project, $this->reason())->isOpen(),
        );
    }

    /**
     * 🛑 The window's edges, to the second: a confirmation exactly five
     * minutes old is stale, and one a second younger is not.
     *
     * The test above stands a second outside the window and four minutes
     * inside it, so a window that kept its own last second, or one that
     * closed a few seconds early, would pass it. The strict edge matches
     * `SessionStamps::confirmedWithin()`, which the other step-up checks use.
     * `$now` is passed rather than read, so a clock tick between writing the
     * stamp and checking it cannot carry a case across the edge.
     */
    public function test_the_step_up_window_closes_at_exactly_five_minutes(): void
    {
        $now = time();

        Session::put(SessionStamps::CONFIRMED_AT, $now - 5 * 60);

        try {
            app(BreakGlass::class)->open($this->owner, $this->project, $this->reason(), $now);
            $this->fail('a confirmation exactly five minutes old opened the window');
        } catch (BreakGlassRefused $refused) {
            $this->assertSame(BreakGlassRejection::StepUpRequired, $refused->rejection);
        }

        Session::put(SessionStamps::CONFIRMED_AT, $now - 5 * 60 + 1);

        $this->assertTrue(
            app(BreakGlass::class)->open($this->owner, $this->project, $this->reason(), $now)->isOpen(),
            'a confirmation one second inside the window did not open it',
        );
    }

    /**
     * 🛑 §8.12.20's "mandatory reason", where mandatory means more than NOT
     * NULL.
     *
     * A single character satisfies a database constraint. What a review needs
     * six months later is a sentence, so the floor is a length **and** a count
     * of distinct words — `aaaa…` passes any length test, and
     * `incident incident incident incident` passes any word count that does not
     * ask for distinct ones.
     */
    public function test_a_reason_must_be_a_reason(): void
    {
        $thin = [
            '',
            'x',
            'incident',
            str_repeat('a', 60),
            str_repeat('incident ', 8),
            '.........................................',
            'need access need access need access need',
        ];

        foreach ($thin as $reason) {
            $this->stepUp();

            $this->refuses(
                $this->owner,
                BreakGlassRejection::ReasonTooThin,
                json_encode($reason).' was accepted as a reason',
                $reason,
            );
        }

        /* And one that says something. */
        $this->stepUp();
        $this->assertTrue(app(BreakGlass::class)->open(
            $this->owner,
            $this->project,
            'Investigating ticket SEC-4120: a reader reports seeing another tenant content.',
        )->isOpen());
    }

    public function test_an_over_long_reason_is_refused(): void
    {
        $this->stepUp();

        $this->refuses(
            $this->owner,
            BreakGlassRejection::ReasonTooLong,
            'a reason over the column width was accepted',
            $this->reason().str_repeat(' and more detail', 40),
        );
    }

    /**
     * 🛑 §8.12.20's "rate-limited to 3/hour", counted from the **grants table**
     * and not a cache bucket.
     *
     * A Valkey counter resets on a flush, an eviction or a restart, so "3 per
     * hour" would be an honest claim only while the cache happened to be
     * healthy — and the one time the limit matters is an incident, which is
     * also when somebody is restarting things.
     */
    public function test_three_an_hour_and_no_more(): void
    {
        $breakGlass = app(BreakGlass::class);

        /* Three different projects, because a second window on one is refused. */
        for ($i = 0; $i < BreakGlass::MAX_PER_HOUR; $i++) {
            $this->stepUp();
            $breakGlass->open($this->owner, $this->anotherProject(), $this->reason());
        }

        $this->assertSame(BreakGlass::MAX_PER_HOUR, $breakGlass->openedInTheLastHour($this->owner));

        $this->stepUp();
        $this->refuses($this->owner, BreakGlassRejection::RateLimited);

        /*
         * 🛑 An hour later the budget is back, because the window slides — and
         * the step-up has to be fresh **as of then**.
         *
         * The first version of this test reused the step-up from a moment ago
         * and was refused for staleness, which is correct: the rate-limit
         * window slides with the clock and the five-minute confirmation window
         * does not travel with it. Two independent controls, and the test now
         * says so rather than passing because one of them happened to fire.
         */
        $later = now()->addHour()->addMinute()->getTimestamp();

        Session::put(SessionStamps::CONFIRMED_AT, $later - 60);

        $this->assertTrue($breakGlass->open(
            $this->owner,
            $this->anotherProject(),
            $this->reason(),
            $later,
        )->isOpen());

        /* And without a fresh confirmation at that later moment, it is not. */
        Session::put(SessionStamps::CONFIRMED_AT, time());

        try {
            $breakGlass->open($this->owner, $this->anotherProject(), $this->reason(), $later);
            $this->fail('a step-up from an hour earlier was accepted');
        } catch (BreakGlassRefused $refused) {
            $this->assertSame(BreakGlassRejection::StepUpRequired, $refused->rejection);
        }
    }

    /**
     * 🛑 A second window on the same project is refused rather than silently
     * reused.
     *
     * Otherwise the rate limit is sidestepped by re-opening, and two reasons
     * attach to one window — which makes neither reviewable.
     */
    public function test_a_second_window_on_the_same_project_is_refused(): void
    {
        app(BreakGlass::class)->open($this->owner, $this->project, $this->reason());

        $this->stepUp();
        $this->refuses($this->owner, BreakGlassRejection::AlreadyOpen);
    }

    /**
     * 🛑 **Every refused attempt is audited**, not only the successful ones.
     *
     * A sequence of refusals is exactly the signal an operator wants, and it is
     * the signal somebody who has taken an owner's session would produce while
     * working out which precondition they cannot meet.
     */
    public function test_a_refused_attempt_is_audited(): void
    {
        $before = DB::table('audit_events')->count();

        Session::forget(SessionStamps::CONFIRMED_AT);

        try {
            app(BreakGlass::class)->open($this->owner, $this->project, $this->reason());
        } catch (BreakGlassRefused) {
            // expected
        }

        $this->assertGreaterThan($before, DB::table('audit_events')->count());

        $event = DB::table('audit_events')
            ->where('action', BreakGlassRejection::StepUpRequired->auditAction())
            ->first();

        $this->assertNotNull($event, '🛑 a refused break-glass attempt left no trace');
    }

    // ------------------------------------------------------ closing the window

    public function test_closing_a_window_ends_it_and_is_recorded(): void
    {
        $grant = app(BreakGlass::class)->open($this->owner, $this->project, $this->reason());

        app(BreakGlass::class)->close($grant, $this->owner);

        $this->assertFalse($grant->refresh()->isOpen());
        $this->assertNull(app(BreakGlass::class)->activeFor($this->owner->id, $this->project->id));

        $this->assertNotNull(
            DB::table('audit_events')->where('action', 'authz.break_glass.closed')->first(),
        );
    }

    /**
     * 🛑 RM-485: the window lasts only while its holder is an installation
     * owner. Removing the role ends it on the next request, with nothing to
     * close by hand.
     */
    public function test_a_window_ends_when_its_holder_loses_the_role(): void
    {
        app(BreakGlass::class)->open($this->owner, $this->project, $this->reason());
        $this->assertNotNull(app(BreakGlass::class)->activeFor($this->owner->id, $this->project->id), 'the control');

        $assignment = RoleAssignment::query()->withoutGlobalScopes()
            ->where('subject_id', $this->owner->id)->where('role', Role::InstallationOwner->value)->sole();
        app(RoleAssignments::class)->revoke($assignment);
        Cache::flush();

        $this->assertNull(app(BreakGlass::class)->activeFor($this->owner->id, $this->project->id));
    }

    /** And a window that has run out is not open, with nothing closed. */
    public function test_an_expired_window_is_not_active(): void
    {
        $grant = app(BreakGlass::class)->open($this->owner, $this->project, $this->reason());

        $later = $grant->expires_at->getTimestamp() + 1;

        $this->assertNull(
            app(BreakGlass::class)->activeFor($this->owner->id, $this->project->id, $later),
        );
        $this->assertFalse($grant->isOpen($later));
        $this->assertNull($grant->closed_at, 'expiry is not a close');
    }

    /** 🛑 A window is scoped to one project and reaches no other. */
    public function test_a_window_reaches_only_its_own_project(): void
    {
        app(BreakGlass::class)->open($this->owner, $this->project, $this->reason());

        $other = $this->anotherProject();

        $this->assertNotNull(app(BreakGlass::class)->activeFor($this->owner->id, $this->project->id));
        $this->assertNull(app(BreakGlass::class)->activeFor($this->owner->id, $other->id));
    }

    // ------------------------------------------------------- the decision side

    /**
     * 🛑 The override admits a reader the lattice refuses — and says so.
     *
     * `allow:break_glass`, not `allow:allowed`. §8.12.20 requires the
     * activation audited and alerted, which presumes every *use* is
     * distinguishable afterwards; an override that looked like an ordinary
     * allow would satisfy the feature and defeat the requirement.
     */
    public function test_the_override_admits_and_is_distinguishable(): void
    {
        /* Without it: a `restricted` resource refuses an anonymous reader. */
        $refused = EffectiveAccess::decide($this->request(ReaderContext::anonymous()));

        $this->assertFalse($refused->allowed);

        /* With it: allowed, and the header names the override. */
        $allowed = EffectiveAccess::decide($this->request(
            new ReaderContext(breakGlassId: str_repeat("\x11", 16)),
        ));

        $this->assertTrue($allowed->allowed);
        $this->assertSame(AccessReason::BreakGlass, $allowed->reason);
        $this->assertSame('allow:break_glass', $allowed->header());
        $this->assertTrue($allowed->reason->isOverride());

        /*
         * 🛑 No satisfying leaf. No credential admitted this request, and
         * naming one would record the override as though an identity had
         * satisfied a requirement — which is the one thing §8.12.7's
         * satisfiability invariant is about.
         */
        $this->assertNull($allowed->satisfiedBy);

        /* And the established level is what the override actually confers. */
        $this->assertSame(AccessLevel::Restricted, $allowed->established);
    }

    /**
     * 🛑 **An override is never publicly cacheable.**
     *
     * §9.3.2 forbids a public cache directive on private content, and an
     * override's allow is the most private response this system produces: one
     * cached copy would serve, to everybody, a document one person was briefly
     * permitted to read.
     */
    public function test_an_override_is_never_publicly_cacheable(): void
    {
        $decision = EffectiveAccess::decide($this->request(
            new ReaderContext(breakGlassId: str_repeat("\x11", 16)),
            visibility: AccessLevel::Public,
        ));

        $this->assertTrue($decision->allowed);
        $this->assertFalse(
            $decision->rulePubliclyCacheable,
            '🛑 §9.3.2: an override must never carry a public cache directive',
        );
    }

    /**
     * 🛑 The override cannot override an **outage**, and that is deliberate.
     *
     * §8.12.19's degraded binding means the installation cannot establish who
     * anybody is, so every answer it could give about identity would be wrong —
     * including an allow. §8.12.21's stale search generation means the index is
     * a copy of authorisation facts the live rows have already contradicted.
     * Neither is a policy refusal, so there is nothing there for an owner to
     * override, and an override that worked through them would turn "I cannot
     * tell" into "yes".
     */
    public function test_the_override_does_not_defeat_a_degraded_binding_or_a_stale_index(): void
    {
        $reader = new ReaderContext(breakGlassId: str_repeat("\x11", 16));

        $degraded = EffectiveAccess::decide($this->request($reader, degraded: true));

        $this->assertFalse($degraded->allowed, '🛑 an override served through an outage');
        $this->assertSame(AccessReason::BindingDegraded, $degraded->reason);
        $this->assertSame(503, $degraded->status);

        $stale = EffectiveAccess::decide($this->request(
            $reader,
            surface: AccessSurface::Search,
            searchGeneration: 1,
            policyGeneration: 2,
        ));

        $this->assertFalse($stale->allowed, '🛑 an override served from a stale index');
        $this->assertSame(AccessReason::SearchGenerationStale, $stale->reason);
    }

    /** `isAllow()` counts the override, or every consumer of it would deny. */
    public function test_the_reason_counts_as_an_allow(): void
    {
        $this->assertTrue(AccessReason::BreakGlass->isAllow());
        $this->assertTrue(AccessReason::BreakGlass->isOverride());
        $this->assertFalse(AccessReason::Allowed->isOverride());
    }

    // ------------------------------------------------------------- fixtures

    private function reason(): string
    {
        return 'Investigating incident SEC-4120 reported by the platform team today.';
    }

    /**
     * @throws \Throwable
     */
    private function refuses(
        User $actor,
        BreakGlassRejection $expected,
        string $message = '',
        ?string $reason = null,
    ): void {
        try {
            app(BreakGlass::class)->open($actor, $this->project, $reason ?? $this->reason());
            $this->fail($message === '' ? 'the window opened' : $message);
        } catch (BreakGlassRefused $refused) {
            $this->assertSame($expected, $refused->rejection, $message);
        }
    }

    /** A step-up confirmation inside §8.13.5's five-minute window. */
    private function stepUp(): void
    {
        Session::put(SessionStamps::CONFIRMED_AT, time());
    }

    private function ownerWithEverything(): User
    {
        $owner = $this->userWith(Role::InstallationOwner, mfa: true);

        $this->stepUp();
        $this->proveSecondFactor();

        return $owner;
    }

    /**
     * The session presented the second factor, as Fortify's challenge or the
     * enrolment confirmation leaves it (C-17).
     */
    private function proveSecondFactor(): void
    {
        Session::put(SessionStamps::SECOND_FACTOR_AT, time());
    }

    /**
     * The stamps a signed-in dashboard session carries, for the route tests.
     *
     * @return array<string, int>
     */
    private function signedInSession(bool $secondFactor = true): array
    {
        $stamps = SessionStamps::fresh();

        if ($secondFactor) {
            $stamps[SessionStamps::SECOND_FACTOR_AT] = time();
        }

        return $stamps;
    }

    private function openUrl(): string
    {
        return route('organisations.projects.break-glass.store', [
            'organisation' => $this->organisation->slug,
            'project' => $this->project->slug,
        ]);
    }

    private function userWith(Role $role, bool $mfa): User
    {
        $user = User::query()->create([
            'name' => ucfirst($role->value),
            'email' => $role->value.'-'.bin2hex(random_bytes(4)).'@example.test',
            'password' => 'x',
        ]);

        if ($mfa) {
            /*
             * 🛑 `two_factor_confirmed_at`, which is what
             * `MfaEnforcement::isEnrolled()` reads — a secret that was set and
             * never confirmed is an enrolment nobody completed.
             */
            $user->forceFill(['two_factor_confirmed_at' => now()])->save();
        }

        DB::table('role_assignments')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => $role === Role::InstallationOwner ? null : $this->organisation->id,
            'subject_type' => 'user',
            'subject_id' => $user->id,
            'scope_type' => $role === Role::InstallationOwner ? 'installation' : 'organisation',
            'scope_id' => $role === Role::InstallationOwner ? null : $this->organisation->id,
            'role' => $role->value,
            'source' => 'manual',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $user;
    }

    private function anotherProject(): Project
    {
        return Project::query()->create([
            'organisation_id' => $this->organisation->id,
            'name' => 'Other',
            'slug' => 'other-'.bin2hex(random_bytes(5)),
            'visibility' => 'members',
        ]);
    }

    /**
     * One decision request against a `restricted` resource with an empty
     * policy, which refuses everybody who is not overriding.
     */
    private function request(
        ReaderContext $reader,
        AccessLevel $visibility = AccessLevel::Restricted,
        bool $degraded = false,
        AccessSurface $surface = AccessSurface::Proxy,
        int $searchGeneration = 0,
        int $policyGeneration = 0,
    ): AccessRequest {
        return new AccessRequest(
            projectId: str_repeat("\x01", 16),
            projectVisibility: $visibility,
            versionVisibility: AccessLevel::Public,
            /*
             * §12.3's `inherit` sentinel — "take the project's value", resolved
             * before the comparison. So the mount neither narrows nor widens
             * and the project's own visibility is what the lattice demands.
             */
            mountExposure: 'inherit',
            policy: ReaderPolicy::absent(),
            reader: $reader,
            versionSlug: 'latest',
            componentCeiling: ComponentCeiling::none(),
            path: 'index.html',
            surface: $surface,
            policyGeneration: $policyGeneration,
            searchGeneration: $searchGeneration,
            bindingDegraded: $degraded,
        );
    }
}
