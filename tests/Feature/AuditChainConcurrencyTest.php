<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature;

use App\Audit\ActorType;
use App\Audit\Audit;
use App\Audit\Exceptions\ChainLockUnavailable;
use App\Support\Uuid;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 🛑 §8.22.1 (RM-440): changes made at once leave one chain.
 *
 * Two connections, and real commits: inside one test transaction there is
 * nothing to be concurrent with. The events stay behind, as every committed
 * one does (the table is append-only), in a chain of their own that verifies.
 */
final class AuditChainConcurrencyTest extends TestCase
{
    private const string OTHER = 'second_request';

    private string $organisation;

    protected function setUp(): void
    {
        parent::setUp();

        $this->organisation = Uuid::v7();
        config()->set('database.connections.'.self::OTHER, config('database.connections.mysql'));
    }

    protected function tearDown(): void
    {
        DB::purge(self::OTHER);

        parent::tearDown();
    }

    /** The second change waits for the first to commit, and is refused if that never comes. */
    public function test_a_change_waits_for_the_one_before_it_to_commit(): void
    {
        DB::beginTransaction();

        try {
            $this->record('first');
            $refused = $this->onTheOther(function (): bool {
                try {
                    $this->record('second');

                    return false;
                } catch (ChainLockUnavailable) {
                    return true;
                }
            });
            $this->record('third');
        } finally {
            DB::commit();
        }

        $this->assertTrue($refused, '🛑 a second change read the chain before the first had committed');
        $this->assertSame(50, (int) $this->onTheOther(static fn (): mixed => DB::scalar('SELECT @@SESSION.innodb_lock_wait_timeout')));

        $this->onTheOther(fn (): string => $this->record('second, again'));
        $this->assertSame([1, 2, 3], $this->places());
        $this->assertVerifies(3);
    }

    /** A transaction that began earlier sees the database as it was, and must still follow the newest event. */
    public function test_a_transaction_that_began_earlier_follows_the_newest_event(): void
    {
        $this->record('first');

        $this->onTheOther(static fn () => DB::beginTransaction());
        $this->onTheOther(static fn (): mixed => DB::scalar('SELECT COUNT(*) FROM `audit_events`'));

        $this->record('second');

        $this->onTheOther(function (): void {
            $this->record('third');
            DB::commit();
        });

        $this->assertSame([1, 2, 3], $this->places());
        $this->assertVerifies(3);
    }

    /** What an older version left behind verifies, with a note; the same place without the key does not. */
    public function test_events_an_older_version_wrote_at_once_are_not_reported_as_tampering(): void
    {
        $this->record('first');
        $first = DB::table('audit_events')->where('organisation_id', $this->organisation)->value('hash');
        $this->assertIsString($first);
        $this->record('second');
        $this->fork(2, $first);
        $this->record('third');

        $this->assertSame([1, 2, 2, 3], $this->places());
        $output = $this->assertVerifies(4);
        $this->assertStringContainsString('1 event an older version wrote at the same moment', $output);

        // Rolled back, so no broken chain is left for another test's verifier to find.
        DB::beginTransaction();
        $this->fork(3, $first);
        [$code, $output] = $this->verify();
        DB::rollBack();
        $this->assertSame(1, $code);
        $this->assertStringContainsString('broken link', $output);
    }

    /** An event at a place already taken, as two unlocked writers left it. */
    private function fork(int $sequence, string $previousHash): void
    {
        $id = Uuid::v7();
        $at = now()->addMilliseconds(5)->format('Y-m-d H:i:s.v');
        $canonical = Audit::canonicalEvent([
            'action' => 'forked', 'actor_id' => null, 'actor_type' => 'system', 'chain_key' => bin2hex($this->organisation),
            'id' => bin2hex($id), 'occurred_at' => $at, 'organisation_id' => bin2hex($this->organisation), 'payload_json' => '[]',
            'reason_code' => null, 'rule_id' => null, 'sequence' => $sequence, 'subject_id' => null, 'subject_type' => null,
        ]);

        DB::table('audit_events')->insert([
            'id' => $id, 'occurred_at' => $at, 'organisation_id' => $this->organisation, 'sequence' => $sequence,
            'actor_type' => 'system', 'action' => 'forked', 'payload' => '[]',
            'prev_hash' => $previousHash, 'hash' => Audit::chainHash($canonical, $previousHash, Audit::key()),
        ]);
    }

    private function record(string $action): string
    {
        return Audit::record(action: $action, actorType: ActorType::System, organisationId: $this->organisation);
    }

    /**
     * @template T
     *
     * @param  \Closure(): T  $work
     * @return T
     */
    private function onTheOther(\Closure $work): mixed
    {
        $before = DB::getDefaultConnection();
        DB::setDefaultConnection(self::OTHER);

        try {
            return $work();
        } finally {
            DB::setDefaultConnection($before);
        }
    }

    /** @return list<int> */
    private function places(): array
    {
        return array_values(array_map(intval(...), DB::table('audit_events')->where('organisation_id', $this->organisation)->orderBy('sequence')->pluck('sequence')->all()));
    }

    private function assertVerifies(int $events): string
    {
        [$code, $output] = $this->verify();
        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString("{$events} events", $output);

        return $output;
    }

    /** @return array{int, string} */
    private function verify(): array
    {
        $code = Artisan::call('docup:audit:verify', ['--organisation' => Uuid::toText($this->organisation)]);

        return [$code, Artisan::output()];
    }
}
