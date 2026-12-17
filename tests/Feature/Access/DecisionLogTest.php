<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Access;

use App\Access\AccessDecision;
use App\Access\AccessLeaf;
use App\Access\AccessReason;
use App\Access\AccessSurface;
use App\Access\DecisionLog;
use App\Access\PolicyRule;
use App\Access\Requirement;
use App\Analytics\DailySalt;
use App\Auth\AccessLevel;
use App\Logging\RequestId;
use App\Metrics\SwallowedErrors;
use App\Metrics\SwallowSite;
use App\Support\Uuid;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * 🛑 §8.22.2: "Every **deny** and **challenge** MUST be written in full with
 * a stable reason code, rule id, policy generation and binding id" — and
 * §8.22.1's keyed address and user-agent family, and §8.22.3's identifier,
 * on the same row (D2-08).
 *
 * Driven through `DecisionLog::record()` with the arguments the gate passes,
 * so each field is proved where it is written. `ReaderAuthorisationTest`
 * proves the same row is reached through the real serving path.
 */
final class DecisionLogTest extends TestCase
{
    use DatabaseTransactions;

    private const string FIREFOX = 'Mozilla/5.0 (X11; Linux x86_64; rv:121.0) Gecko/20100101 Firefox/121.0';

    /** Raw bytes. The log has no foreign keys, so nothing else need exist. */
    private string $projectId;

    /** UUID text, as a reader's context carries it. */
    private string $binding;

    /** UUID text, as a policy rule carries it. */
    private string $ruleId;

    protected function setUp(): void
    {
        parent::setUp();

        /*
         * The salt memo outlives the rolled-back row; without this a test
         * would key with a salt stored nowhere. See `DailySalt::flushMemo()`.
         */
        DailySalt::flushMemo();

        $this->projectId = Uuid::v7();
        $this->binding = Uuid::toText(Uuid::v7());
        $this->ruleId = Uuid::toText(Uuid::v7());
    }

    protected function tearDown(): void
    {
        DailySalt::flushMemo();

        parent::tearDown();
    }

    /**
     * 🛑 The exit criterion: "Every reader denial writes §8.22.2's fields."
     *
     * A reader signed in through the binding the rule names, refused because
     * the rule also asks for a network they are not on — the refusal an
     * investigator is most often asked about.
     */
    public function test_a_denial_writes_every_field_section_8_22_2_names(): void
    {
        $this->asRequestFrom('198.51.100.23', self::FIREFOX);

        $this->record($this->denial(), policyGeneration: 9, readerBindings: [$this->binding]);

        $row = $this->onlyRow();

        $this->assertSame('deny', $row->outcome);
        $this->assertSame(AccessReason::RequirementUnsatisfied->value, $row->reason_code);
        $this->assertSame(Uuid::toBytes($this->ruleId), $row->rule_id);
        $this->assertSame(9, (int) $row->policy_generation, '§8.22.2: the policy generation');
        $this->assertSame(Uuid::toBytes($this->binding), $row->binding_id, '§8.22.2: the binding id');

        $this->assertSame(
            $this->keyed('198.51.100.23'),
            $row->ip_hash,
            '🛑 §8.22.1: ip_hash = HMAC(daily_salt, ip)',
        );
        $this->assertSame('firefox', $row->user_agent_family, '§8.22.1: the family, never the header');
        $this->assertSame(
            app(RequestId::class)->value(),
            $row->request_id,
            '§8.22.3: the identifier the response carries finds this row',
        );
    }

    /**
     * A challenge is written as a denial is. An anonymous reader came through
     * no binding, and a request that sent no `User-Agent` is recorded as one
     * that sent none, which is not the same as one nothing was recorded for.
     */
    public function test_a_challenge_is_written_in_full_like_a_denial(): void
    {
        $this->asRequestFrom('2001:db8::7', null);

        $this->record(new AccessDecision(
            allowed: false,
            reason: AccessReason::AuthenticationRequired,
            status: 401,
            required: AccessLevel::Authenticated,
            established: AccessLevel::Public,
            challenge: true,
        ), policyGeneration: 3);

        $row = $this->onlyRow();

        $this->assertSame('challenge', $row->outcome);
        $this->assertSame(3, (int) $row->policy_generation);
        $this->assertNull($row->binding_id);
        $this->assertSame(32, strlen((string) $row->ip_hash));
        $this->assertSame('none', $row->user_agent_family);
        $this->assertSame(app(RequestId::class)->value(), $row->request_id);
    }

