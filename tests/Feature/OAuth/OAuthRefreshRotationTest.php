<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\OAuth;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Support\AbuseCorpus;
use Tests\Support\OAuthFixture;
use Tests\TestCase;

/**
 * 🛑 §8.24.10: refresh tokens rotate on every use, reuse of a rotated one
 * revokes the whole grant, and a grant ends at the earlier of the
 * organisation's lifetime and the reader's session.
 */
final class OAuthRefreshRotationTest extends TestCase
{
    use DatabaseTransactions;
    use OAuthFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpOAuth();
    }

    public function test_a_refresh_rotates_both_tokens(): void
    {
        $first = $this->tokens();
        $second = $this->refresh($first['refresh_token'])->assertOk();

        $this->assertNotSame($first['refresh_token'], $second->json('refresh_token'));
        $this->assertNotSame($first['access_token'], $second->json('access_token'));
        $this->mcp((string) $second->json('access_token'))->assertOk();
    }

    /** 🛑 oauth-002: a rotated refresh token presented again ends the grant. */
    public function test_reusing_a_rotated_refresh_token_revokes_the_grant(): void
    {
        $first = $this->tokens();
        $second = $this->refresh($first['refresh_token'])->assertOk();

        $this->refresh($first['refresh_token'])->assertStatus(400)->assertJson(['error' => AbuseCorpus::expect('oauth-002')]);

        $this->mcp((string) $second->json('access_token'))->assertStatus(401);
        $this->refresh((string) $second->json('refresh_token'))->assertStatus(400)->assertJson(['error' => 'invalid_grant']);
        $this->assertSame('refresh_reuse', DB::table('oauth_grants')->value('revoked_reason'));
        $this->assertSame(1, DB::table('audit_events')->where('action', 'oauth.refresh_reuse_refused')->count());
    }

    public function test_a_refresh_is_bound_to_its_client_and_endpoint(): void
    {
        $first = $this->tokens();

        $this->form('/oauth/token', [
            'grant_type' => 'refresh_token',
            'refresh_token' => $first['refresh_token'],
            'client_id' => self::PUBLIC_CLIENT,
            'resource' => $this->resource($this->otherOrganisation),
        ])->assertStatus(400)->assertJson(['error' => 'invalid_grant']);
    }

    public function test_the_grant_lifetime_is_the_organisations_capped_by_the_readers_session(): void
    {
        DB::table('organisations')->where('id', $this->organisation->id)->update(['agent_grant_days' => 7]);
        $this->tokens();
        $grant = DB::table('oauth_grants')->orderByDesc('id')->first();
        $this->assertNotNull($grant);
        $this->assertEqualsWithDelta(7 * 86400, strtotime((string) $grant->expires_at) - time(), 5);

        // As an external binding's reader would hold it: an eight-hour session.
        config(['testing.oauth_session_seconds' => 8 * 3600]);

        $tokens = $this->tokens();
        $grant = DB::table('oauth_grants')->orderByDesc('id')->first();
        $this->assertNotNull($grant);
        $this->assertEqualsWithDelta(8 * 3600, strtotime((string) $grant->expires_at) - time(), 5, 'an external session caps the grant');

        DB::table('oauth_grants')->where('id', $grant->id)->update(['expires_at' => now()->subSecond()]);
        $this->mcp($tokens['access_token'])->assertStatus(401);
        $this->refresh($tokens['refresh_token'])->assertStatus(400);
    }

    public function test_the_lifetime_is_clamped_to_ninety_days(): void
    {
        DB::table('organisations')->where('id', $this->organisation->id)->update(['agent_grant_days' => 200]);
        $this->tokens();
        $grant = DB::table('oauth_grants')->orderByDesc('id')->first();

        $this->assertNotNull($grant);
        $this->assertEqualsWithDelta(90 * 86400, strtotime((string) $grant->expires_at) - time(), 5);
    }
}
