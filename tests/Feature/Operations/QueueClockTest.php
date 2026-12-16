<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Operations;

use App\Builds\Jobs\RunBuild;
use App\Builds\RunSpecification;
use App\Builds\Stage;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * 🛑 The queue's clocks outlast a build (RM-276, §8.5.6).
 *
 * A worker kills a job at the limit in its payload, or at 60 seconds where the
 * payload names none, and a second worker takes over a job older than
 * `retry_after`. Both were at the framework's defaults, so in the shipped
 * worker any build over a minute was killed half way. Every other test calls
 * the pipeline or fakes the queue, so none of them could see it.
 */
final class QueueClockTest extends TestCase
{
    use DatabaseTransactions;

    /** Read from the stored payload, because that is what the worker reads. */
    public function test_a_queued_build_carries_a_limit_longer_than_its_stages(): void
    {
        config(['builds.limits.wall_clock_seconds' => 1800]);

        Queue::connection('database')->pushOn('queue-clock', new RunBuild(Uuid::v7()));

        $payload = DB::table('jobs')->where('queue', 'queue-clock')->value('payload');
        $this->assertIsString($payload);

        /** @var array{timeout?: int|null} $decoded */
        $decoded = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame(Stage::longestBuildSeconds(), $decoded['timeout'] ?? null);
        $this->assertGreaterThan(
            Stage::Fetch->timeoutSeconds() + Stage::Environment->timeoutSeconds() + Stage::Build->timeoutSeconds(),
            $decoded['timeout'],
        );
    }

    /** At the largest wall clock an operator may set, not only the default. */
    public function test_no_connection_hands_a_running_build_to_a_second_worker(): void
    {
        config(['builds.limits.wall_clock_seconds' => RunSpecification::MAX_TIMEOUT_SECONDS]);
        $longest = Stage::longestBuildSeconds();

        foreach (['database', 'redis', 'beanstalkd'] as $connection) {
            $this->assertGreaterThan(
                $longest,
                config()->integer("queue.connections.{$connection}.retry_after"),
                "{$connection} would re-issue a build that is still running",
            );
        }
    }
}
