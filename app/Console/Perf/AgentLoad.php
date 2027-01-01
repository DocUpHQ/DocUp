<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Perf;

use App\Auth\Providers\Bindings;
use App\Models\Organisation;
use App\OAuth\ClientDirectory;
use App\OAuth\Grants;
use App\OAuth\RedeemedCode;
use App\Search\SearchPlaces;
use App\Support\Uuid;
use Illuminate\Support\Facades\DB;

/**
 * §9.2's fifty concurrent agents, for {@see PerfMeasureCommand}.
 *
 * Each client is a process of its own with a connection of its own, opened by
 * the real `Grants`, so nothing is shared between them that two people's
 * agents would not share. Each call goes through the HTTP kernel: routing,
 * the token check, the limiter, the tool, the usage counters and the JSON.
 *
 * 🛑 **The pace is part of the budget** (§9.2, as amended for RM-365, the
 * maintainer's decision): one call each every ten seconds on average, at
 * random around that, which is 300 a minute. An assistant answers its reader
 * between searches. It is not the hardest load DocUp admits: the limiter
 * lets one application make 1,200 a minute (`LimiterName::McpClient`), and
 * at 1,000 four virtual processors are full and searches queue for seconds.
 * Changing the figure changes what the budget says, so it is not an option.
 *
 * 🛑 Every answer is checked, and one wrong answer voids the row: a refusal
 * and an empty result are both fast. The one exception is an agent told that
 * search is busy, which asks again, and whose wait is in its time
 * ({@see self::drive()}).
 *
 * @phpstan-type Call array{label: string, tool: string, arguments: array<string, string>}
 */
