<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Enums\LimiterName;
use App\Limits\LimiterRegistry;
use App\Metrics\Exposition;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\AgentClients;
use Tests\Support\OAuthFixture;
use Tests\TestCase;

/**
 * §8.24.15: every limiter answers 429 with `Retry-After`, its figure comes
 * from one registry, and an organisation's override is the one that counts.
 */
final class McpRateLimitTest extends TestCase
{
    use AgentClients;
    use DatabaseTransactions;
    use OAuthFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepareAgentClients();
        DB::table('organisations')->whereIn('id', [$this->organisation->id, $this->otherOrganisation->id])->update(['agent_client_policy' => 'any']);
    }

    public function test_a_person_is_limited_across_every_agent_they_connect(): void
    {
        config(['docup.limits.mcp_principal' => '3']);
        $reader = $this->member();
        $first = $this->connect($reader)['access_token'];
        $second = $this->connect($reader)['access_token'];

        $this->mcp($first)->assertOk();
        $this->mcp($second)->assertOk();
        $this->mcp($first)->assertOk();
        $this->assertLimited($this->mcp($second), 'a second grant is not a second allowance');

        $this->mcp($this->connect($this->member())['access_token'])->assertOk();
    }

    public function test_an_application_is_limited_across_the_people_who_use_it(): void
    {
        config(['docup.limits.mcp_client' => '2']);
        $tokens = [$this->connect($this->member())['access_token'], $this->connect($this->member())['access_token'], $this->connect($this->member())['access_token']];

        $this->mcp($tokens[0])->assertOk();
        $this->mcp($tokens[1])->assertOk();
        $this->assertLimited($this->mcp($tokens[2]));
    }

    public function test_an_anonymous_agent_is_limited_by_address_and_a_signed_in_one_is_not(): void
    {
        config(['docup.mcp.anonymous' => true, 'docup.limits.mcp_anonymous' => '2']);
        $token = $this->connect($this->member())['access_token'];

        $this->assertNotSame(429, $this->anonymous()->getStatusCode());
        $this->assertNotSame(429, $this->anonymous()->getStatusCode());
        $this->assertLimited($this->anonymous());
        $this->mcp($token)->assertOk();
    }

    public function test_the_sign_in_and_token_endpoints_are_limited(): void
    {
        config(['docup.limits.oauth_authorize' => '1', 'docup.limits.oauth_token' => '2']);

        $this->authorize(['client_id' => self::AGENT])->assertRedirect();
        $refused = $this->authorize(['client_id' => self::AGENT])->assertStatus(429);
        $this->assertGreaterThan(0, (int) $refused->headers->get('Retry-After'));

        $this->spendUnknown()->assertStatus(400);
        $this->spendUnknown()->assertStatus(400);
        $this->assertLimited($this->spendUnknown());
    }

    public function test_the_token_endpoint_is_limited_by_the_application_named(): void
    {
        config(['docup.limits.oauth_token_client' => '1']);

        $this->spendUnknown()->assertStatus(400);
        $this->assertLimited($this->spendUnknown());
        $other = $this->form('/oauth/token', ['grant_type' => 'refresh_token', 'refresh_token' => 'x', 'client_id' => 'https://other.example.test/client.json', 'resource' => $this->resource()]);
        $this->assertNotSame(429, $other->getStatusCode(), 'another application has its own');
    }

    /** §9.3.5: an override is that organisation's, both ways, and nobody else's. */
    public function test_an_organisations_override_is_the_figure_in_force_there_only(): void
    {
        config(['docup.limits.mcp_principal' => '2', 'docup.limits.oauth_token' => '1']);
        $limits = app(LimiterRegistry::class);
        $limits->set($this->organisation, LimiterName::McpPrincipal, 4, null);
        $limits->set($this->organisation, LimiterName::OAuthToken, 50, null);
        $token = $this->connect($this->member())['access_token'];

        for ($i = 0; $i < 4; $i++) {
            $this->mcp($token)->assertOk();
        }

        $this->assertLimited($this->mcp($token));
        $this->assertSame(2, $limits->perMinute(LimiterName::McpPrincipal, $this->otherOrganisation->id));

        // Naming the organisation with an exception does not raise the limit for another.
        $elsewhere = fn (): TestResponse => $this->form('/oauth/token', ['grant_type' => 'refresh_token', 'refresh_token' => 'x', 'client_id' => self::AGENT, 'resource' => $this->resource($this->otherOrganisation)]);
        $this->assertNotSame(429, $elsewhere()->getStatusCode());
        $this->assertLimited($elsewhere());

        $limits->set($this->organisation, LimiterName::McpPrincipal, null, null);
        $this->assertSame(2, $limits->perMinute(LimiterName::McpPrincipal, $this->organisation->id));
    }

    public function test_a_figure_that_is_not_one_leaves_the_documented_default(): void
    {
        $limits = app(LimiterRegistry::class);

        foreach (LimiterName::cases() as $limiter) {
            foreach (['sixty', '', null, []] as $nonsense) {
                config(['docup.limits.'.$limiter->value => $nonsense]);
                $this->assertSame($limiter->default(), $limits->perMinute($limiter), '🛑 never a limit of nought');
            }

            config(['docup.limits.'.$limiter->value => '0']);
            $this->assertSame(1, $limits->perMinute($limiter));
            $this->assertStringContainsString("env('".$limiter->variable()."')", (string) file_get_contents(config_path('docup.php')));
        }
    }

    public function test_the_command_sets_clears_and_audits_an_override(): void
    {
        $slug = (string) $this->organisation->slug;

        $this->assertSame(0, Artisan::call('docup:limits', ['organisation' => $slug, '--set' => ['mcp_principal=500', 'mcp_client=9000']]));
        $this->assertStringContainsString('500 a minute (its own)', Artisan::output());
        $this->assertSame(1, Artisan::call('docup:limits', ['organisation' => $slug, '--set' => ['mcp_principal=7', 'nonsense=3']]), 'one mistyped name changes nothing');
        $this->assertSame(500, app(LimiterRegistry::class)->perMinute(LimiterName::McpPrincipal, $this->organisation->id));
        $this->assertSame(1, Artisan::call('docup:limits', ['organisation' => $slug, '--set' => ['mcp_principal=0']]));
        $this->assertSame(1, Artisan::call('docup:limits', ['--set' => ['mcp_principal=5']]), 'the installation\'s are the environment\'s');
        $this->assertSame(0, Artisan::call('docup:limits', ['organisation' => $slug, '--clear' => ['mcp_principal'], '--json' => true]));
        $this->assertSame(['per_minute' => 120, 'overridden' => false], json_decode(Artisan::output(), true)['mcp_principal']);

        $events = DB::table('audit_events')->where('action', 'organisation.limit_updated')->where('organisation_id', $this->organisation->id)->get();
        $this->assertCount(3, $events);
        $this->assertSame(['changed_by_operator'], $events->pluck('reason_code')->unique()->values()->all());
    }

    /** §8.24.18: requests by tool and outcome, tokens issued and refused, and limiter hits, all published. */
    public function test_the_metrics_publish_what_was_counted(): void
    {
        config(['docup.limits.mcp_principal' => '1']);
        $token = $this->connect($this->member())['access_token'];
        $this->spendUnknown()->assertStatus(400);
        $this->mcp($token)->assertOk();
        $this->assertLimited($this->mcp($token));

        $metrics = app(Exposition::class)->render();

        foreach ([
            'docup_mcp_requests_total{method="tools/list",tool="none",outcome="ok"} 1',
            'docup_mcp_requests_total{method="none",tool="none",outcome="rate_limited"} 1',
            'docup_mcp_request_duration_seconds_count{tool="none"} 2',
            'docup_oauth_tokens_total{grant_type="authorization_code",outcome="issued"} 1',
            'docup_oauth_tokens_total{grant_type="refresh_token",outcome="refused"} 1',
            'docup_limiter_hits_total{limiter="mcp_principal"} 1',
        ] as $line) {
            $this->assertStringContainsString($line, $metrics);
        }
    }

    /**
     * A well-formed request from a known application, with a token that is nobody's.
     *
     * @return TestResponse<Response>
     */
    private function spendUnknown(): TestResponse
    {
        return $this->form('/oauth/token', ['grant_type' => 'refresh_token', 'refresh_token' => 'docup_ort_nothing', 'client_id' => self::AGENT, 'resource' => $this->resource()]);
    }

    /** @return TestResponse<Response> */
    private function anonymous(): TestResponse
    {
        return $this->call('POST', '/mcp/'.$this->organisation->slug, [], [], [], ['CONTENT_TYPE' => 'application/json'], '{}');
    }

    /** @param  TestResponse<Response>  $response */
    private function assertLimited(TestResponse $response, string $because = ''): void
    {
        $this->assertSame(429, $response->getStatusCode(), $because);
        $this->assertSame('rate_limited', $response->json('error'));
        $wait = (int) $response->headers->get('Retry-After');
        $this->assertGreaterThan(0, $wait);
        $this->assertLessThanOrEqual(60, $wait);
    }
}
