<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\OAuth;

use App\Console\Doctor\Checks\McpCheck;
use App\Console\Doctor\DoctorReport;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Support\OAuthFixture;
use Tests\TestCase;

/**
 * §8.24.10's metadata: RFC 8414 for the server, RFC 9728 per endpoint, and
 * the 401 that points a client at them.
 */
final class OAuthMetadataTest extends TestCase
{
    use DatabaseTransactions;
    use OAuthFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpOAuth();
    }

    public function test_the_server_metadata_advertises_exactly_what_is_enforced(): void
    {
        $metadata = $this->getJson('/.well-known/oauth-authorization-server')->assertOk()->json();

        $this->assertSame($this->issuer(), $metadata['issuer']);
        $this->assertSame($this->issuer().'/oauth/authorize', $metadata['authorization_endpoint']);
        $this->assertSame($this->issuer().'/oauth/token', $metadata['token_endpoint']);
        $this->assertSame($this->issuer().'/oauth/revoke', $metadata['revocation_endpoint']);
        $this->assertSame(['code'], $metadata['response_types_supported']);
        $this->assertSame(['S256'], $metadata['code_challenge_methods_supported']);
        $this->assertSame(['authorization_code', 'refresh_token', 'urn:ietf:params:oauth:grant-type:jwt-bearer'], $metadata['grant_types_supported']);
        $this->assertSame(['urn:ietf:params:oauth:grant-profile:id-jag'], $metadata['authorization_grant_profiles_supported'], '§8.24.12, as draft-04 §7.2 names it');
        $this->assertSame(['none', 'client_secret_basic'], $metadata['token_endpoint_auth_methods_supported']);
        $this->assertSame(['docs:read'], $metadata['scopes_supported'], 'one scope, and no offline_access');
        $this->assertTrue($metadata['authorization_response_iss_parameter_supported']);
        $this->assertTrue($metadata['client_id_metadata_document_supported']);
        $this->assertArrayNotHasKey('registration_endpoint', $metadata, '§8.24.11: no dynamic client registration');
    }

    public function test_each_enabled_endpoint_has_protected_resource_metadata(): void
    {
        $metadata = $this->getJson('/.well-known/oauth-protected-resource/mcp/'.$this->organisation->slug)->assertOk()->json();

        $this->assertSame([
            'resource' => $this->resource(),
            'authorization_servers' => [$this->issuer()],
            'scopes_supported' => ['docs:read'],
            'bearer_methods_supported' => ['header'],
        ], $metadata);
    }

    public function test_a_disabled_or_unknown_endpoint_has_no_metadata(): void
    {
        $this->get('/.well-known/oauth-protected-resource/mcp/no-such-organisation')->assertNotFound();

        $this->organisation->forceFill(['agent_access' => 'off'])->save();
        $this->get('/.well-known/oauth-protected-resource/mcp/'.$this->organisation->slug)->assertNotFound();

        config(['docup.mcp.enabled' => false]);
        $this->get('/.well-known/oauth-authorization-server')->assertNotFound();
    }

    public function test_the_issuer_is_the_configured_dashboard_origin_never_the_host_header(): void
    {
        config(['docup.origins.app' => 'docs-admin.example.test']);

        $metadata = $this->call('GET', '/.well-known/oauth-authorization-server', [], [], [], ['HTTP_HOST' => 'evil.example.test'])->json();

        $this->assertSame('https://docs-admin.example.test', $metadata['issuer']);
    }

    /** §8.24.18: the doctor reports an issuer that is not https, and metadata that does not answer. */
    public function test_the_doctor_checks_the_issuer_and_the_metadata(): void
    {
        $run = static function (): string {
            $report = new DoctorReport;
            (new McpCheck)->run($report);

            return (string) json_encode($report->results(), JSON_UNESCAPED_SLASHES);
        };

        $this->assertStringContainsString('no dashboard origin (DOCUP_APP_HOST)', $run());

        /*
         * The origin the suite booted with (phpunit.xml), because the serving
         * routes read it once, at registration, as production does; an origin
         * invented mid-test would be routed as a custom documentation domain.
         */
        $booted = (string) getenv('DOCUP_APP_HOST');
        config(['docup.origins.app' => $booted]);
        $said = $run();
        $this->assertStringContainsString('issuer https://'.$booted.'; metadata answers', $said);
        $this->assertFalse(str_contains($said, '"fail"'), $said);
    }

    public function test_a_401_names_the_metadata_and_the_scope(): void
    {
        $challenge = (string) $this->mcp('docup_oat_nothing')->assertStatus(401)->headers->get('WWW-Authenticate');

        $this->assertSame(
            'Bearer resource_metadata="'.$this->issuer().'/.well-known/oauth-protected-resource/mcp/'.$this->organisation->slug.'", scope="docs:read", error="invalid_token"',
            $challenge,
        );
    }
}
