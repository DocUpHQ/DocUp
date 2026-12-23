<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Audit\Exceptions\AuditKeyMissing;
use App\Auth\SessionStamps;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Laravel\Fortify\Fortify;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

/**
 * §8.22.4 for the account changes Laravel and Fortify make.
 *
 * None of these used to write an audit event: changing or resetting a
 * password, renaming, signing in or out, asking for a reset link, and the
 * two-factor lifecycle. `Tests\Arch\AuditCoverageTest` found them by asking
 * every state-changing route whether it reaches the audit log. These tests
 * check that each event is written exactly once, against the right account.
 * Where DocUp owns a transaction, they also check that a change the audit
 * log cannot take is not made.
 */
final class AccountAuditTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Config::set('docup.mfa.required', false);

        // The limiter store is Valkey and outlives a test, so each test asks
        // from an address of its own.
        $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:'.dechex(random_int(1, 0xFFFF)).':'.dechex(random_int(1, 0xFFFF)).'::1']);
    }

    public function test_a_password_change_is_audited_against_the_account(): void
    {
        $person = User::factory()->create();

        $this->actingAs($person)->put('/user/password', [
            'current_password' => 'password',
            'password' => 'A-new-and-long-password-1',
            'password_confirmation' => 'A-new-and-long-password-1',
        ])->assertSessionHasNoErrors();

        $this->assertSame([['user', $person->id]], $this->events('user.password.changed', $person));
    }

    /** 🛑 §8.22.4's "one transaction": no audit row, no new password. */
    public function test_a_password_change_the_audit_log_cannot_take_is_not_made(): void
    {
        $person = User::factory()->create();
        Config::set('docup.audit.key', null);

        $this->withoutExceptionHandling();

        try {
            $this->actingAs($person)->put('/user/password', [
                'current_password' => 'password',
                'password' => 'A-new-and-long-password-1',
                'password_confirmation' => 'A-new-and-long-password-1',
            ]);
            $this->fail('the password changed with no audit key configured');
        } catch (AuditKeyMissing) {
            // Thrown inside the transaction, which rolls the change back.
        }

        $this->assertTrue(Hash::check('password', (string) $person->fresh()?->password), 'the password changed with no audit row');
    }

    public function test_a_password_reset_is_audited_against_the_account(): void
    {
        $person = User::factory()->create();
        $token = Password::broker()->createToken($person);

        $this->post('/reset-password', [
            'token' => $token,
            'email' => $person->email,
            'password' => 'A-new-and-long-password-2',
            'password_confirmation' => 'A-new-and-long-password-2',
        ])->assertSessionHasNoErrors();

        $this->assertSame([['user', $person->id]], $this->events('user.password.reset', $person));
    }

    public function test_a_new_name_is_audited_and_an_unchanged_one_is_not(): void
    {
        $person = User::factory()->create(['name' => 'Before']);

        foreach (['After', 'After'] as $name) {
            $this->actingAs($person)->put('/user/profile-information', [
                'name' => $name,
                'email' => $person->email,
            ])->assertSessionHasNoErrors();
        }

        $this->assertSame([['user', $person->id]], $this->events('user.name.changed', $person), 'one rename, one event');
        $this->assertStringNotContainsString('After', (string) DB::table('audit_events')->where('action', 'user.name.changed')->value('payload'));
    }

    public function test_signing_in_and_out_is_audited(): void
    {
        $person = User::factory()->create();

        $this->post('/login', ['email' => $person->email, 'password' => 'password'])->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($person);
        $this->post('/logout');

        $this->assertSame([['user', $person->id]], $this->events('user.signed_in', $person));

        // A session ends the same way however it ends, so the event names no actor.
        $this->assertSame([['system', null]], $this->events('user.signed_out', $person));
    }

    /**
     * 🛑 RM-708 (§8.22.4): a failed sign-in is audited against the account,
     * at most once a minute from one address, and an unknown address leaves
     * nothing. Only success was recorded, though the ASVS matrix said both.
     */
    public function test_a_failed_sign_in_is_audited_once_a_minute(): void
    {
        $person = User::factory()->create();

        $this->post('/login', ['email' => $person->email, 'password' => 'wrong-one']);
        $this->post('/login', ['email' => $person->email, 'password' => 'wrong-two']);
        $this->post('/login', ['email' => 'nobody-'.bin2hex(random_bytes(4)).'@example.test', 'password' => 'x']);

        $this->assertSame([['system', null]], $this->events('user.sign_in_failed', $person), '🛑 a failed sign-in was not recorded once');
        $this->assertSame(
            1,
            DB::table('audit_events')->where('action', 'user.sign_in_failed')->where('subject_id', $person->id)->count(),
        );
    }

    public function test_a_reset_link_is_audited_for_a_known_address_only(): void
    {
        $person = User::factory()->create();
        $before = DB::table('audit_events')->where('action', 'user.password.reset_link_sent')->count();

        $this->post('/forgot-password', ['email' => $person->email]);
        $this->post('/forgot-password', ['email' => 'nobody-'.bin2hex(random_bytes(4)).'@example.com']);

        $this->assertSame([['system', null]], $this->events('user.password.reset_link_sent', $person));
        $this->assertSame($before + 1, DB::table('audit_events')->where('action', 'user.password.reset_link_sent')->count(), 'an unknown address was audited');
    }

    public function test_each_step_of_the_two_factor_lifecycle_is_audited_once(): void
    {
        $person = User::factory()->create();
        $confirmed = [SessionStamps::CONFIRMED_AT => now()->getTimestamp(), 'auth.password_confirmed_at' => now()->getTimestamp()];

        $this->actingAs($person)->withSession($confirmed)->post('/user/two-factor-authentication')->assertSessionHasNoErrors();

        $secret = Fortify::currentEncrypter()->decrypt((string) $person->fresh()?->two_factor_secret);
        $this->assertIsString($secret);

        $this->actingAs($person)->withSession($confirmed)->post('/user/confirmed-two-factor-authentication', [
            'code' => (new Google2FA)->getCurrentOtp($secret),
        ])->assertSessionHasNoErrors();

        $this->actingAs($person)->withSession($confirmed)->post('/user/two-factor-recovery-codes')->assertSessionHasNoErrors();
        $this->actingAs($person)->withSession($confirmed)->delete('/user/two-factor-authentication')->assertSessionHasNoErrors();

        foreach (['enabled', 'confirmed', 'recovery_codes_regenerated', 'disabled'] as $step) {
            $this->assertSame([['user', $person->id]], $this->events('user.two_factor.'.$step, $person), 'user.two_factor.'.$step);
        }
    }

    /** 🛑 The two-factor actions run Fortify's change inside the audit's transaction. */
    public function test_enrolment_the_audit_log_cannot_take_is_not_made(): void
    {
        $person = User::factory()->create();
        Config::set('docup.audit.key', null);

        $this->withoutExceptionHandling();

        try {
            $this->actingAs($person)
                ->withSession([SessionStamps::CONFIRMED_AT => now()->getTimestamp(), 'auth.password_confirmed_at' => now()->getTimestamp()])
                ->post('/user/two-factor-authentication');
            $this->fail('two-factor enrolment went through with no audit key configured');
        } catch (AuditKeyMissing) {
            // From the listener, inside EnableTwoFactor's transaction.
        }

        $this->assertNull($person->fresh()?->two_factor_secret, 'a secret was saved with no audit row');
    }

    /**
     * The actor and subject of each audit row for this action and account.
     *
     * @return list<array{string, string|null}> [actor_type, actor_id]
     */
    private function events(string $action, User $subject): array
    {
        return array_values(DB::table('audit_events')
            ->where('action', $action)
            ->where('subject_type', 'user')
            ->where('subject_id', $subject->id)
            ->get(['actor_type', 'actor_id'])
            ->map(static fn (object $row): array => [(string) $row->actor_type, $row->actor_id === null ? null : (string) $row->actor_id])
            ->all());
    }
}