    /**
     * 🛑 An aggregated allow carries none of one request's facts.
     *
     * Its row stands for every request in the bucket, so an address or an
     * identifier on it would describe one reader and file it under all of
     * them. The policy fields stay: they describe the decision, which is the
     * bucket's.
     */
    public function test_an_aggregated_allow_carries_no_fact_about_one_request(): void
    {
        $this->asRequestFrom('198.51.100.23', self::FIREFOX);

        $now = time();
        $allow = new AccessDecision(
            allowed: true,
            reason: AccessReason::Allowed,
            status: 200,
            required: AccessLevel::Authenticated,
            established: AccessLevel::Authenticated,
            rule: $this->rule(),
            satisfiedBy: AccessLeaf::Binding,
        );

        $this->record($allow, policyGeneration: 9, readerBindings: [$this->binding], now: $now);
        $this->record($allow, policyGeneration: 9, readerBindings: [$this->binding], now: $now);

        $row = $this->onlyRow();

        $this->assertSame('allow', $row->outcome);
        $this->assertSame(2, (int) $row->occurrences, '§8.22.2: written once, then counter-incremented');
        $this->assertNull($row->ip_hash);
        $this->assertNull($row->user_agent_family);
        $this->assertNull($row->request_id);
        $this->assertSame(Uuid::toBytes($this->binding), $row->binding_id, 'the binding that admitted the reader');
        $this->assertSame(9, (int) $row->policy_generation);
    }

    /**
     * 🛑 RM-213 (§8.12.20, §20.3): a read admitted by break-glass names the
     * window that admitted it, on a row of its own.
     *
     * Three activations an hour are permitted, so "an override was used" and
     * "this one" are different answers, and only the second joins a read to
     * the grant's holder and stated reason. Not aggregated: a bucket keeps
     * its first decision's facts, so an override folded into an ordinary
     * hour would lose its window. And a reader who held a window but was
     * refused was not admitted by it, so that row names none.
     */
    public function test_an_override_names_the_window_that_admitted_it(): void
    {
        $this->asRequestFrom('198.51.100.40', self::FIREFOX);

        $grant = Uuid::v7();
        $now = time();
        $override = new AccessDecision(
            allowed: true,
            reason: AccessReason::BreakGlass,
            status: 200,
            required: AccessLevel::Restricted,
            established: AccessLevel::Restricted,
        );

        $this->record($override, now: $now, breakGlassGrantId: $grant);
        $this->record($override, now: $now, breakGlassGrantId: $grant);
        $this->record($this->denial(), now: $now, breakGlassGrantId: $grant);

        // UUIDv7 ids, so ordering by id is ordering by insertion.
        $rows = DB::table('access_decisions')->where('project_id', $this->projectId)->orderBy('id')->get()->all();

        $this->assertCount(3, $rows, '🛑 an override was aggregated into a bucket that keeps another decision\'s facts');

        [$first, $second, $refusal] = $rows;

        foreach ([$first, $second] as $row) {
            $this->assertSame('allow', $row->outcome);
            $this->assertSame('break_glass', $row->reason_code);
            $this->assertSame($grant, $row->break_glass_grant_id, '🛑 §8.12.20: the read does not name the window that admitted it');
            $this->assertNotNull($row->request_id, 'a row of its own carries its own request');
        }

        $this->assertSame('deny', $refusal->outcome);
        $this->assertNull($refusal->break_glass_grant_id, 'a refused reader was not admitted by the window they held');
    }

    /**
     * 🛑 Within a day one source hashes alike, so its refusals can be counted;
     * the address itself is never stored; and once the day's salt is
     * destroyed, the same address no longer matches anything written under
     * it.
     */
    public function test_a_source_is_countable_for_a_day_and_never_stored(): void
    {
        $this->asRequestFrom('203.0.113.9', self::FIREFOX);
        $this->record($this->denial());

        // The same client through a dual-stack edge.
        $this->asRequestFrom('::ffff:203.0.113.9', self::FIREFOX);
        $this->record($this->denial());

        $this->asRequestFrom('203.0.113.10', self::FIREFOX);
        $this->record($this->denial());

        $source = $this->keyed('203.0.113.9');
        $neighbour = $this->keyed('203.0.113.10');

        $this->assertNotSame($source, $neighbour);
        $this->assertEqualsCanonicalizing(
            [$source, $source, $neighbour],
            $this->hashes(),
            'one source is one hash, however its address is spelled',
        );

        foreach ($this->hashes() as $hash) {
            $this->assertStringNotContainsString('203.0.113.', $hash, '🛑 §8.22.2: a raw address reached the decision log');
            $this->assertStringNotContainsString((string) inet_pton('203.0.113.9'), $hash);
        }

        /*
         * The nightly rotation, brought forward: destroy today's salt and the
         * same address keys to something else, so the rows already written
         * can no longer be matched to it.
         */
        app(DailySalt::class)->rotate(CarbonImmutable::now('UTC')->addDay());

        $this->asRequestFrom('203.0.113.9', self::FIREFOX);
        $this->record($this->denial());

        $rekeyed = $this->keyed('203.0.113.9');

        $this->assertNotSame($source, $rekeyed, '🛑 §8.17.3: a destroyed salt cannot re-link');
        $this->assertEqualsCanonicalizing([$source, $source, $neighbour, $rekeyed], $this->hashes());
    }

