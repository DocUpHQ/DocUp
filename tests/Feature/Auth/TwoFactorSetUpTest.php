<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Auth\MfaEnforcement;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

/**
 * §8.13.4: a person sets up two-step sign-in from its page, with the requests
 * the page makes (RM-474).
 *
 * Signed in through the sign-in form and not with `actingAs()`, because what
 * failed was what that form leaves in the session.
 */
final class TwoFactorSetUpTest extends TestCase
{
    use DatabaseTransactions;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->user = User::factory()->create(['password' => 'Correct-Horse-9']);
        $this->post('/login', ['email' => $this->user->email, 'password' => 'Correct-Horse-9'])->assertRedirect();
        $this->assertAuthenticatedAs($this->user);
    }

    public function test_a_person_who_has_just_signed_in_is_not_asked_again(): void
    {
        $this->get('/account/two-factor')->assertOk();

        $this->setUpTwoSteps();
    }

    public function test_after_five_minutes_the_page_asks_for_the_password_and_comes_back(): void
    {
        $this->travel(6)->minutes();

        // What a page left open meets, and what it does about it.
        $this->postJson('/user/two-factor-authentication')->assertStatus(423);
        $this->get('/account/two-factor')->assertRedirect(route('password.confirm'));

        $this->post('/user/confirm-password', ['password' => 'Correct-Horse-9'])
            ->assertRedirect(route('mfa.enrol'));

        $this->setUpTwoSteps();
    }

    /** The page's own requests, in its order. */
    private function setUpTwoSteps(): void
    {
        $this->postJson('/user/two-factor-authentication')->assertOk();
        $this->assertStringContainsString('<svg', (string) $this->getJson('/user/two-factor-qr-code')->assertOk()->json('svg'));
        $secret = $this->getJson('/user/two-factor-secret-key')->assertOk()->json('secretKey');
        $this->assertIsString($secret);

        $codes = $this->getJson('/user/two-factor-recovery-codes')->assertOk()->json();
        $this->assertIsArray($codes);
        $this->assertCount(8, $codes, 'the codes exist before the second step is on');

        $this->postJson('/user/confirmed-two-factor-authentication', ['code' => (new Google2FA)->getCurrentOtp($secret)])->assertOk();

        $this->assertTrue(MfaEnforcement::isEnrolled($this->user->refresh()));
    }
}
