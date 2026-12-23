<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Auth\EmailChanges;
use App\Auth\PasswordGuesses;
use App\Auth\SessionStamps;
use App\Http\Middleware\EnforceSessionLifetime;
use App\Http\Middleware\ThrottlePasswordResets;
use App\Listeners\StampAuthenticatedSession;
use App\Models\User;
use App\Notifications\ConfirmNewEmailAddress;
use App\Notifications\EmailAddressChanged;
use App\Providers\FortifyServiceProvider;
use Illuminate\Auth\Events\Login;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Tests\Support\AbuseCorpus;
use Tests\TestCase;

/**
 * The account-security fixes, each with the test that fails if it is undone.
 *
 * - RM-105 (S1-06): a changed password ends the account's other sessions.
 * - RM-67 (S1-05): a reset-link request answers the same for any address.
 * - RM-68 (S1-07): a confirmed password restarts the step-up clock.
 * - RM-171 (S1-08): failed sign-ins are limited per account, too.
 * - RM-66 (S1-04): changing the e-mail address needs the password and a
 *   fresh step-up, takes effect only when the new address answers, is
 *   audited, and tells the old address.
 */
final class AccountSecurityTest extends TestCase
{
    use DatabaseTransactions;

    /** A documentation-range address of this test's own, so no other test shares its limiter buckets. */
    private string $address;

    protected function setUp(): void
    {
        parent::setUp();

        // The pages these tests load are Inertia's, and CI's corpus job builds
        // no front end; the tests are about sessions, not the bundle.
        $this->withoutVite();

        Config::set('docup.mfa.required', false);

        // The test cache is Valkey (phpunit.xml says why), so limiter state
        // outlives a test: each test asks from an address no other uses.
        // A /64 of its own, because the limiters count a /64 as one address (RM-626).
        $this->address = '2001:db8:'.dechex(random_int(1, 0xFFFF)).':'.dechex(random_int(1, 0xFFFF)).'::1';
        $this->withServerVariables(['REMOTE_ADDR' => $this->address]);
    }

    /**
     * A session whose password was last confirmed long before the step-up window.
     *
     * @return array<string, int>
     */
    private function staleConfirmation(): array
    {
        return [SessionStamps::CONFIRMED_AT => now()->subHour()->getTimestamp()];
    }

    // ---------------------------------------------------------- RM-623

    /**
     * 🛑 RM-623 (§8.13.3): `remember=1` on the sign-in form issues no
     * remember-me cookie. The form has no box for it, and the cookie
     * restarted the twelve-hour limit each time the session was dropped.
     */
    public function test_a_sign_in_asking_to_be_remembered_gets_no_remember_cookie(): void
    {
        $person = User::factory()->create();

        $response = $this->post('/login', ['email' => $person->email, 'password' => 'password', 'remember' => '1'])
            ->assertRedirect('/start');

        foreach ($response->headers->getCookies() as $cookie) {
            $this->assertStringStartsNotWith('remember_', $cookie->getName(), '🛑 a remember-me cookie was issued');
        }

        $this->assertAuthenticatedAs($person);
    }

    /**
     * 🛑 And a session restored from a remember-me cookie issued before this
     * is not stamped as a sign-in, so the session-lifetime check ends it. It
     * was stamped as if the password had just been typed.
     */
    public function test_a_session_restored_from_a_remember_cookie_is_not_a_sign_in(): void
    {
        $person = User::factory()->create();
        $this->startSession();

        app(StampAuthenticatedSession::class)->handle(new Login('web', $person, true));

        $this->assertNull(session(SessionStamps::AUTHENTICATED_AT), '🛑 a cookie restore was stamped as a sign-in');
        $this->assertNull(session(SessionStamps::CONFIRMED_AT));

        // The control: a sign-in proper is stamped.
        app(StampAuthenticatedSession::class)->handle(new Login('web', $person, false));
        $this->assertIsInt(session(SessionStamps::AUTHENTICATED_AT));
    }

    // ---------------------------------------------------------- RM-105

