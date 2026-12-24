<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Unit\Serving;

use App\Serving\PenaltyBox;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * §8.11.8's penalty box, to the second: what the documentation promises a
 * source that floods the 404 path, and what it promises everybody else.
 *
 * The cache is the real store for the arithmetic, and a mock where the
 * question is what the box asks a store whose behaviour differs by driver.
 */
final class PenaltyBoxTest extends TestCase
{
    private const string SOURCE = '203.0.113.9';

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        $this->travelTo(Carbon::parse('2026-12-01 12:00:00'));
    }

    /**
     * A minute's free allowance, then a minute in the box, then two, four,
     * and so on to an hour at most, one step for each time the source
     * offends again after a penalty ends. The level is remembered for a day,
     * so a source that comes back after its penalty starts where it left off.
     *
     * 🛑 A burst during a penalty keeps it running at its own level. Every
     * miss over the allowance raised the level, so seven in one minute earned
     * the full hour (RM-797, B09-11).
     */
    public function test_each_penalty_doubles_from_a_minute_to_an_hour(): void
    {
        $box = new PenaltyBox;

        for ($request = 1; $request <= PenaltyBox::FREE_PER_MINUTE; $request++) {
            $this->assertFalse($box->record(self::SOURCE), 'request '.$request.' is free');
        }

        $this->assertNull($box->secondsRemaining(self::SOURCE), 'nothing owed yet');

        foreach ([60, 120, 240, 480, 960, 1920, 3600, 3600] as $penalty => $seconds) {
            // Recorded until the source offends: at once where the minute's count
            // outlives the travelled clock, after the allowance where it does not.
            $offended = false;

            for ($request = 0; $request <= PenaltyBox::FREE_PER_MINUTE && ! $offended; $request++) {
                $offended = $box->record(self::SOURCE);
            }

            $this->assertTrue($offended, 'penalty '.($penalty + 1));
            $this->assertSame($seconds, $box->secondsRemaining(self::SOURCE), 'penalty '.($penalty + 1));

            // Forty more misses in the same minute: the penalty runs on at its level.
            for ($burst = 0; $burst < 40; $burst++) {
                $box->record(self::SOURCE);
            }

            $this->assertSame($seconds, $box->secondsRemaining(self::SOURCE), 'a burst raised penalty '.($penalty + 1));

            $this->travel($seconds + 1)->seconds();
        }

        $this->assertNull($box->secondsRemaining('198.51.100.7'), 'another source owes nothing');
    }

    /**
     * The penalty runs out on the second it was set to: still owed one
     * second before, owed nothing at the end. A stored timestamp the store
     * hands back as a string is still a number.
     */
    public function test_a_penalty_runs_out_on_its_second(): void
    {
        $box = new PenaltyBox;

        for ($request = 0; $request <= PenaltyBox::FREE_PER_MINUTE; $request++) {
            $box->record(self::SOURCE);
        }

        $this->travel(59)->seconds();
        $this->assertSame(1, $box->secondsRemaining(self::SOURCE));

        $this->travel(1)->seconds();
        $this->assertNull($box->secondsRemaining(self::SOURCE));

        Cache::shouldReceive('get')->once()->andReturn((string) (now()->getTimestamp() + 30));
        $this->assertSame(30, $box->secondsRemaining(self::SOURCE));
    }

    /**
     * `increment` on a missing key is driver-dependent: Redis creates it at
     * 1, the database store answers false. Where it answers false the box
     * starts the minute's count itself, at one, for a minute, and does not
     * penalise the request that found it missing.
     */
    public function test_the_count_is_started_where_the_store_cannot_increment_a_missing_key(): void
    {
        config(['app.key' => null]);
        $key = 'serving:penalty:count:'.hash('sha256', self::SOURCE.'|');

        Cache::shouldReceive('increment')->once()->with($key)->andReturn(false);
        Cache::shouldReceive('put')->once()->with($key, 1, 60);

        $this->assertFalse((new PenaltyBox)->record(self::SOURCE));
    }

    /**
     * The first request of a minute sets that minute's expiry, which a bare
     * `increment` does not, so the count would otherwise never reset.
     */
    public function test_the_first_request_of_a_minute_sets_its_expiry(): void
    {
        config(['app.key' => 'a-test-key-for-the-hash']);
        $key = 'serving:penalty:count:'.hash('sha256', self::SOURCE.'|a-test-key-for-the-hash');

        Cache::shouldReceive('increment')->once()->with($key)->andReturn(1);
        Cache::shouldReceive('put')->once()->with($key, 1, 60);

        $this->assertFalse((new PenaltyBox)->record(self::SOURCE));
    }
}
