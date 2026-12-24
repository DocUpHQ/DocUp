<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Session;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;
use Laravel\Fortify\Fortify;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

/**
 * 🛑 §9.3.1 (RM-717): the ASVS rows for the second factor and the session
 * identifier, each with a test that fails when its control is removed. The
 * rows cited a page that printed "5 per minute", and a request that
 * succeeded, neither of which notices the control going.
 */
final class SecondFactorTest extends TestCase
{
    use DatabaseTransactions;

    private const string PASSWORD = 'A-new-and-long-password-1';

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Cache::flush();
    }

    /** V6.6.3: five codes a minute for one pending sign-in, and then none, the right one included. */
    public function test_a_sixth_code_for_one_pending_sign_in_is_refused(): void
    {
        $person = $this->enrolled();
        $this->post('/login', ['email' => $person->email, 'password' => self::PASSWORD])->assertRedirect('/two-factor-challenge');

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->assertNotSame(429, $this->post('/two-factor-challenge', ['code' => '000000'])->getStatusCode(), 'attempt '.$attempt.' was limited early');
        }

        $this->post('/two-factor-challenge', ['code' => $this->codeFor($person)])->assertStatus(429);
        $this->assertGuest();
    }

    /** V6.4.3: a reset password is not a way round the second factor. */
    public function test_a_password_reset_still_asks_for_the_second_factor(): void
    {
        $person = $this->enrolled();
        $token = Password::broker()->createToken($person);

        $this->post('/reset-password', [
            'token' => $token,
            'email' => $person->email,
            'password' => 'A-new-and-long-password-2',
            'password_confirmation' => 'A-new-and-long-password-2',
        ])->assertSessionHasNoErrors();
        $this->assertGuest();

        $this->post('/login', ['email' => $person->email, 'password' => 'A-new-and-long-password-2'])->assertRedirect('/two-factor-challenge');
        $this->assertGuest();
    }

    /** V7.2.4: signing in replaces the session identifier, so one fixed before it is worth nothing. */
    public function test_signing_in_replaces_the_session_identifier(): void
    {
        $person = User::query()->create(['name' => 'Ola', 'email' => 'sid-'.bin2hex(random_bytes(4)).'@example.test', 'password' => self::PASSWORD]);

        $this->get('/login')->assertOk();
        $before = Session::getId();

        $this->post('/login', ['email' => $person->email, 'password' => self::PASSWORD]);

        $this->assertAuthenticatedAs($person);
        $this->assertNotSame($before, Session::getId(), '🛑 the identifier from before sign-in is still the session');
    }

    private function enrolled(): User
    {
        $person = User::query()->create([
            'name' => 'Dana',
            'email' => 'second-'.bin2hex(random_bytes(4)).'@example.test',
            'password' => self::PASSWORD,
        ]);
        app(EnableTwoFactorAuthentication::class)($person);
        $person->forceFill(['two_factor_confirmed_at' => now()])->save();

        return $person->refresh();
    }

    private function codeFor(User $person): string
    {
        $secret = Fortify::currentEncrypter()->decrypt((string) $person->two_factor_secret);
        $this->assertIsString($secret);

        return app(Google2FA::class)->getCurrentOtp($secret);
    }
}