    public function test_a_changed_password_signs_out_the_accounts_other_sessions(): void
    {
        $person = User::factory()->create();

        // A session that has been used, so it carries the password's hash.
        $this->actingAs($person)->get('/dashboard')->assertOk();

        // The password changes somewhere else: a reset, or another device.
        $person->forceFill(['password' => Hash::make('a-new-and-long-password')])->save();

        $this->get('/dashboard')->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_the_session_that_changes_the_password_stays_signed_in(): void
    {
        $person = User::factory()->create();

        $this->actingAs($person)->get('/dashboard')->assertOk();

        $this->put('/user/password', [
            'current_password' => 'password',
            'password' => 'A-new-and-long-password-1',
            'password_confirmation' => 'A-new-and-long-password-1',
        ])->assertSessionHasNoErrors();

        $this->get('/dashboard')->assertOk();
        $this->assertAuthenticatedAs($person);
    }

    // ----------------------------------------------------------- RM-67

    public function test_a_reset_link_request_answers_the_same_for_a_known_and_an_unknown_address(): void
    {
        $this->assertSame('uniform_response', AbuseCorpus::expect('account-003'));

        Notification::fake();

        $known = User::factory()->create();

        $forKnown = $this->from('/forgot-password')->post('/forgot-password', ['email' => $known->email]);
        $forKnown->assertRedirect('/forgot-password')
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status', __('auth.forgot.sent'));

        $forUnknown = $this->from('/forgot-password')->post('/forgot-password', [
            'email' => 'nobody-'.bin2hex(random_bytes(4)).'@example.com',
        ]);
        $forUnknown->assertRedirect('/forgot-password')
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status', __('auth.forgot.sent'));

        $this->assertSame($forKnown->getStatusCode(), $forUnknown->getStatusCode());

        // The broker's per-address "please wait" also said the address existed.
        $again = $this->from('/forgot-password')->post('/forgot-password', ['email' => $known->email]);
        $again->assertRedirect('/forgot-password')
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status', __('auth.forgot.sent'));
    }

    /**
     * 🛑 RM-690 (§9.5.2), corpus `account-005`: a failed reset answers the
     * same for an address with an account and one without. The broker's own
     * status told them apart, so the token form listed dashboard accounts.
     */
    public function test_a_failed_reset_answers_the_same_for_a_known_and_an_unknown_address(): void
    {
        $this->assertSame('uniform_response', AbuseCorpus::expect('account-005'));

        $known = User::factory()->create();
        $attempt = fn (string $email) => $this->postJson('/reset-password', [
            'token' => 'made-up',
            'email' => $email,
            'password' => 'A-new-and-long-password-1',
            'password_confirmation' => 'A-new-and-long-password-1',
        ]);

        $forKnown = $attempt($known->email);
        $forUnknown = $attempt('nobody-'.bin2hex(random_bytes(4)).'@example.com');

        $forKnown->assertStatus(422);
        $this->assertSame($forKnown->getStatusCode(), $forUnknown->getStatusCode());
        $this->assertSame($forKnown->json('errors'), $forUnknown->json('errors'), '🛑 the answer said whether the address has an account');
    }

    public function test_one_address_cannot_ask_for_reset_links_without_limit(): void
    {
        Notification::fake();

        for ($attempt = 1; $attempt <= ThrottlePasswordResets::PER_MINUTE; $attempt++) {
            $this->from('/forgot-password')
                ->post('/forgot-password', ['email' => 'probe-'.$attempt.'@example.com'])
                ->assertSessionHasNoErrors();
        }

        $this->from('/forgot-password')
            ->post('/forgot-password', ['email' => 'probe-last@example.com'])
            ->assertSessionHasErrors('email');
    }

    // ----------------------------------------------------------- RM-68

    public function test_confirming_the_password_restarts_the_step_up_clock_and_returns_to_the_page(): void
    {
        Route::middleware(['web', 'auth', 'stepup'])->get('/_test/step-up', static fn (): string => 'through');

        $person = User::factory()->create();

        $this->actingAs($person)
            ->withSession($this->staleConfirmation())
            ->get('/_test/step-up')
            ->assertRedirect(route('password.confirm'));

        $this->post('/user/confirm-password', ['password' => 'password'])
            ->assertRedirect(url('/_test/step-up'));

        $this->get('/_test/step-up')->assertOk()->assertSee('through');
    }

    /**
     * RM-280: the page posts with Inertia, and the person may have been on
     * their way to a file. A redirect would have Inertia read it as a page.
     */
    public function test_confirming_from_the_page_goes_on_with_a_full_page_load(): void
    {
        Route::middleware(['web', 'auth', 'stepup'])->get('/_test/step-up', static fn (): string => 'through');

        $this->actingAs(User::factory()->create())
            ->withSession($this->staleConfirmation())
            ->get('/_test/step-up')
            ->assertRedirect(route('password.confirm'));

        $this->post('/user/confirm-password', ['password' => 'password'], ['X-Inertia' => 'true'])
            ->assertStatus(409)
            ->assertHeader('X-Inertia-Location', url('/_test/step-up'));
    }

    public function test_a_signed_in_person_is_told_both_limits_and_nobody_else_is(): void
    {
        $this->get('/login')->assertInertia(static fn ($page) => $page->where('session', null));

        $this->freezeSecond();
        $this->actingAs(User::factory()->create())
            ->withSession([
                SessionStamps::AUTHENTICATED_AT => now()->subHours(11)->getTimestamp(),
                SessionStamps::LAST_ACTIVITY_AT => now()->getTimestamp(),
            ])
            ->get('/dashboard')
            ->assertInertia(static fn ($page) => $page
                ->where('session.idle_seconds', EnforceSessionLifetime::IDLE_MINUTES * 60)
                ->where('session.ends_in_seconds', 3600)
                ->where('session.t.stay', __('dashboard.session.stay'))
                // RM-344: the end is explained on the sign-in page, not here.
                ->missing('session.t.expired'));

        $this->assertStringContainsString('12 hours', (string) __('auth.login.signed_out.absolute', [
            'hours' => EnforceSessionLifetime::ABSOLUTE_HOURS,
        ]));
    }

    public function test_the_reset_page_says_a_link_was_sent(): void
    {
        $this->withSession(['status' => __('auth.forgot.sent')])
            ->get('/forgot-password')
            ->assertInertia(static fn ($page) => $page->where('status', __('auth.forgot.sent')));
    }

    public function test_fortifys_own_confirmation_window_is_the_sensitive_five_minutes(): void
    {
        // Disabling two-factor authentication and reading recovery codes are
        // guarded by this value; at Laravel's 10800 they had three hours.
        $this->assertLessThanOrEqual(300, (int) config('auth.password_timeout'));
    }

    // ---------------------------------------------------------- RM-171

    public function test_failed_sign_ins_from_many_addresses_hold_the_account(): void
    {
        $person = User::factory()->create();

        for ($address = 1; $address <= FortifyServiceProvider::ACCOUNT_FAILURES_PER_HOUR; $address++) {
            $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.'.$address])
                ->from('/login')
                ->post('/login', ['email' => $person->email, 'password' => 'wrong-'.$address])
                ->assertSessionHasErrors('email');
        }

        // A new address, and even the right password: the account is held.
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])
            ->from('/login')
            ->post('/login', ['email' => $person->email, 'password' => 'password'])
            ->assertSessionHasErrors('email');

