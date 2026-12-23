<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Metrics;

use App\Http\Middleware\RecordServingMetrics;
use App\Metrics\BuildDurations;
use App\Metrics\MetricStore;
use App\Metrics\PulledGauges;
use App\Metrics\Sli;
use App\Metrics\Stopwatch;
use App\Models\Build;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Contracts\Cache\Store;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * The write side of §15.1: what is recorded, when, and what happens when the
 * store cannot be written to.
 */
final class MetricRecordingTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::store('array')->clear();
        config(['cache.default' => 'array']);
    }

    private function store(): MetricStore
    {
        return $this->app->make(MetricStore::class);
    }

    /**
     * 🛑 A metrics write never fails the request that triggered it.
     *
     * Valkey being down is an observability outage. A documentation page
     * answering 500 because its latency could not be recorded would be an
     * availability outage caused by the instrument — the product taken down by
     * its own monitoring, which is the one failure mode a metrics endpoint must
     * not be able to cause.
     *
     * Proven against a store that throws on every operation, which is what a
     * cache outage looks like from inside the application.
     */
    public function test_a_broken_cache_store_cannot_break_a_write(): void
    {
        Cache::swap(new Repository(new class implements Store
        {
            public function get($key): mixed
            {
                throw new \RuntimeException('cache is down');
            }

            /**
             * @param  array<int, string>  $keys
             * @return array<string, mixed>
             */
            public function many(array $keys): array
            {
                throw new \RuntimeException('cache is down');
            }

            public function put($key, $value, $seconds): bool
            {
                throw new \RuntimeException('cache is down');
            }

            /** @param  array<string, mixed>  $values */
            public function putMany(array $values, $seconds): bool
            {
                throw new \RuntimeException('cache is down');
            }

            public function increment($key, $value = 1): bool
            {
                throw new \RuntimeException('cache is down');
            }

            public function decrement($key, $value = 1): bool
            {
                throw new \RuntimeException('cache is down');
            }

            public function forever($key, $value): bool
            {
                throw new \RuntimeException('cache is down');
            }

            public function forget($key): bool
            {
                throw new \RuntimeException('cache is down');
            }

            public function flush(): bool
            {
                throw new \RuntimeException('cache is down');
            }

            public function touch($key, $ttl = null): bool
            {
                throw new \RuntimeException('cache is down');
            }

            public function getPrefix(): string
            {
                return '';
            }
        }));

        $store = new MetricStore;

        $store->increment(Sli::NotFound);
        $store->observe(Sli::Resolution, 0.004);

        /* And the read side too, which a scrape during the outage would hit. */
        $this->assertSame(0, $store->counter(Sli::NotFound));
        $this->assertSame(0, $store->histogram(Sli::Resolution)['count']);
    }

    /**
     * 🛑 The flush is in `terminate()`, not in `handle()`.
     *
     * That placement is the whole reason the latency SLIs are free: `terminate`
     * runs after `$response->send()`, so the cache writes are not charged to
     * §9.2's 15 ms resolution budget by the instrument measuring it.
     *
     * Asserted by driving the two halves separately. A test that only sent a
     * request would pass against a middleware that wrote in `handle()`, which
     * is the version this one exists to forbid.
     */
    public function test_nothing_is_written_until_the_response_has_been_sent(): void
    {
        $stopwatch = $this->app->make(Stopwatch::class);
        $middleware = $this->app->make(RecordServingMetrics::class);

        $request = Request::create('http://example.test/anything');
        $response = new Response('', 404);

        $middleware->handle($request, static fn (): Response => $response);
        $stopwatch->record(Sli::Resolution, 0.004);

        $this->assertSame(0, $this->store()->counter(Sli::NotFound), 'handle() wrote a counter');
        $this->assertSame(0, $this->store()->histogram(Sli::Resolution)['count'], 'handle() wrote a histogram');

        $middleware->terminate($request, $response);

        $this->assertSame(1, $this->store()->counter(Sli::NotFound));
        $this->assertSame(1, $this->store()->histogram(Sli::Resolution)['count']);
    }

    /** A response that is not a 404 does not move the 404 counter. */
    public function test_only_a_404_moves_the_not_found_counter(): void
    {
        $middleware = $this->app->make(RecordServingMetrics::class);
        $request = Request::create('http://example.test/anything');

        foreach ([200, 304, 403, 429, 503] as $status) {
            $response = new Response('', $status);
            $middleware->terminate($request, $response);
        }

        $this->assertSame(0, $this->store()->counter(Sli::NotFound));
    }

    /**
     * 🛑 One observation per request, holding the request's TOTAL.
     *
     * The grammar runs in several pieces — the snapshot load, the route walk,
     * the mount match, the file lookup — and §9.2's budget is for the whole of
     * it. Recording each piece separately would count the parts as wholes and
     * move the histogram's mass towards the small end, reporting a p95 that no
     * reader ever experienced.
     */
    public function test_the_spans_of_one_request_become_one_observation(): void
    {
        $stopwatch = $this->app->make(Stopwatch::class);

        $stopwatch->record(Sli::Resolution, 0.002);
        $stopwatch->record(Sli::Resolution, 0.003);
        $stopwatch->record(Sli::Resolution, 0.004);

        $this->assertSame(3, $stopwatch->observations(Sli::Resolution));

        $middleware = $this->app->make(RecordServingMetrics::class);
        $middleware->terminate(Request::create('http://example.test/'), new Response('', 200));

        $histogram = $this->store()->histogram(Sli::Resolution);

        $this->assertSame(1, $histogram['count'], 'three spans, one request, one observation');
        $this->assertEqualsWithDelta(0.009, $histogram['sum'], 0.000001);
    }

    /**
     * 🛑 The accumulator drains on read.
     *
     * Under php-fpm the container is rebuilt per request and the singleton dies
     * with it. Under §11.3's optional Octane profile it does not, so a
     * stopwatch that merely RETURNED its totals would carry one request's
     * measurements into the next and keep adding to them — a histogram that
     * grew without bound and reported latencies nobody experienced.
     */
    public function test_the_accumulator_is_empty_after_a_flush(): void
    {
        $stopwatch = $this->app->make(Stopwatch::class);

        $stopwatch->record(Sli::Authorisation, 0.001);

        $this->assertFalse($stopwatch->isEmpty());
        $this->assertSame(['authorisation' => 0.001], $stopwatch->flush());

        $this->assertTrue($stopwatch->isEmpty());
        $this->assertSame([], $stopwatch->flush());
        $this->assertSame(0, $stopwatch->observations(Sli::Authorisation));
    }

    /**
     * 🛑 A build that never ran has no duration.
     *
     * §8.5.17's admission and §8.1.7's gate both refuse builds before they
     * start, leaving no `started_at`. Inventing a zero for those would pull the
     * histogram's mass into the first bucket on every refusal, so an
     * installation refusing every build would look like one building
     * instantly.
     */
    public function test_a_build_that_never_started_records_nothing(): void
    {
        $durations = $this->app->make(BuildDurations::class);

        $durations->record(new Build);

        $this->assertSame(
            0,
            $this->store()->histogram(Sli::BuildDuration, ['failure_class' => 'none'])['count'],
        );
    }

    /**
     * 🛑 A negative duration is discarded, not clamped.
     *
     * §15.4 makes NTP a requirement rather than an assumption, so a clock that
     * stepped backwards mid-build is a real possibility. A zero would read as
     * an instant build and be indistinguishable from one; an absent observation
     * is honest.
     */
    public function test_a_clock_that_stepped_backwards_records_nothing(): void
    {
        $durations = $this->app->make(BuildDurations::class);

        $build = new Build;
        $build->forceFill([
            'started_at' => now(),
            'finished_at' => now()->subMinute(),
        ]);

        $durations->record($build);

        $this->assertSame(
            0,
            $this->store()->histogram(Sli::BuildDuration, ['failure_class' => 'none'])['count'],
        );
    }

    /**
     * A terminal build is observed, labelled by its failure class — and `none`
     * when it did not fail.
     */
    public function test_a_terminal_build_is_observed_under_its_failure_class(): void
    {
        $durations = $this->app->make(BuildDurations::class);

        $succeeded = new Build;
        $succeeded->forceFill([
            'started_at' => now()->subSeconds(42),
            'finished_at' => now(),
            'failure_class' => null,
        ]);

        $timedOut = new Build;
        $timedOut->forceFill([
            'started_at' => now()->subSeconds(900),
            'finished_at' => now(),
            'failure_class' => 'timeout',
        ]);

        $durations->record($succeeded);
        $durations->record($timedOut);

        $none = $this->store()->histogram(Sli::BuildDuration, ['failure_class' => 'none']);
        $timeout = $this->store()->histogram(Sli::BuildDuration, ['failure_class' => 'timeout']);

        $this->assertSame(1, $none['count']);
        $this->assertEqualsWithDelta(42.0, $none['sum'], 1.0);

        $this->assertSame(1, $timeout['count']);
        $this->assertEqualsWithDelta(900.0, $timeout['sum'], 1.0);
    }

    /**
     * 🛑 A separator in a label value cannot break the key, and no
     * observation is lost.
     *
     * The label value becomes part of a cache key. Values carrying the key's
     * separators are escaped to one form, so `a:b`, `a=b` and `a_b` count as
     * one series, deliberately; the test was named as if they stayed apart,
     * which is the opposite of what it asserts (RM-770, B59-10).
     */
    public function test_a_separator_in_a_label_value_cannot_break_the_key(): void
    {
        $this->store()->observe(Sli::BuildDuration, 1.0, ['failure_class' => 'a:b']);
        $this->store()->observe(Sli::BuildDuration, 2.0, ['failure_class' => 'a=b']);
        $this->store()->observe(Sli::BuildDuration, 3.0, ['failure_class' => 'a_b']);

        /*
         * All three escape to the same key, which is deliberate: the escaping
         * exists to stop a separator breaking the key, not to keep hostile
         * values apart. What must hold is that the count is the number of
         * observations rather than one of them winning.
         */
        $this->assertSame(
            3,
            $this->store()->histogram(Sli::BuildDuration, ['failure_class' => 'a_b'])['count'],
        );

        /* And a genuinely different class is a genuinely different series. */
        $this->store()->observe(Sli::BuildDuration, 4.0, ['failure_class' => 'infra']);

        $this->assertSame(
            1,
            $this->store()->histogram(Sli::BuildDuration, ['failure_class' => 'infra'])['count'],
        );
    }

    /**
     * 🛑 The label order does not create a second series.
     *
     * `{a,b}` and `{b,a}` are one series in Prometheus. The store sorts before
     * keying, so a caller passing labels in a different order reads back what
     * the first caller wrote rather than starting a parallel count.
     */
    public function test_label_order_does_not_matter(): void
    {
        $this->store()->increment(Sli::CertificateIssuance, ['source' => 'public_acme', 'outcome' => 'issued']);
        $this->store()->increment(Sli::CertificateIssuance, ['outcome' => 'issued', 'source' => 'public_acme']);

        $this->assertSame(
            2,
            $this->store()->counter(Sli::CertificateIssuance, ['source' => 'public_acme', 'outcome' => 'issued']),
        );
    }

    /** The store survives a cache driver whose `increment` misses. */
    public function test_a_first_increment_on_a_missing_key_is_not_lost(): void
    {
        /* The array store returns false from `increment` on a missing key; Redis
         * creates it at the increment. Both must end at one. */
        Cache::swap(new Repository(new ArrayStore));

        $store = new MetricStore;
        $store->increment(Sli::PenaltyBoxTrips);

        $this->assertSame(1, $store->counter(Sli::PenaltyBoxTrips));

        $store->increment(Sli::PenaltyBoxTrips);

        $this->assertSame(2, $store->counter(Sli::PenaltyBoxTrips));
    }

    /** The queue-wait gauge is silent for an organisation with nothing queued. */
    public function test_an_idle_organisation_publishes_no_queue_wait_series(): void
    {
        $this->assertSame(
            0,
            DB::table('builds')->where('state', 'queued')->count(),
            'the fixture starts with nothing queued',
        );

        $samples = $this->app->make(PulledGauges::class)->collect();

        foreach ($samples['samples'] as $sample) {
            $this->assertNotSame(
                Sli::QueueWait,
                $sample['sli'],
                '§15.1: a series per idle organisation is cardinality bought for nothing',
            );
        }

        $this->assertSame(0, $samples['errors']);
    }
}
