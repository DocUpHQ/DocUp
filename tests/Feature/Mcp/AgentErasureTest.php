<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\DataProtection\DataSubject;
use App\DataProtection\DsarExport;
use App\DataProtection\Erasures;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Support\AgentClients;
use Tests\Support\OAuthFixture;
use Tests\TestCase;

/**
 * 🛑 §8.22.7 for a person's agents: the export lists their grants and usage,
 * and erasure ends and removes both, whichever way they signed in.
 */
final class AgentErasureTest extends TestCase
{
    use AgentClients;
    use DatabaseTransactions;
    use OAuthFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepareAgentClients();
    }

    public function test_a_users_grants_and_usage_are_exported_and_nobody_elses(): void
    {
        $reader = $this->member();
        $this->use($this->connect($reader)['access_token']);
        $this->use($this->connect($this->member())['access_token']);

        $tables = app(DsarExport::class)->forSubject(DataSubject::User, $reader->id, (string) $reader->email)['tables'];

        $this->assertCount(1, $tables['oauth_grants']['rows']);
        $this->assertSame(self::AGENT, $tables['oauth_grants']['rows'][0]['client']);
        $this->assertCount(1, $tables['agent_usage_hourly']['rows']);
        $this->assertSame('list_projects', $tables['agent_usage_hourly']['rows'][0]['tool']);
        $this->assertSame(1, $tables['agent_usage_hourly']['rows'][0]['calls']);
    }

    public function test_erasing_a_user_removes_their_grants_tokens_and_usage_and_records_the_end(): void
    {
        $reader = $this->member();
        $other = $this->member();
        $token = $this->connect($reader)['access_token'];
        $kept = $this->connect($other)['access_token'];
        $this->use($token);
        $this->use($kept);
        $grant = DB::table('oauth_grants')->where('user_id', $reader->id)->value('id');

        app(Erasures::class)->erase(DataSubject::User, $reader->id, (string) $reader->email);

        $this->mcp($token)->assertStatus(401);
        $this->assertSame(0, DB::table('oauth_grants')->where('user_id', $reader->id)->count());
        $this->assertSame(0, DB::table('oauth_tokens')->where('grant_id', $grant)->count());
        $this->assertSame(0, DB::table('agent_usage_hourly')->where('principal_id', $reader->id)->count());
        $this->assertSame('user_erased', DB::table('audit_events')->where('action', 'oauth.grant_revoked')->where('subject_id', $grant)->value('reason_code'));

        $this->mcp($kept)->assertOk();
        $this->assertSame(1, DB::table('agent_usage_hourly')->where('principal_id', $other->id)->count());
    }

    public function test_erasing_a_reader_identity_does_the_same(): void
    {
        $identity = Uuid::v7();
        $this->connect($this->member());
        $grant = DB::table('oauth_grants')->value('id');
        DB::table('oauth_grants')->update(['reader_identity_id' => $identity, 'user_id' => null, 'binding_id' => $this->bindingId, 'subject_hash' => random_bytes(32)]);
        DB::table('agent_usage_hourly')->insert([
            'id' => Uuid::v7(), 'organisation_id' => $this->organisation->id, 'hour' => now('UTC')->startOfHour(),
            'principal_kind' => 'reader_identity', 'principal_id' => $identity, 'tool' => 'fetch', 'dimension_hash' => random_bytes(32), 'calls' => 4,
        ]);

        $tables = app(DsarExport::class)->forSubject(DataSubject::ReaderIdentity, $identity)['tables'];
        $this->assertCount(1, $tables['oauth_grants']['rows']);
        $this->assertSame(4, $tables['agent_usage_hourly']['rows'][0]['calls']);

        app(Erasures::class)->erase(DataSubject::ReaderIdentity, $identity);

        $this->assertSame(0, DB::table('oauth_grants')->count());
        $this->assertSame(0, DB::table('agent_usage_hourly')->where('principal_id', $identity)->count());
        $this->assertSame('reader_erased', DB::table('audit_events')->where('action', 'oauth.grant_revoked')->where('subject_id', $grant)->value('reason_code'));
    }

    private function use(string $token): void
    {
        $this->call('POST', '/mcp/'.$this->organisation->slug, [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_AUTHORIZATION' => 'Bearer '.$token,
            'HTTP_MCP_PROTOCOL_VERSION' => '2026-07-28',
            'HTTP_MCP_METHOD' => 'tools/call',
            'HTTP_MCP_NAME' => 'list_projects',
        ], (string) json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => [
            'name' => 'list_projects', 'arguments' => new \stdClass, '_meta' => ['io.modelcontextprotocol/protocolVersion' => '2026-07-28'],
        ]]))->assertOk();
    }
}
