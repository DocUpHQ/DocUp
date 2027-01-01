<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\OAuth;

use App\Enums\LimiterName;
use App\OAuth\AuthorizationCodes;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Support\AbuseCorpus;
use Tests\Support\OAuthFixture;
use Tests\TestCase;

/**
 * 🛑 §8.24.10's authorization-code grant: PKCE S256 only, the exact
 * redirect, the RFC 8707 resource, RFC 9207's `iss`, and codes that are
 * single use and live 60 seconds.
 */
final class OAuthAuthorizationCodeTest extends TestCase
{
    use DatabaseTransactions;
    use OAuthFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpOAuth();
    }

    public function test_a_valid_request_returns_a_code_with_state_and_iss_and_the_code_buys_tokens(): void
    {
        $query = $this->redirectQuery($this->authorize());

        $this->assertStringStartsWith('docup_oac_', $query['code']);
        $this->assertSame('xyz', $query['state']);
        $this->assertSame($this->issuer(), $query['iss']);

        $token = $this->exchange($query['code'])->assertOk();
        $this->assertSame('Bearer', $token->json('token_type'));
        $this->assertSame('docs:read', $token->json('scope'));
        $this->assertLessThanOrEqual(3600, $token->json('expires_in'));
        $this->assertStringStartsWith('docup_oat_', (string) $token->json('access_token'));
        $this->assertStringStartsWith('docup_ort_', (string) $token->json('refresh_token'));
        $this->assertStringContainsString('no-store', (string) $token->headers->get('Cache-Control'));

        // 🛑 §9.1.4: no secret is stored, only its hash.
        foreach (['access_token', 'refresh_token'] as $kind) {
            $this->assertSame(0, DB::table('oauth_tokens')->where('secret_hash', (string) $token->json($kind))->count());
        }
    }

    /** 🛑 oauth-004: no PKCE, or `plain`, is refused at the client's redirect. */
    public function test_pkce_is_s256_only(): void
    {
        foreach ([['code_challenge_method' => 'plain'], ['code_challenge_method' => null], ['code_challenge' => null]] as $overrides) {
            $query = $this->redirectQuery($this->authorize($overrides));

            $this->assertSame(AbuseCorpus::expect('oauth-004'), $query['error'], (string) json_encode($overrides));
            $this->assertSame($this->issuer(), $query['iss'], 'RFC 9207: iss on errors too');
            $this->assertArrayNotHasKey('code', $query);
        }
    }

    public function test_an_unregistered_redirect_or_unknown_client_is_shown_here_and_never_redirected(): void
    {
        foreach ([
            ['redirect_uri' => 'https://agent.example.test/callback/../evil'],
            ['redirect_uri' => 'https://evil.example.test/callback'],
            ['redirect_uri' => null],
            ['client_id' => 'https://unknown.example.test/client.json'],
        ] as $overrides) {
            $response = $this->authorize($overrides);

            $response->assertStatus(400);
            $this->assertNull($response->headers->get('Location'), (string) json_encode($overrides));
        }
    }

    /** 🛑 oauth-003: a wrong or missing resource is `invalid_target`. */
    public function test_the_resource_must_be_an_enabled_endpoint(): void
    {
        foreach ([null, 'https://elsewhere.example.test/mcp/'.$this->organisation->slug, $this->resource().'/', $this->resource().'?x=1', $this->issuer().'/mcp/no-such-org'] as $resource) {
            $response = $this->authorize(['resource' => $resource]);

            $response->assertStatus(400);
            $this->assertStringContainsString(AbuseCorpus::expect('oauth-003'), (string) $response->getContent(), (string) $resource);
        }

        $this->exchange($this->code(), ['resource' => $this->resource($this->otherOrganisation)])
            ->assertStatus(400)->assertJson(['error' => 'invalid_grant']);
        $this->exchange($this->code(), ['resource' => 'https://elsewhere.example.test/mcp/x'])
            ->assertStatus(400)->assertJson(['error' => 'invalid_target']);
    }

    public function test_the_scope_is_docs_read_only(): void
    {
        $this->assertSame('invalid_scope', $this->redirectQuery($this->authorize(['scope' => 'docs:read offline_access']))['error']);
        $this->assertSame('unsupported_response_type', $this->redirectQuery($this->authorize(['response_type' => 'token']))['error']);
    }

    /**
     * 🛑 ASVS V10.4.4 (RM-843): the token endpoint grants only what the
     * metadata advertises. The password and client-credentials grants, and a
     * made-up one, are refused by name, and none buys a token.
     */
    public function test_no_grant_the_metadata_does_not_advertise_is_accepted(): void
    {
        foreach (['password', 'client_credentials', 'implicit', 'urn:example:made-up'] as $grant) {
            $this->form('/oauth/token', [
                'grant_type' => $grant,
                'client_id' => self::PUBLIC_CLIENT,
                'username' => 'reader@example.test',
                'password' => 'a-password',
                'resource' => $this->resource(),
            ])->assertStatus(400)->assertJson(['error' => 'unsupported_grant_type'])->assertJsonMissing(['token_type' => 'Bearer']);
        }
    }

    /** 🛑 oauth-001: a code works once; a replay is refused and revokes what it bought. */
    public function test_a_code_is_single_use_and_its_replay_revokes_the_grant(): void
    {
        $code = $this->code();
        $access = (string) $this->exchange($code)->assertOk()->json('access_token');
        $this->mcp($access)->assertOk();

        $this->exchange($code)->assertStatus(400)->assertJson(['error' => AbuseCorpus::expect('oauth-001')]);

        $this->mcp($access)->assertStatus(401);
    }

    public function test_a_code_is_bound_to_its_verifier_redirect_and_client_and_expires(): void
    {
        $this->exchange($this->code(), ['code_verifier' => str_repeat('a', 64)])->assertStatus(400)->assertJson(['error' => 'invalid_grant']);
        $this->exchange($this->code(), ['redirect_uri' => 'https://agent.example.test/other'])->assertStatus(400)->assertJson(['error' => 'invalid_grant']);
        $this->exchange($this->code(), ['client_id' => 'acme-ci'])->assertStatus(401)->assertJson(['error' => 'invalid_client']);

        $code = $this->code();
        DB::table('oauth_authorization_codes')->update(['expires_at' => now()->subSecond()]);
        $this->exchange($code)->assertStatus(400)->assertJson(['error' => 'invalid_grant']);

        $issued = DB::table('oauth_authorization_codes')->orderByDesc('id')->first();
        $this->assertNotNull($issued);
        $this->assertLessThanOrEqual(AuthorizationCodes::LIFETIME_SECONDS, strtotime((string) $issued->expires_at) - strtotime((string) $issued->created_at) + 1);
    }

    /**
     * The evidence behind `AuthorizationRequest::redirectTo()`'s taint
     * escape: whatever `state` holds, the browser goes to the registered
     * redirect and nowhere else, on success and on error.
     */
    public function test_a_hostile_state_cannot_move_the_redirect(): void
    {
        foreach (['https://evil.example.test/', 'x&redirect_uri=https://evil.example.test', 'x#@evil.example.test', ' javascript:alert(1)', '/../../evil', 'x?y=1&iss=https://evil.example.test'] as $state) {
            foreach ([[], ['code_challenge_method' => 'plain']] as $overrides) {
                // One request per case: twelve is well inside `oauth_authorize`'s 30 a minute.
                $response = $this->authorize(['state' => $state] + $overrides);
                $location = (string) $response->headers->get('Location');

                $this->assertStringStartsWith(self::REDIRECT.'?', $location, $state);
                $this->assertSame(self::REDIRECT, strtok($location, '?'), $state);
                $this->assertStringNotContainsString('#', $location, $state);
                $this->assertSame($state, $this->redirectQuery($response)['state'], 'state comes back unchanged');
                $this->assertSame($this->issuer(), $this->redirectQuery($response)['iss']);
            }
        }
    }

    /** RFC 6749 Appendix A: a `state` outside VSCHAR is refused, shown here and never redirected. */
    public function test_a_state_outside_vschar_is_refused_not_echoed(): void
    {
        foreach (["\r\nLocation: https://evil.example.test", "caf\u{e9}", "x\x00y", str_repeat('s', 513)] as $state) {
            $response = $this->authorize(['state' => $state]);

            $response->assertStatus(400);
            $this->assertNull($response->headers->get('Location'));
        }
    }

    /** §8.24.15: `oauth_authorize` answers 429 with `Retry-After` past its limit. */
    public function test_the_authorize_limiter_fires(): void
    {
        for ($i = 0; $i < LimiterName::OAuthAuthorize->default(); $i++) {
            $this->get('/oauth/authorize?client_id=x')->assertStatus(400);
        }

        $refused = $this->get('/oauth/authorize?client_id=x')->assertStatus(429);
        $this->assertNotNull($refused->headers->get('Retry-After'));
    }

    public function test_a_parameter_sent_twice_is_refused(): void
    {
        $this->get('/oauth/authorize?client_id=a&client_id=b')->assertStatus(400);
    }

    public function test_a_confidential_client_authenticates_with_basic(): void
    {
        $this->form('/oauth/token', ['grant_type' => 'refresh_token', 'refresh_token' => 'x', 'client_id' => 'acme-ci', 'resource' => $this->resource()])
            ->assertStatus(401)->assertJson(['error' => 'invalid_client']);

        $basic = 'Basic '.base64_encode('acme-ci:wrong');
        $this->form('/oauth/token', ['grant_type' => 'refresh_token', 'refresh_token' => 'x', 'resource' => $this->resource()], ['Authorization' => $basic])
            ->assertStatus(401);

        $basic = 'Basic '.base64_encode('acme-ci:'.self::CONFIDENTIAL_SECRET);
        $this->form('/oauth/token', ['grant_type' => 'refresh_token', 'refresh_token' => 'x', 'resource' => $this->resource()], ['Authorization' => $basic])
            ->assertStatus(400)->assertJson(['error' => 'invalid_grant']);
    }
}
