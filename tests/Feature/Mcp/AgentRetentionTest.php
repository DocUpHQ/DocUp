<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Retention\RetentionSweep;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\AgentClients;
use Tests\Support\OAuthFixture;
use Tests\TestCase;

/** §20.3's agent rows: each class is swept at its figure, and nothing sooner. */
final class AgentRetentionTest extends TestCase
{
    use AgentClients;
    use DatabaseTransactions;
    use OAuthFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepareAgentClients();
    }

    public function test_usage_older_than_its_period_goes_and_the_operator_sets_the_period(): void
    {
        foreach ([1, 29, 89, 91] as $age) {
            $this->usage($age);
        }

        $sweep = app(RetentionSweep::class);
        $this->assertSame(1, $sweep->run(dryRun: true)['agent_usage_hourly']['deleted']);
        $this->assertSame(4, $this->usageRows(), 'a dry run deletes nothing');
        $sweep->run();
        $this->assertSame(3, $this->usageRows());

        config(['retention.classes.agent_usage_hourly.days' => 30]);
        $sweep->run();
        $this->assertSame(2, $this->usageRows());
    }

    public function test_an_ended_grant_goes_after_thirty_days_with_its_tokens(): void
    {
        $this->connect($this->member());
        $grants = static fn (): int => DB::table('oauth_grants')->count();
        $sweep = app(RetentionSweep::class);

        DB::table('oauth_grants')->update(['revoked_at' => now()->subDays(29)]);
        $sweep->run();
        $this->assertSame(1, $grants());

        DB::table('oauth_grants')->update(['revoked_at' => now()->subDays(31)]);
        $sweep->run();
        $this->assertSame(0, $grants());
        $this->assertSame(0, DB::table('oauth_tokens')->count());

        $this->connect($this->member());
        DB::table('oauth_grants')->update(['expires_at' => now()->subDays(31)]);
        $sweep->run();
        $this->assertSame(0, $grants(), 'one that ran out ended too');
    }

    /** 🛑 §8.24.10: a rotated refresh token is evidence for as long as its grant is live. */
    public function test_an_old_access_token_goes_and_a_rotated_refresh_token_still_catches_its_reuse(): void
    {
        $first = $this->connect($this->member());
        $refresh = fn (string $token) => $this->form('/oauth/token', ['grant_type' => 'refresh_token', 'refresh_token' => $token, 'client_id' => self::AGENT, 'resource' => $this->resource()]);
        $refresh($first['refresh_token'])->assertOk();
        DB::table('oauth_tokens')->where('kind', 'access')->orderBy('id')->limit(1)->update(['expires_at' => now()->subDays(31)]);
        DB::table('oauth_tokens')->whereNotNull('rotated_at')->update(['rotated_at' => now()->subDays(60)]);

        app(RetentionSweep::class)->run();

        $this->assertSame(1, DB::table('oauth_tokens')->where('kind', 'access')->count());
        $refresh($first['refresh_token'])->assertStatus(400);
        $this->assertSame('refresh_reuse', DB::table('oauth_grants')->value('revoked_reason'));
    }

    public function test_the_hourly_sweep_takes_codes_unfinished_sign_ins_and_unused_metadata(): void
    {
        $this->connect($this->member());
        $this->authorize(['client_id' => self::AGENT])->assertRedirect();
        $this->publish(['client_id' => 'https://agent.example.test/other.json'], 'https://agent.example.test/other.json');
        $this->authorize(['client_id' => 'https://agent.example.test/other.json'])->assertRedirect();
        $counts = static fn (): array => [
            DB::table('oauth_authorization_codes')->count(),
            DB::table('oauth_pending_authorizations')->count(),
            DB::table('oauth_clients')->count(),
        ];
        $this->assertSame([1, 3, 2], $counts());

        Artisan::call('docup:readers:maintain', ['--no-rotate' => true]);
        $this->assertSame([1, 3, 2], $counts(), 'nothing is due yet');

        $this->travel(12)->minutes();
        Artisan::call('docup:readers:maintain', ['--no-rotate' => true]);
        $this->assertSame([0, 3, 2], $counts());

        $this->travel(25)->hours();
        Artisan::call('docup:readers:maintain', ['--no-rotate' => true]);
        $this->assertSame([0, 0, 1], $counts(), 'the application somebody still has connected keeps its name');
        $this->assertSame(self::AGENT, DB::table('oauth_clients')->value('client'));
    }

    public function test_the_report_lists_every_agent_class_with_its_figure(): void
    {
        Artisan::call('docup:retention:report', ['--json' => true]);
        $said = Artisan::output();

        foreach (['agent_usage_hourly', 'oauth_grants', 'oauth_codes', 'oauth_pending', 'oauth_client_metadata'] as $class) {
            $this->assertStringContainsString($class, $said);
        }

        $this->assertStringContainsString('10 minutes', $said);
    }

    private function usage(int $daysAgo): void
    {
        DB::table('agent_usage_hourly')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'hour' => now('UTC')->subDays($daysAgo)->startOfHour(),
            'principal_kind' => 'anonymous',
            'tool' => 'search',
            'dimension_hash' => random_bytes(32),
            'calls' => 1,
        ]);
    }

    private function usageRows(): int
    {
        return DB::table('agent_usage_hourly')->where('organisation_id', $this->organisation->id)->count();
    }
}