    /**
     * 🛑 One write for all of them, and the log says exactly what it would
     * have said with a write each (§8.22.2, RM-302).
     */
    public function test_decisions_made_together_are_one_write_and_every_one_is_recorded(): void
    {
        $now = (int) strtotime('2026-12-17 10:15:00 UTC');
        $this->record($this->allowance(), now: $now);

        $writes = $this->writesDuring(function () use ($now): void {
            $answer = DecisionLog::together(function () use ($now): string {
                $this->record($this->allowance(), policyGeneration: 7, now: $now + 1);
                $this->record($this->denial(), now: $now + 2);
                // Joins the call it is inside, and is not written early.
                DecisionLog::together(fn () => $this->record($this->allowance(), now: $now + 3));
                $this->record($this->allowance(), now: $now + 3600);
                $this->record($this->denial(), now: $now + 4);

                return 'the work\'s own answer';
            });

            $this->assertSame('the work\'s own answer', $answer);
        });

        $this->assertSame(1, $writes, '🛑 each write waits for the disk');

        $rows = DB::table('access_decisions')->where('project_id', $this->projectId)->orderBy('decided_at')->get();

        $this->assertSame(
            [['deny', 1], ['allow', 3], ['deny', 1], ['allow', 1]],
            $rows->map(static fn (object $row): array => [$row->outcome, (int) $row->occurrences])->all(),
            'a refusal keeps a row of its own, and each hour counts every allow',
        );
        $this->assertNull($rows[1]->policy_generation, 'the hour keeps its first decision\'s facts');
        $this->assertStringStartsWith('2026-12-17 10:15:03', (string) $rows[1]->decided_at, 'and the time of its last');

        $this->assertSame(1, $this->writesDuring(fn () => $this->record($this->denial())), 'and the next one alone is written at once');
    }

    /** 🛑 A request that fails after a refusal has still refused somebody. */
    public function test_decisions_made_together_are_recorded_when_the_work_fails(): void
    {
        try {
            DecisionLog::together(function (): never {
                $this->record($this->denial());

                throw new \LogicException('the search broke');
            });
        } catch (\LogicException $broken) {
            $this->assertSame('the search broke', $broken->getMessage());
        }

        $this->assertSame('deny', $this->onlyRow()->outcome);
        $this->assertSame(0, $this->writesDuring(static fn () => DecisionLog::together(static fn (): null => null)), 'and nothing was left held');
    }

    /** One row the database refuses loses itself, is counted, and takes no other with it. */
    public function test_one_unwritable_decision_does_not_lose_the_others(): void
    {
        $before = SwallowedErrors::count(SwallowSite::AccessDecisionLog);

        DecisionLog::together(function (): void {
            $this->record($this->allowance());
            // Longer than its column.
            $this->record($this->denial(), breakGlassGrantId: null, projectId: str_repeat('x', 40));
            $this->record($this->denial());
        });

        $this->assertEqualsCanonicalizing(
            ['allow', 'deny'],
            DB::table('access_decisions')->where('project_id', $this->projectId)->pluck('outcome')->all(),
        );
        $this->assertSame($before + 1, SwallowedErrors::count(SwallowSite::AccessDecisionLog));
    }

    /**
     * 🛑 Two requests that update the same rows in different orders can each
     * wait for the other. Written in key order, they cannot.
     */
    public function test_rows_written_together_are_in_one_order_whatever_order_they_were_decided_in(): void
    {
        $now = (int) strtotime('2026-12-17 10:15:00 UTC');
        $inserts = $this->insertsDuring(function () use ($now): void {
            DecisionLog::together(function () use ($now): void {
                foreach ([5, 2, 9, 0, 7, 1] as $hour) {
                    $this->record($this->allowance(), now: $now + $hour * 3600);
                }
            });
        });

        $this->assertCount(1, $inserts);
        $columns = explode('`, `', (string) preg_replace('/^.*?\(`(.*?)`\).*$/s', '$1', $inserts[0]['query']));
        $position = array_search('aggregate_key', $columns, true);
        $this->assertIsInt($position);

        $keys = [];

        foreach (array_chunk($inserts[0]['bindings'], count($columns)) as $row) {
            $key = $row[$position];
            $this->assertIsString($key);
            $keys[] = bin2hex($key);
        }

        $sorted = $keys;
        sort($sorted);

        $this->assertCount(6, $keys);
        $this->assertSame($sorted, $keys);
    }

