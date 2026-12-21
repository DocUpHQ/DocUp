<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Analytics\AnalyticsRecorder;
use App\Analytics\AnalyticsReports;
use App\Analytics\AnalyticsTarget;
use App\Enums\McpPrincipalKind;
use App\Mcp\AgentUsage;
use App\Mcp\AgentUsageReport;
use App\Mcp\McpCall;
use App\Mcp\McpPrincipal;
use App\Mcp\Protocol;
use App\Metrics\MetricStore;
use App\Metrics\SwallowSite;
use App\Models\Project;
use App\Search\Indexer;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;
use Tests\Support\CommitsSearchDocuments;
use Tests\Support\McpReaderTokens;
use Tests\Support\SearchFixture;
use Tests\TestCase;

/**
 * §8.24.14's rollups: right under concurrency, attributed only to projects the
 * reader may read, and never holding what was asked.
 */
final class AgentUsageRollupTest extends TestCase
{
    use CommitsSearchDocuments;
    use McpReaderTokens;

    private const string PAGE = '<html><body><main><h1 id="home">Home</h1><p>Quillword for members.</p></main></body></html>';

    private SearchFixture $fixture;

    private string $credentialId;

    private string $secret;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('artifacts');
        Cache::flush();
        config(['docup.mcp.enabled' => true, 'docup.mcp.anonymous' => false, 'analytics.enabled' => true]);

