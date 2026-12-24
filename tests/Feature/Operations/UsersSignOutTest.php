<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Operations;

use App\Auth\OrganisationContext;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 🛑 RM-716 (§8.13.3, ASVS V7.4.2 and V7.4.5): an administrator can end every
 * session one person holds. Nobody could: a person removed from every role,
 * or whose cookie was stolen, stayed signed in until the idle timeout.
 */
final class UsersSignOutTest extends TestCase
{
    use DatabaseTransactions;

    public function test_an_operator_ends_every_dashboard_session_of_one_person(): void
    {
        app(OrganisationContext::class)->spanAllOrganisations();
        $person = User::factory()->create();
        $other = User::factory()->create();

        foreach ([$person, $person, $other] as $holder) {
            DB::table('sessions')->insert([
                'id' => bin2hex(random_bytes(20)),
                'user_id' => $holder->id,
                'ip_address' => '203.0.113.7',
                'user_agent' => 'test',
                'payload' => base64_encode('irrelevant'),
                'last_activity' => now()->getTimestamp(),
            ]);
        }

        $this->assertSame(0, Artisan::call('docup:users:sign-out', ['email' => $person->email]));
        $this->assertSame(2, DB::table('sessions')->where('user_id', $person->id)->count(), 'a run without --confirm ended sessions');

        $this->assertSame(0, Artisan::call('docup:users:sign-out', ['email' => $person->email, '--confirm' => true]));

        $this->assertSame(0, DB::table('sessions')->where('user_id', $person->id)->count(), '🛑 the person is still signed in');
        $this->assertSame(1, DB::table('sessions')->where('user_id', $other->id)->count(), 'somebody else was signed out');
        $this->assertSame(1, DB::table('audit_events')->where('action', 'user.sessions.ended')->where('subject_id', $person->id)->count());
        $this->assertSame(1, Artisan::call('docup:users:sign-out', ['email' => 'nobody@example.test', '--confirm' => true]));
    }
}
