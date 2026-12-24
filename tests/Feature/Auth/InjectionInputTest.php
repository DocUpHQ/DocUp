<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\Password;
use Tests\TestCase;

/**
 * 🛑 ASVS V1.2.4 and V1.3.11 (RM-717): hostile input, on the two paths an
 * anonymous caller reaches first. The rows cited tests that sent no such
 * input, so they would have passed with the bindings or the header encoding
 * gone.
 */
final class InjectionInputTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
    }

    /** V1.2.4: the sign-in lookup binds what it is given, so SQL in it is a string that matches nobody. */
    public function test_sql_in_a_sign_in_matches_nobody(): void
    {
        User::query()->create(['name' => 'Ada', 'email' => 'ada-'.bin2hex(random_bytes(4)).'@example.test', 'password' => 'A-new-and-long-password-1']);

        foreach (["' OR '1'='1", "x' OR 1=1 -- ", '" OR ""="'] as $hostile) {
            $this->post('/login', ['email' => $hostile, 'password' => $hostile]);
            $this->assertGuest();
        }
    }

    /** V1.3.11: a line break in a name never becomes a header of the mail sent to it. */
    public function test_a_line_break_in_a_name_never_becomes_a_mail_header(): void
    {
        config()->set('mail.default', 'array');
        $person = User::query()->create([
            'name' => "Eve\r\nBcc: attacker@example.test",
            'email' => 'eve-'.bin2hex(random_bytes(4)).'@example.test',
            'password' => 'A-new-and-long-password-1',
        ]);

        Password::broker()->sendResetLink(['email' => $person->email]);

        $transport = app('mailer')->getSymfonyTransport();
        $this->assertInstanceOf(ArrayTransport::class, $transport);
        $sent = $transport->messages();

        $this->assertCount(1, $sent, 'the reset link was not sent, so this proves nothing');
        $raw = $sent->first()->toString();

        $this->assertDoesNotMatchRegularExpression('/^Bcc:/mi', $raw, '🛑 a name added a header to the mail');
        $this->assertStringContainsString($person->email, $raw);
    }
}