    /**
     * 🛑 The written columns are a fixed list, so that no name in the statement
     * comes from a row (CWE-89). A column of the table that the list leaves
     * out would be evidence nobody records and nobody misses.
     */
    public function test_every_column_of_the_table_is_written(): void
    {
        $written = (new \ReflectionClass(DecisionLog::class))->getConstant('COLUMNS');
        $this->assertIsArray($written);

        // `id_text` is the database's own rendering of `id`.
        $stored = array_filter(Schema::getColumns('access_decisions'), static fn (array $column): bool => $column['generation'] === null);

        $this->assertEqualsCanonicalizing(array_column($stored, 'name'), $written);
    }

    /** How many statements wrote to the log while this ran. */
    private function writesDuring(\Closure $work): int
    {
        return count($this->insertsDuring($work));
    }

    /** @return list<array{query: string, bindings: list<mixed>}> */
    private function insertsDuring(\Closure $work): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();

        try {
            $work();
        } finally {
            DB::disableQueryLog();
        }

        $inserts = [];

        foreach (DB::getQueryLog() as $entry) {
            if (str_contains($entry['query'], 'INSERT INTO `access_decisions`')) {
                $inserts[] = ['query' => $entry['query'], 'bindings' => array_values($entry['bindings'])];
            }
        }

        return $inserts;
    }

    private function allowance(): AccessDecision
    {
        return new AccessDecision(
            allowed: true,
            reason: AccessReason::Allowed,
            status: 200,
            required: AccessLevel::Public,
            established: AccessLevel::Public,
        );
    }

    /**
     * One decision, recorded with the arguments the gate passes.
     *
     * One subject throughout, because an allow aggregates by subject: two
     * readers would be two buckets, and the aggregation case would prove
     * nothing.
     *
     * @param  list<string>  $readerBindings
     */
    private function record(
        AccessDecision $decision,
        ?int $policyGeneration = null,
        array $readerBindings = [],
        ?int $now = null,
        ?string $breakGlassGrantId = null,
        ?string $projectId = null,
    ): void {
        DecisionLog::record(
            decision: $decision,
            surface: AccessSurface::Proxy,
            organisationId: null,
            projectId: $projectId ?? $this->projectId,
            versionId: null,
            mountId: null,
            subject: 'reader-subject',
            authzEpoch: 1,
            now: $now ?? time(),
            policyGeneration: $policyGeneration,
            readerBindings: $readerBindings,
            breakGlassGrantId: $breakGlassGrantId,
        );
    }

    /** A rule asking for this binding and a network: the binding is not enough. */
    private function rule(): PolicyRule
    {
        return new PolicyRule(
            id: $this->ruleId,
            position: 1,
            label: 'staff on the office network',
            allow: true,
            requirement: Requirement::parse(['all' => [
                ['leaf' => 'binding', 'driver' => 'oidc', 'binding_id' => $this->binding],
                ['leaf' => 'gate', 'driver' => 'ip_allowlist'],
            ]]),
        );
    }

    private function denial(): AccessDecision
    {
        return new AccessDecision(
            allowed: false,
            reason: AccessReason::RequirementUnsatisfied,
            status: 404,
            required: AccessLevel::Authenticated,
            established: AccessLevel::Authenticated,
            rule: $this->rule(),
        );
    }

    /** Make the container's current request one from this client. */
    private function asRequestFrom(string $address, ?string $userAgent): void
    {
        $request = Request::create('/', 'GET', [], [], [], ['REMOTE_ADDR' => $address]);

        if ($userAgent === null) {
            $request->headers->remove('User-Agent');
        } else {
            $request->headers->set('User-Agent', $userAgent);
        }

        $this->app->instance('request', $request);
    }

    private function onlyRow(): \stdClass
    {
        $rows = DB::table('access_decisions')->where('project_id', $this->projectId)->get();

        $this->assertCount(1, $rows);

        $row = $rows->first();
        $this->assertNotNull($row);

        return $row;
    }

    /** @return list<string> every row's `ip_hash` */
    private function hashes(): array
    {
        return array_values(DB::table('access_decisions')
            ->where('project_id', $this->projectId)
            ->pluck('ip_hash')
            ->map(static fn (mixed $hash): string => (string) $hash)
            ->all());
    }

    /** §8.22.1's formula for an address under today's salt. */
    private function keyed(string $address): string
    {
        return hash_hmac('sha256', (string) inet_pton($address), $this->todaysSalt(), true);
    }

    private function todaysSalt(): string
    {
        $salt = app(DailySalt::class)->for();

        $this->assertNotNull($salt, 'today always has a salt');

        return $salt;
    }
}
