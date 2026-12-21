<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\OAuth;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Support\OAuthFixture;
use Tests\TestCase;

/**
 * §8.24.10's RFC 7009 revocation: the next request is refused, only the
 * grant's own client may revoke it, and the answer never says whether a
 * token existed.
 */
final class OAuthRevocationTest extends TestCase
{
    use DatabaseTransactions;
    use OAuthFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpOAuth();
    }

    public function test_revoking_either_token_ends_the_grant_on_the_next_request(): void
    {
        foreach (['access_token', 'refresh_token'] as $kind) {
            $tokens = $this->tokens();
            $this->mcp($tokens['access_token'])->assertOk();

            $this->form('/oauth/revoke', ['token' => $tokens[$kind], 'client_id' => self::PUBLIC_CLIENT])->assertOk();

            $this->mcp($tokens['access_token'])->assertStatus(401);
            $this->refresh($tokens['refresh_token'])->assertStatus(400);
        }

        $this->assertSame(2, DB::table('audit_events')->where('action', 'oauth.grant_revoked')->where('organisation_id', $this->organisation->id)->count());
    }

    public function test_an_unknown_token_gets_the_same_answer(): void
    {
        $this->form('/oauth/revoke', ['token' => 'docup_oat_unknown', 'client_id' => self::PUBLIC_CLIENT])->assertOk();
        $this->form('/oauth/revoke', ['token' => 'anything', 'client_id' => self::PUBLIC_CLIENT])->assertOk();
    }

    public function test_another_client_cannot_revoke_a_grant(): void
    {
        $tokens = $this->tokens();

        $this->form('/oauth/revoke', ['token' => $tokens['access_token']], ['Authorization' => 'Basic '.base64_encode('acme-ci:'.self::CONFIDENTIAL_SECRET)])->assertOk();

        $this->mcp($tokens['access_token'])->assertOk();
    }
}
