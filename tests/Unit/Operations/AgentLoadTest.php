<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Unit\Operations;

use App\Console\Perf\AgentLoad;
use App\Search\SearchPlaces;
use PHPUnit\Framework\TestCase;

/**
 * 🛑 How §9.2's agent load counts a search that was told to wait (RM-417).
 *
 * The clients here are small scripts that answer as `docup:perf:agent-client`
 * does, so what is tested is the loop that sends the calls and keeps the time.
 */
final class AgentLoadTest extends TestCase
{
    /** Busy the first time it is asked anything, then an answer in 0.25 s. */
    private const string BUSY_ONCE = '$n = 0; while (($l = fgets(STDIN)) !== false) { fwrite(STDOUT, ($n++ === 0 ? "busy" : "0.250000000")."\n"); }';

    /** Says which call it was given, and gives no time. */
    private const string WRONG = 'fgets(STDIN); fwrite(STDOUT, "search found nothing\n"); fgets(STDIN);';

    /** @var list<array{process: resource, in: resource, out: resource}> */
    private array $clients = [];

    protected function tearDown(): void
    {
        foreach ($this->clients as $client) {
            fclose($client['in']);
            fclose($client['out']);
            proc_close($client['process']);
        }

        parent::tearDown();
    }

    public function test_an_agent_told_busy_asks_again_and_its_wait_is_in_its_time(): void
    {
        $began = microtime(true);
        $results = AgentLoad::drive($this->clients(self::BUSY_ONCE, 1), [self::call('a'), self::call('b')], 0.0);
        $took = microtime(true) - $began;

        $this->assertSame(1, $results['a']['busy']);
        $this->assertCount(1, $results['a']['seconds'], 'one call is one sample, however often it was asked');
        $this->assertGreaterThanOrEqual(SearchPlaces::RETRY_AFTER_SECONDS + 0.25, $results['a']['seconds'][0]);
        $this->assertLessThan($took + 0.25, $results['a']['seconds'][0]);

        // The next call was never refused, so its time is the client's own and nothing else.
        $this->assertSame(['seconds' => [0.25], 'busy' => 0], $results['b']);
    }

    /** At no pace every client is asked once, which is what the warm-up needs. */
    public function test_every_client_is_asked_when_all_ask_at_once(): void
    {
        $results = AgentLoad::drive($this->clients(self::BUSY_ONCE, 3), array_fill(0, 3, self::call('warm')), 0.0);

        $this->assertSame(3, $results['warm']['busy'], 'each script is busy only the first time, so all three were asked');
        $this->assertCount(3, $results['warm']['seconds']);
    }

    public function test_any_other_answer_voids_the_run(): void
    {
        $this->expectExceptionObject(new \RuntimeException('search found nothing'));

        AgentLoad::drive($this->clients(self::WRONG, 1), [self::call('a')], 0.0);
    }

    /** @return array{label: string, tool: string, arguments: array<string, string>} */
    private static function call(string $label): array
    {
        return ['label' => $label, 'tool' => 'search', 'arguments' => ['query' => 'word']];
    }

    /** @return list<array{process: resource, in: resource, out: resource}> */
    private function clients(string $script, int $count): array
    {
        for ($i = 0; $i < $count; $i++) {
            $process = proc_open([PHP_BINARY, '-r', $script], [0 => ['pipe', 'r'], 1 => ['pipe', 'w']], $pipes);
            $this->assertIsResource($process);
            $this->clients[] = ['process' => $process, 'in' => $pipes[0], 'out' => $pipes[1]];
        }

        return $this->clients;
    }
}