        $this->fixture = $this->searchFixture('mcpuse');
        $version = $this->fixture->version('v1', 'members');
        $this->fixture->publish($version, ['html/index.html' => self::PAGE]);
        $this->fixture->channels(default: $version, stable: $version, latest: $version);
        DB::table('organisations')->where('id', $this->fixture->organisation->id)->update(['agent_access' => 'opt_out']);
        DB::table('projects')->where('id', $this->fixture->project->id)->update(['analytics_enabled' => true]);
        [$this->credentialId, $this->secret] = $this->readerToken($this->fixture);
        app(Indexer::class)->indexProject(Project::withoutGlobalScopes()->findOrFail($this->fixture->project->id));
    }

    protected function tearDown(): void
    {
        DB::table('reader_credentials')->where('organisation_id', $this->fixture->organisation->id)->delete();
        $this->cleanUpCommittedSearchData();

        parent::tearDown();
    }

    public function test_calls_add_up_by_the_hour_with_their_project_results_and_bytes(): void
    {
        $id = 'docup://'.$this->fixture->organisation->slug.'/'.$this->fixture->project->slug.'/en/v1/index.html';
        $bytes = 0;

        for ($i = 0; $i < 3; $i++) {
            $bytes += strlen((string) $this->mcpTool($this->fixture, $this->secret, 'fetch', ['id' => $id])->assertOk()->getContent());
        }

        $row = DB::table('agent_usage_hourly')->where('organisation_id', $this->fixture->organisation->id)->sole();
        $this->assertSame([3, 3, $bytes, 0], [$row->calls, $row->results, $row->bytes, $row->refusals]);
        $this->assertSame('fetch', $row->tool);
        $this->assertSame($this->fixture->project->id, $row->project_id);
        $this->assertSame(['reader_token', $this->credentialId, null], [$row->principal_kind, $row->principal_id, $row->client]);
        $this->assertSame(now('UTC')->startOfHour()->format('Y-m-d H:i:s'), $row->hour);

        $this->travel(1)->hours();
        $this->mcpTool($this->fixture, $this->secret, 'fetch', ['id' => $id])->assertOk();
        $this->assertSame(2, DB::table('agent_usage_hourly')->where('organisation_id', $this->fixture->organisation->id)->count(), 'the next hour is another row');
    }

    /** 🛑 A refusal names no project, or the usage page would say that one exists. */
    public function test_a_refused_call_is_counted_and_names_no_project(): void
    {
        $this->mcpTool($this->fixture, $this->secret, 'fetch', ['id' => 'docup://'.$this->fixture->organisation->slug.'/'.$this->fixture->project->slug.'/en/v1/nowhere.html']);
        $this->mcpTool($this->fixture, $this->secret, 'delete_everything', []);

        $rows = DB::table('agent_usage_hourly')->where('organisation_id', $this->fixture->organisation->id)->orderBy('tool')->get();
        $this->assertSame(['fetch', 'unknown'], $rows->pluck('tool')->all(), 'a name DocUp does not offer is never stored');
        $this->assertSame([1, 1], $rows->pluck('refusals')->all());
        $this->assertSame([null, null], $rows->pluck('project_id')->all());
    }

    /** 🛑 Several processes at once: each adds, and none overwrites another. */
    public function test_the_rollup_is_right_when_many_calls_arrive_at_once(): void
    {
        $person = random_bytes(16);
        $processes = [];

        for ($i = 0; $i < 4; $i++) {
            $process = new Process([PHP_BINARY, base_path('tests/Support/record-agent-usage.php'), bin2hex($this->fixture->organisation->id), bin2hex($person), '25'], base_path(), [
                'APP_ENV' => 'testing',
                'DB_DATABASE' => (string) config('database.connections.mysql.database'),
                'DB_USERNAME' => (string) config('database.connections.mysql.username'),
                'DB_PASSWORD' => (string) config('database.connections.mysql.password'),
            ], timeout: 60);
            $process->start();
            $processes[] = $process;
        }

        foreach ($processes as $process) {
            $this->assertSame(0, $process->wait(), $process->getErrorOutput().$process->getOutput());
        }

        $sums = DB::table('agent_usage_hourly')->where('principal_id', $person)->selectRaw('SUM(calls) AS calls, SUM(results) AS results, SUM(bytes) AS bytes, COUNT(*) AS counted')->sole();
        $this->assertSame([100, 200, 1000], [(int) $sums->calls, (int) $sums->results, (int) $sums->bytes]);
        $this->assertLessThanOrEqual(2, $sums->counted, 'one row, or two if the hour turned');
    }

    /** §8.24.14: the person and not the grant is the principal. */
    public function test_one_person_with_two_grants_is_one_principal_and_two_applications_are_two_rows(): void
    {
        $person = random_bytes(16);

        foreach ([['a', 'https://one.example.test/c.json'], ['b', 'https://one.example.test/c.json'], ['c', 'https://two.example.test/c.json']] as [$grant, $client]) {
            $call = new McpCall($this->fixture->organisation, new McpPrincipal(McpPrincipalKind::ReaderIdentity, $this->fixture->organisation->id, 'oauth_grant:'.str_repeat($grant, 32), userId: $person, client: $client), Protocol::LATEST);
            app(AgentUsage::class)->record(new Request, $call, 'list_projects', false, 1);
        }

        $rows = DB::table('agent_usage_hourly')->where('principal_id', $person)->orderBy('client')->get();
        $this->assertSame([2, 1], $rows->pluck('calls')->all());
    }

    /** 🛑 §20.3: "No query text", in any column. */
    public function test_the_rollup_never_holds_what_was_asked(): void
    {
        $this->mcpTool($this->fixture, $this->secret, 'search', ['query' => 'quillword'])->assertOk();

        $row = (array) DB::table('agent_usage_hourly')->where('organisation_id', $this->fixture->organisation->id)->sole();
        $this->assertStringNotContainsString('quillword', implode('|', array_map(strval(...), $row)));
        $this->assertSame([], array_values(array_filter(Schema::getColumnListing('agent_usage_hourly'), static fn (string $column): bool => str_contains($column, 'query') || str_contains($column, 'path'))));
    }

    /** §8.24.14: an agent's search feeds §8.17.5 apart from readers', and only while analytics are on. */
    public function test_an_agents_search_is_recorded_under_its_own_source_only_while_analytics_are_on(): void
    {
        $this->mcpTool($this->fixture, $this->secret, 'search', ['query' => 'quillword'])->assertOk();
        $this->mcpTool($this->fixture, $this->secret, 'search', ['query' => 'nosuchwordhere'])->assertOk();

        $rows = DB::table('search_queries')->where('project_id', $this->fixture->project->id)->orderByDesc('results_found')->get();
        $this->assertSame(['quillword', 'nosuchwordhere'], $rows->pluck('query')->all());
        $this->assertSame(['agent', 'agent'], $rows->pluck('source')->all());
        $this->assertSame([0, 1], $rows->pluck('zero_result_searches')->all(), 'what was missed is counted');
        $this->assertStringNotContainsString($this->credentialId, implode('', $rows->pluck('visitor_hash')->all()), '🛑 no principal is stored');

        DB::table('search_queries')->where('project_id', $this->fixture->project->id)->delete();
        DB::table('projects')->where('id', $this->fixture->project->id)->update(['analytics_enabled' => false]);
        Cache::flush();
        $this->mcpTool($this->fixture, $this->secret, 'search', ['query' => 'quillword'])->assertOk();
        config(['analytics.enabled' => false]);
        DB::table('projects')->where('id', $this->fixture->project->id)->update(['analytics_enabled' => true]);
        Cache::flush();
        $this->mcpTool($this->fixture, $this->secret, 'search', ['query' => 'quillword'])->assertOk();
        $this->assertSame(0, DB::table('search_queries')->where('project_id', $this->fixture->project->id)->count());
    }

    /** 🛑 k-anonymity counts people: one person with many grants, or many anonymous agents, is one. */
    public function test_a_query_is_shown_only_once_enough_different_people_asked_it(): void
    {
        $recorder = app(AnalyticsRecorder::class);
        $reports = app(AnalyticsReports::class);
        $target = new AnalyticsTarget($this->fixture->project->id, true, true);
        $today = CarbonImmutable::now('UTC')->startOfDay();
        $shown = fn (string $source): array => $reports->topQueries($this->fixture->project->id, $today, $today, $source);

        for ($i = 0; $i < 10; $i++) {
            $request = Request::create('/', server: ['REMOTE_ADDR' => '198.51.'.$i.'.7']);
            $recorder->agentSearch($request, $target, 'user:'.str_repeat('a', 32), 'rotate keys', 0);
            $recorder->agentSearch($request, $target, McpPrincipal::anonymous($this->fixture->organisation->id)->key(), 'rotate keys', 0);
        }

        $this->assertSame([], $shown(AnalyticsReports::AGENTS), 'twenty searches from ten addresses, by two principals');
        $this->assertSame(1, $reports->suppressedQueryCount($this->fixture->project->id, $today, $today, AnalyticsReports::AGENTS));

        for ($i = 0; $i < 3; $i++) {
            $recorder->agentSearch(new Request, $target, 'user:'.bin2hex(random_bytes(16)), 'rotate keys', 0);
        }

        $this->assertSame([['query' => 'rotate keys', 'searches' => 23, 'peak_daily_visitors' => 5, 'zero_result_searches' => 23]], $shown(AnalyticsReports::AGENTS));
        $this->assertSame([], $shown(AnalyticsReports::READERS), 'and a reader\'s list is not changed by it');
    }

    /** A failure to count never costs the agent its answer. */
    public function test_a_rollup_that_cannot_be_written_does_not_fail_the_call(): void
    {
        $before = app(MetricStore::class)->swallowed(SwallowSite::AgentUsage) ?? 0;
        $call = new McpCall($this->fixture->organisation, new McpPrincipal(McpPrincipalKind::ReaderIdentity, $this->fixture->organisation->id, 'oauth_grant:00', userId: 'not sixteen bytes long'), Protocol::LATEST);

        app(AgentUsage::class)->record(new Request, $call, 'fetch', false, 1);

        $this->assertSame($before + 1, app(MetricStore::class)->swallowed(SwallowSite::AgentUsage));
    }

    public function test_the_report_names_what_it_can(): void
    {
        $this->mcpTool($this->fixture, $this->secret, 'list_projects', [])->assertOk();
        $this->mcpTool($this->fixture, $this->secret, 'list_versions', ['project' => $this->fixture->project->slug])->assertOk();

        $report = app(AgentUsageReport::class)->forOrganisation($this->fixture->organisation, 28);
        $this->assertSame(28, $report['window']['days']);
        $this->assertSame(2, $report['totals']['calls']);
        $this->assertSame([['reader' => 'agent', 'kind' => 'reader_token']], array_map(static fn (array $row): array => ['reader' => $row['reader'], 'kind' => $row['kind']], $report['readers']));
        $this->assertSame([['client' => null, 'via' => 'reader_token']], array_map(static fn (array $row): array => ['client' => $row['client'], 'via' => $row['via']], $report['clients']));
        $this->assertEqualsCanonicalizing([null, $this->fixture->project->slug], array_column($report['projects'], 'slug'));
        $this->assertSame(120, $report['limits']['per_principal']);
        $this->assertSame(7, app(AgentUsageReport::class)->forOrganisation($this->fixture->organisation, 3650)['window']['days'], 'an unknown window is the shortest');
    }
}
