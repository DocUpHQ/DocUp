<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Console\Doctor\Checks\McpCheck;
use App\Console\Doctor\DoctorReport;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\Support\AgentClients;
use Tests\Support\OAuthFixture;
use Tests\TestCase;

/** §8.24.18's four doctor findings about MCP. */
final class DoctorMcpChecksTest extends TestCase
{
    use AgentClients;
    use DatabaseTransactions;
    use OAuthFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepareAgentClients();
    }

    public function test_anonymous_access_is_a_warning(): void
    {
        $this->assertSame('pass', $this->finding('MCP server')['status']);

        config(['docup.mcp.anonymous' => true]);
        $finding = $this->finding('MCP server');
        $this->assertSame('warn', $finding['status']);
        $this->assertStringContainsString('Anonymous access is on', $finding['detail']);
    }

    public function test_an_issuer_that_cannot_be_https_is_a_failure(): void
    {
        $this->assertSame('fail', $this->finding('MCP authorization server')['status']);
    }

    public function test_metadata_that_does_not_answer_is_a_failure(): void
    {
        config(['docup.origins.app' => (string) getenv('DOCUP_APP_HOST')]);
        $this->assertSame('pass', $this->finding('MCP authorization server')['status']);

        // Not the host the dashboard answers on, so the kernel finds no such route.
        config(['docup.origins.app' => 'nowhere.example.test']);
        $this->assertSame('fail', $this->finding('MCP authorization server')['status']);
    }

    /**
     * 🛑 The Health page runs this check while it is being served, and its
     * scripts are linked afterwards. The check left the application at
     * `https://` and the default port, so a dashboard on any other address
     * linked scripts that do not exist, and the page was blank.
     */
    public function test_the_check_leaves_the_page_being_served_at_its_own_address(): void
    {
        $host = (string) getenv('DOCUP_APP_HOST');
        config(['docup.origins.app' => $host]);
        $serving = Request::create('http://'.$host.':8090/installation/health');
        app()->instance('request', $serving);
        $before = asset('build/app.js');

        $this->assertSame('pass', $this->finding('MCP authorization server')['status']);

        $this->assertSame('http://'.$host.':8090/build/app.js', $before);
        $this->assertSame($before, asset('build/app.js'));
        $this->assertSame($serving, request());
    }

    public function test_client_metadata_that_cannot_be_fetched_is_a_warning(): void
    {
        $this->assertStringContainsString('no application has connected yet', $this->finding('MCP application metadata')['detail']);

        $this->authorize(['client_id' => self::AGENT])->assertRedirect();
        $calls = $this->transport->callsFor(self::AGENT);
        $this->assertSame('pass', $this->finding('MCP application metadata')['status']);
        $this->assertSame($calls + 1, $this->transport->callsFor(self::AGENT), 'the document is fetched, not read from the day\'s copy');

        $this->transport->raw(self::AGENT, 'down', 503);
        $finding = $this->finding('MCP application metadata');
        $this->assertSame('warn', $finding['status']);
        $this->assertStringContainsString('agent.example.test', $finding['detail']);
    }

    public function test_one_application_that_answers_is_enough(): void
    {
        $this->authorize(['client_id' => self::AGENT])->assertRedirect();
        $this->publish(['client_id' => 'https://agent.example.test/two.json'], 'https://agent.example.test/two.json');
        $this->authorize(['client_id' => 'https://agent.example.test/two.json'])->assertRedirect();
        DB::table('oauth_clients')->where('client', self::AGENT)->update(['fetched_at' => now()->subHour()]);
        $this->transport->raw('https://agent.example.test/two.json', 'down', 503);

        $this->assertSame('pass', $this->finding('MCP application metadata')['status'], 'one site that is down is not this server\'s fault');
    }

    /** @return array{status: string, check: string, detail: string, ref: string} */
    private function finding(string $label): array
    {
        $report = new DoctorReport;
        (new McpCheck)->run($report);

        foreach ($report->results() as $result) {
            if ($result['check'] === $label) {
                return $result;
            }
        }

        $this->fail('no finding called '.$label);
    }
}