        $this->assertGuest();
    }

    /**
     * 🛑 RM-628 (§8.13.3): a session waiting at ANOTHER account's code page
     * does not make guesses at this account uncounted. Any half-signed-in
     * session did, and marked the guesser as a known client of the victim.
     */
    public function test_another_accounts_pending_sign_in_does_not_exempt_guesses(): void
    {
        $attacker = User::factory()->create();
        $victim = User::factory()->create();

        for ($address = 1; $address <= FortifyServiceProvider::ACCOUNT_FAILURES_PER_HOUR; $address++) {
            $this->withSession(['login.id' => $attacker->getKey()])
                ->withServerVariables(['REMOTE_ADDR' => '198.51.100.'.$address])
                ->from('/login')
                ->post('/login', ['email' => $victim->email, 'password' => 'wrong-'.$address])
                ->assertSessionHasErrors('email');
        }

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])
            ->from('/login')
            ->post('/login', ['email' => $victim->email, 'password' => 'password'])
            ->assertSessionHasErrors('email');

        $this->assertGuest();
    }

    public function test_a_client_that_signed_in_before_is_not_held_by_the_account_limit(): void
    {
        $person = User::factory()->create();

        // The owner signs in once from their usual address.
        $this->post('/login', ['email' => $person->email, 'password' => 'password'])->assertRedirect('/start');
        auth()->logout();
        $this->flushSession();

        // Then a spray from everywhere else fills the account's hour.
        for ($address = 1; $address <= FortifyServiceProvider::ACCOUNT_FAILURES_PER_HOUR; $address++) {
            $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.'.$address])
                ->post('/login', ['email' => $person->email, 'password' => 'wrong-'.$address]);
        }

        // 🛑 The owner, back at their usual address, still gets in: the limit
        // is aimed at the spray, not at them (RM-172's lesson).
        $this->withServerVariables(['REMOTE_ADDR' => $this->address])
            ->post('/login', ['email' => $person->email, 'password' => 'password'])
            ->assertRedirect('/start');

        $this->assertAuthenticatedAs($person);
    }

    public function test_a_correct_password_does_not_count_towards_the_account_limit(): void
    {
        $person = User::factory()->create();

        for ($address = 1; $address <= FortifyServiceProvider::ACCOUNT_FAILURES_PER_HOUR + 2; $address++) {
            $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.'.$address])
                ->post('/login', ['email' => $person->email, 'password' => 'password'])
                ->assertRedirect('/start');

            $this->assertAuthenticatedAs($person);
            auth()->logout();
            $this->flushSession();
        }
    }

    /**
     * 🛑 §8.12.23 (RM-248): an address given as a list is the form's own
     * validation error. The login limiter reads the address before Fortify
     * validates it, and a `(string)` cast of `email[]=x` raised "Array to
     * string conversion", which Laravel answers with a 500.
     */
    public function test_an_address_given_as_a_list_is_the_forms_validation_error(): void
    {
        $person = User::factory()->create();

        $this->from('/login')
            ->post('/login', ['email' => [$person->email], 'password' => 'password'])
            ->assertRedirect('/login')
            ->assertSessionHasErrors('email');

        $this->assertGuest();
    }

    // ----------------------------------------------------------- RM-66

    public function test_an_email_change_without_a_fresh_step_up_is_refused(): void
    {
        $this->assertSame('address unchanged', AbuseCorpus::expect('account-002'));

        Notification::fake();

        $person = User::factory()->create();
        $before = $person->email;

        $this->actingAs($person)
            ->withSession($this->staleConfirmation())
            ->put('/user/profile-information', [
                'name' => $person->name,
                'email' => 'taken-over-'.bin2hex(random_bytes(3)).'@example.com',
                'current_password' => 'password',
            ])
            ->assertSessionHasErrorsIn('updateProfileInformation', 'email');

        $this->assertSame($before, $person->fresh()?->email);
        Notification::assertNothingSent();
    }

    public function test_an_email_change_without_the_current_password_is_refused(): void
    {
        $person = User::factory()->create();
        $before = $person->email;

        $this->actingAs($person)
            ->withSession([SessionStamps::CONFIRMED_AT => now()->getTimestamp()])
            ->put('/user/profile-information', [
                'name' => $person->name,
                'email' => 'taken-over-'.bin2hex(random_bytes(3)).'@example.com',
            ])
            ->assertSessionHasErrorsIn('updateProfileInformation', 'current_password');

        $this->assertSame($before, $person->fresh()?->email);
    }

    /**
     * 🛑 Six wrong current passwords a minute, across the profile and password
     * forms, and the seventh is refused before it is checked: even the right
     * password then gets 429. There was no limit at all (RM-787, B04-14).
     */
    public function test_the_current_password_cannot_be_guessed_without_limit(): void
    {
        $person = User::factory()->create();
        $this->actingAs($person)->withSession([SessionStamps::CONFIRMED_AT => now()->getTimestamp()]);

        for ($guess = 0; $guess < PasswordGuesses::PER_MINUTE; $guess++) {
            $this->put('/user/password', [
                'current_password' => 'guess-'.$guess,
                'password' => 'A-new-and-long-password-1',
                'password_confirmation' => 'A-new-and-long-password-1',
            ])->assertSessionHasErrorsIn('updatePassword', 'current_password');
        }

        $this->put('/user/profile-information', [
            'name' => $person->name,
            'email' => 'elsewhere-'.bin2hex(random_bytes(3)).'@example.com',
            'current_password' => 'password',
        ])->assertStatus(429);

        $this->assertSame(429, $this->put('/user/password', [
            'current_password' => 'password',
            'password' => 'A-new-and-long-password-1',
            'password_confirmation' => 'A-new-and-long-password-1',
        ])->getStatusCode());
    }

    /** And confirmation messages to a new address are limited per account (RM-787, B04-14). */
    public function test_address_change_messages_are_limited_per_account(): void
    {
        Notification::fake();

        $person = User::factory()->create();

        for ($sent = 0; $sent < EmailChanges::REQUESTS_PER_QUARTER_HOUR; $sent++) {
            app(EmailChanges::class)->request($person, 'next-'.$sent.'@example.com');
        }

        $this->expectException(ThrottleRequestsException::class);
        app(EmailChanges::class)->request($person, 'one-too-many@example.com');
    }

    public function test_an_email_change_waits_for_the_new_address_to_answer(): void
    {
        Notification::fake();

        $person = User::factory()->create();
        $before = (string) $person->email;
        $after = 'moved-'.bin2hex(random_bytes(3)).'@example.com';

        $link = $this->requestChange($person, $after);

        // 🛑 Not yet: until the new address answers, the old one is still the
        // account's recovery channel.
        $this->assertSame($before, $person->fresh()?->email);
        Notification::assertNotSentTo(new AnonymousNotifiable, EmailAddressChanged::class);

        $this->get($link)->assertRedirect(route('dashboard'));

        $fresh = $person->fresh();
        $this->assertInstanceOf(User::class, $fresh);
        $this->assertSame($after, $fresh->email);
        $this->assertNotNull($fresh->email_verified_at);

        Notification::assertSentOnDemand(
            EmailAddressChanged::class,
            static fn (EmailAddressChanged $notification, array $channels, AnonymousNotifiable $notifiable): bool => ($notifiable->routes['mail'] ?? null) === $before,
        );

        foreach (['user.email.change_requested', 'user.email.changed'] as $action) {
            $this->assertSame(1, DB::table('audit_events')->where('action', $action)->where('subject_id', $person->id)->count(), $action);
        }
    }

    public function test_a_confirmation_link_works_once_and_only_for_the_person_who_asked(): void
    {
        Notification::fake();

        $person = User::factory()->create();
        $before = (string) $person->email;
        $link = $this->requestChange($person, 'moved-'.bin2hex(random_bytes(3)).'@example.com');

        // Someone else, signed in, holding the link: nothing changes, and the
        // single-use link is spent.
        $this->actingAs(User::factory()->create())->get($link)->assertRedirect(route('dashboard'));
        $this->actingAs($person)->get($link)->assertRedirect(route('dashboard'));

        $this->assertSame($before, $person->fresh()?->email);
    }

    public function test_a_confirmation_link_dies_when_the_address_changed_another_way_first(): void
    {
        Notification::fake();

        $person = User::factory()->create();
        $link = $this->requestChange($person, 'moved-'.bin2hex(random_bytes(3)).'@example.com');

        $elsewhere = 'admin-set-'.bin2hex(random_bytes(3)).'@example.com';
        $person->forceFill(['email' => $elsewhere])->save();

        $this->actingAs($person)->get($link);

        $this->assertSame($elsewhere, $person->fresh()?->email);
    }

    public function test_signed_out_the_link_asks_for_a_sign_in_first(): void
    {
        Notification::fake();

        $person = User::factory()->create();
        $link = $this->requestChange($person, 'moved-'.bin2hex(random_bytes(3)).'@example.com');

        auth()->logout();

        $this->get($link)->assertRedirect(route('login'));
    }

    /** Ask for a change the way the profile form does, and return the link sent to the new address. */
    private function requestChange(User $person, string $newAddress): string
    {
        $this->actingAs($person)
            ->put('/user/profile-information', [
                'name' => $person->name,
                'email' => $newAddress,
                'current_password' => 'password',
            ])
            ->assertSessionHasNoErrors();

        $link = null;
        Notification::assertSentOnDemand(
            ConfirmNewEmailAddress::class,
            static function (ConfirmNewEmailAddress $notification, array $channels, AnonymousNotifiable $notifiable) use ($newAddress, &$link): bool {
                $link = $notification->url();

                return ($notifiable->routes['mail'] ?? null) === $newAddress;
            },
        );

        $this->assertIsString($link);

        return $link;
    }

    public function test_changing_only_the_name_needs_neither(): void
    {
        $person = User::factory()->create();

        $this->actingAs($person)
            ->put('/user/profile-information', ['name' => 'A new name', 'email' => $person->email])
            ->assertSessionHasNoErrors();

        $this->assertSame('A new name', $person->fresh()?->name);
    }
}