final readonly class AgentLoad
{
    /** §9.2: "50 concurrent clients". */
    public const int CLIENTS = 50;

    /** Seconds between one client's calls, on average. */
    public const float PACE = 10.0;

    /** What a client answers when search had no free place (`SearchState::Busy`). */
    public const string BUSY = 'busy';

    /** How long one answer may take before the run is abandoned. */
    private const int GIVE_UP_SECONDS = 60;

    /** @param  Grants  $grants  opens the clients' connections, and is what the token check times */
    public function __construct(
        private Grants $grants,
        private ClientDirectory $directory,
        private Bindings $bindings,
    ) {}

    /**
     * Time the token check, among every live connection there is.
     *
     * @param  list<string>  $tokens  access tokens of `$organisation`
     * @return array{0: list<float>, 1: list<float>} the samples, and each token's first use, which also records it as used
     */
    public function tokenChecks(Organisation $organisation, array $tokens, int $iterations): array
    {
        $resource = self::resource((string) $organisation->slug);
        $check = function (string $token) use ($organisation, $resource): float {
            $began = hrtime(true);
            $access = $this->grants->access($token, $organisation, $resource, $this->directory, $this->bindings);
            $elapsed = (hrtime(true) - $began) / 1e9;

            return $access === null ? throw new \RuntimeException('a live token was refused') : $elapsed;
        };

        $first = array_map($check, $tokens);
        $samples = [];

        for ($i = 0; $i < $iterations; $i++) {
            $samples[] = $check($tokens[random_int(0, count($tokens) - 1)]);
        }

        return [$samples, $first];
    }

    /**
     * Open one connection per client, each its own person's.
     *
     * @return list<string> the access tokens
     */
    public function open(Organisation $organisation, int $clients = self::CLIENTS): array
    {
        $tokens = [];

        for ($i = 0; $i < $clients; $i++) {
            $user = Uuid::v7();
            DB::table('users')->insert([
                'id' => $user, 'name' => 'Perf Agent Reader', 'email' => 'perfagent-'.bin2hex(random_bytes(16)).'@example.invalid',
                'password' => '!', 'created_at' => now(), 'updated_at' => now(),
            ]);
            $tokens[] = $this->grants->grantFromCode(new RedeemedCode(
                id: Uuid::v7(),
                organisationId: $organisation->id,
                clientId: AgentScale::CLIENT,
                resource: self::resource((string) $organisation->slug),
                bindingId: null,
                subjectHash: null,
                readerIdentityId: null,
                userId: $user,
                sessionSeconds: null,
            ), $organisation)->accessToken;
        }

        return $tokens;
    }

    /**
     * Run every call, spread over the clients at {@see self::PACE}.
     *
     * The clients block on their input and this process decides when each
     * goes, so nothing sleeps and a late start here is never in a sample.
     *
     * @param  list<string>  $tokens  one per client
     * @param  Call  $warmUp  what every client asks once first, all together: never an expensive call
     * @param  list<Call>  $calls
     * @return array<string, array{seconds: list<float>, busy: int}> by the calls' labels, as {@see self::drive()} gives them
     *
     * @throws \RuntimeException when a client refuses, fails, or answers wrongly
     */
    public function run(Organisation $organisation, array $tokens, array $warmUp, array $calls): array
    {
        $clients = [];

        foreach ($tokens as $token) {
            $clients[] = self::start((string) $organisation->slug, $token);
        }

        try {
            // Each makes one call first, untimed: a serving process has its classes loaded.
            // All at once is more searches than there are places, so some ask again.
            self::drive($clients, array_fill(0, count($clients), $warmUp), 0.0);

            return self::drive($clients, $calls, self::PACE);
        } finally {
            foreach ($clients as $client) {
                fclose($client['in']);
                fclose($client['out']);
                proc_close($client['process']);
            }
        }
    }

    /** The endpoint's address, which is also what a token is bound to (§8.24.8). */
    public static function resource(string $slug): string
    {
        $host = config('docup.origins.app');

        return 'https://'.(is_string($host) ? $host : 'localhost').'/mcp/'.$slug;
    }

    /**
     * Give the calls to the clients as each falls due, and collect the answers.
     *
     * 🛑 A client told that search is busy asks the same thing again after
     * {@see SearchPlaces::RETRY_AFTER_SECONDS}, and its sample is the whole
     * time from first asking, the wait included (RM-417). That is how long
     * the person waited. Leaving a busy answer out would make the budget
     * easier to meet the busier the server was, and timing the refusal alone
     * would count the fastest answer DocUp gives as a search.
     *
     * Public for its test, which drives it with clients of its own.
     *
     * @param  list<array{in: resource, out: resource, ...}>  $clients
     * @param  list<Call>  $calls
     * @param  float  $pace  seconds between one client's calls, on average; 0 has every client ask at once
     * @return array<string, array{seconds: list<float>, busy: int}> by the calls' labels: the samples, and how many busy answers they include
     *
     * @throws \RuntimeException when a client refuses, fails, answers wrongly, or is still told busy after {@see self::GIVE_UP_SECONDS}
     */
    public static function drive(array $clients, array $calls, float $pace): array
    {
        $now = microtime(true);
        // Each client's first call at a random point within one pace, so they do not all start at once.
        $due = [];

        foreach (array_keys($clients) as $client) {
            $due[$client] = $now + $pace * random_int(0, 1_000) / 1_000;
        }
        /** @var array<int, array{call: Call, began: float, sent: float, next: float}> $asked what each client is on, until it has a real answer */
        $asked = [];
        /** @var array<int, true> $waiting the clients whose answer has not come yet */
        $waiting = [];
        $results = [];

        while ($calls !== [] || $asked !== []) {
            $now = microtime(true);

            foreach ($due as $i => $at) {
                if (isset($waiting[$i]) || $at > $now) {
                    continue;
                }

                if (! isset($asked[$i])) {
                    if ($calls === []) {
                        continue;
                    }

                    $asked[$i] = ['call' => array_shift($calls), 'began' => $now, 'sent' => $now, 'next' => $now + $pace * random_int(500, 1_500) / 1_000];
                }

                $asked[$i]['sent'] = $now;
                $waiting[$i] = true;
                fwrite($clients[$i]['in'], json_encode($asked[$i]['call'], JSON_THROW_ON_ERROR)."\n");
            }

            // With no calls left, only a client that must ask again has anything to do.
            $idle = array_diff_key($calls === [] ? array_intersect_key($due, $asked) : $due, $waiting);
            $wait = $idle === [] ? (float) self::GIVE_UP_SECONDS : max(0.0, min($idle) - microtime(true));
            $ready = array_map(static fn (int $i) => $clients[$i]['out'], array_combine(array_keys($waiting), array_keys($waiting)));

            if ($ready === []) {
                // Nobody is answering, so the wait is on the first client's output, which stays silent.
                $ready = [0 => $clients[0]['out']];
            }

            $write = $except = null;
            $changed = stream_select($ready, $write, $except, (int) $wait, (int) (($wait - (int) $wait) * 1e6));

            if ($changed === 0 && $wait >= self::GIVE_UP_SECONDS) {
                throw new \RuntimeException('a client did not answer in '.self::GIVE_UP_SECONDS.' s');
            }

            foreach (array_keys($changed > 0 ? $ready : []) as $i) {
                if (! isset($asked[$i])) {
                    throw new \RuntimeException('a client answered without being asked');
                }

                $elapsed = self::answer($clients[$i]);
                unset($waiting[$i]);
                ['call' => $call, 'began' => $began, 'sent' => $sent, 'next' => $next] = $asked[$i];
                $results[$call['label']] ??= ['seconds' => [], 'busy' => 0];

                if ($elapsed !== null) {
                    $results[$call['label']]['seconds'][] = $sent - $began + $elapsed;
                    $due[$i] = $next;
                    unset($asked[$i]);

                    continue;
                }

                $results[$call['label']]['busy']++;
                $due[$i] = microtime(true) + SearchPlaces::RETRY_AFTER_SECONDS;

                if ($due[$i] - $began > self::GIVE_UP_SECONDS) {
                    throw new \RuntimeException('search was still busy after '.self::GIVE_UP_SECONDS.' s');
                }
            }
        }

        return $results;
    }

    /**
     * @param  array{in: resource, out: resource, ...}  $client
     * @return float|null the seconds the answer took, or null when search was busy
     *
     * @throws \RuntimeException with what the client said went wrong
     */
    private static function answer(array $client): ?float
    {
        $line = trim((string) fgets($client['out']));

        return match (true) {
            is_numeric($line) => (float) $line,
            $line === self::BUSY => null,
            default => throw new \RuntimeException($line === '' ? 'a client stopped' : $line),
        };
    }

    /** @return array{process: resource, in: resource, out: resource} */
    private static function start(string $slug, string $token): array
    {
        // An argv list, so no shell. Its token goes in on its input, not where `ps` shows it.
        $process = proc_open(
            [PHP_BINARY, '-d', 'opcache.enable_cli=1', base_path('artisan'), 'docup:perf:agent-client', $slug],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
        );

        if (! is_resource($process)) {
            throw new \RuntimeException('could not start a client');
        }

        fwrite($pipes[0], $token."\n");

        return ['process' => $process, 'in' => $pipes[0], 'out' => $pipes[1]];
    }
}
