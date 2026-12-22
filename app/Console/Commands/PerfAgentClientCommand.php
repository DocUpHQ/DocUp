<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Commands;

use App\Console\Perf\AgentLoad;
use App\Mcp\McpTools;
use App\Mcp\Protocol;
use App\Mcp\ToolDefinitions;
use Illuminate\Console\Command;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;

/**
 * One of §9.2's fifty concurrent agents, started by {@see AgentLoad}.
 *
 * Reads its access token, then one tool call per line, and answers each with
 * the seconds it took, with {@see AgentLoad::BUSY} when search was busy, or
 * with what was wrong with the answer.
 *
 * 🛑 **A new application for every call**, because that is how DocUp serves:
 * the image runs PHP a request at a time, so nothing resolved for one call is
 * there for the next. Reusing one would let a value remembered in memory pass
 * for a fast query. Starting the application is not timed, as in every other
 * §9.2 figure; the database connection the call opens is.
 */
final class PerfAgentClientCommand extends Command
{
    /** @var string */
    protected $signature = 'docup:perf:agent-client {organisation : The organisation\'s slug}';

    /** @var string */
    protected $description = 'One simulated agent, for docup:perf:measure';

    /** @var bool */
    protected $hidden = true;

    /** Answer each call on standard input until it closes. */
    public function handle(): int
    {
        $token = trim((string) fgets(STDIN));
        $url = AgentLoad::resource((string) $this->argument('organisation'));

        while (($line = fgets(STDIN)) !== false) {
            /** @var array{tool: string, arguments: array<string, string>} $call */
            $call = json_decode($line, true, 8, JSON_THROW_ON_ERROR);
            fwrite(STDOUT, self::timed($url, $token, $call['tool'], $call['arguments'])."\n");
        }

        return self::SUCCESS;
    }

    /** @param  array<string, string>  $arguments */
    private static function timed(string $url, string $token, string $tool, array $arguments): string
    {
        /** @var Application $app */
        $app = require base_path('bootstrap/app.php');
        $kernel = $app->make(Kernel::class);
        $kernel->bootstrap();
        // The seed is measured with agents on, whatever this installation has set.
        config(['docup.mcp.enabled' => true]);

        $request = Request::create($url, 'POST', server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json, text/event-stream',
            'HTTP_AUTHORIZATION' => 'Bearer '.$token,
            'HTTP_MCP_PROTOCOL_VERSION' => Protocol::LATEST,
            'HTTP_MCP_METHOD' => 'tools/call',
            'HTTP_MCP_NAME' => $tool,
        ], content: json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => [
            'name' => $tool,
            'arguments' => $arguments,
            '_meta' => [Protocol::META_PROTOCOL_VERSION => Protocol::LATEST],
        ]], JSON_THROW_ON_ERROR));

        $began = hrtime(true);
        $response = $kernel->handle($request);
        $elapsed = (hrtime(true) - $began) / 1e9;
        $kernel->terminate($request, $response);
        $app->make('db')->disconnect();
        $app->flush();

        // The body of a 500 says only "Server Error" outside debug mode, and this client's log goes nowhere.
        $threw = $response->exception;
        $problem = self::problem($tool, $response->getStatusCode(), (string) $response->getContent());

        return $problem === null
            ? sprintf('%.9F', $elapsed)
            : $problem.($threw === null ? '' : ' ['.$threw::class.': '.substr(str_replace("\n", ' ', $threw->getMessage()), 0, 500).']');
    }

    /**
     * What is wrong with an answer, {@see AgentLoad::BUSY} when search had no
     * free place, or null when it is the one asked for.
     *
     * 🛑 Busy is told apart from every other notice. It is DocUp working as
     * designed under load, so the load asks again; any other notice means the
     * search did not run, and voids the figure.
     */
    public static function problem(string $tool, int $status, string $body): ?string
    {
        $answer = json_decode($body, true);
        $found = is_array($answer) ? ($answer['result']['structuredContent'] ?? null) : null;

        if ($status !== 200 || ! is_array($found)) {
            return "{$tool} answered {$status}: ".substr(str_replace("\n", ' ', $body), 0, 300);
        }

        return match (true) {
            ($found['notice'] ?? null) === McpTools::BUSY => AgentLoad::BUSY,
            isset($found['notice']) => "{$tool} did not run: ".$found['notice'],
            $tool === 'search' && ($found['results'] ?? []) === [] => 'search found nothing, so it timed an empty query',
            $tool === 'fetch' && strlen((string) ($found['markdown'] ?? '')) !== ToolDefinitions::FETCH_BYTES => 'fetch did not return a full 32 KiB',
            default => null,
        };
    }
}
