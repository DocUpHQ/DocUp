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
 * 🛑 §8.24.10 and §10.8's `agent_grant` row: every MCP request looks its
 * token up, with no positive cache, so expiry, revocation, a block and a
 * deprovisioned reader each take effect on the next request.
 */
final class McpBearerValidationTest extends TestCase
{
    use DatabaseTransactions;
    use OAuthFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpOAuth();
    }

    public function test_a_valid_token_is_a_reader_identity_principal(): void
    {
        $this->mcp($this->tokens()['access_token'])->assertOk()->assertJsonPath('result.tools.0.name', 'search');
    }

    /** 🛑 oauth-005: a token for one endpoint is nothing at another. */
    public function test_a_token_for_another_endpoint_is_invalid_there(): void
    {
        $access = $this->tokens()['access_token'];

        $refused = $this->mcp($access, $this->otherOrganisation)->assertStatus(401);
        $this->assertStringContainsString('error="'.AbuseCorpus::expect('oauth-005').'"', (string) $refused->headers->get('WWW-Authenticate'));
    }

    public function test_an_expired_token_is_a_401_with_the_metadata_pointer(): void
    {
        $access = $this->tokens()['access_token'];
        DB::table('oauth_tokens')->where('kind', 'access')->update(['expires_at' => now()->subSecond()]);

        $challenge = (string) $this->mcp($access)->assertStatus(401)->headers->get('WWW-Authenticate');
        $this->assertStringContainsString('resource_metadata="'.$this->issuer().'/.well-known/oauth-protected-resource/mcp/', $challenge);
        $this->assertStringContainsString('error="invalid_token"', $challenge);
    }

    public function test_a_blocked_client_is_refused_on_the_next_request(): void
    {
        $access = $this->tokens()['access_token'];
        $this->mcp($access)->assertOk();

        $this->clients->blocked[] = self::PUBLIC_CLIENT;

        $this->mcp($access)->assertStatus(401);
    }

    public function test_switching_the_organisation_off_refuses_the_token(): void
    {
        $access = $this->tokens()['access_token'];

        DB::table('organisations')->where('id', $this->organisation->id)->update(['agent_access' => 'off']);

        $this->mcp($access)->assertNotFound();
    }
}
