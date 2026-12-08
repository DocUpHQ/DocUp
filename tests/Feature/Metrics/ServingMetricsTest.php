<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Metrics;

use App\Http\Middleware\PenaltyBoxLimiter;
use App\Metrics\MetricStore;
use App\Metrics\Sli;
use App\Serving\PenaltyBox;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * §15.1's two serving-plane counters, through the real pipeline.
 *
 * {@see MetricRecordingTest} proves the middleware writes in `terminate()` and
 * what it counts. This file proves the middleware is actually ON the
 * documentation routes — a property no unit test can see, and the one that
 * would be lost silently by a route group somebody added later.
 */
final class ServingMetricsTest extends TestCase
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

    private function docsApex(): string
    {
        $apex = config('docup.origins.docs');

        return is_string($apex) && $apex !== '' ? $apex : 'docup-docs.test';
    }

    /**
     * 🛑 A 404 on a documentation host is counted, end to end.
     *
     * An unknown host is the cheapest 404 the §8.11.8 chain produces, and it is
     * the shape an attacker sends: §8.11.8 cites Read the Docs' June 2026
     * incident, where the traffic was distinct URLs chosen precisely because
     * they miss every cache.
     */
    public function test_a_404_on_a_documentation_host_is_counted(): void
    {
        $this->assertSame(0, $this->store()->counter(Sli::NotFound));

        $response = $this->get('http://no-such-project.'.$this->docsApex().'/nothing/here');

        $this->assertSame(404, $response->getStatusCode(), 'the fixture must actually 404');
        $this->assertSame(
            1,
            $this->store()->counter(Sli::NotFound),
            '§15.1: the 404 counter is not wired to the documentation routes',
        );
    }

    /**
     * 🛑 ...and the dashboard's own 404s are NOT in it.
     *
     * A 404 on the dashboard is a broken link in an Inertia page and has
     * nothing to do with §8.11.8's flood signal. Mixing them would put the
     * installation's own navigation mistakes into the metric an operator alerts
     * on, so the middleware is registered on the documentation groups and
     * nowhere else.
     */
    public function test_a_dashboard_404_is_not_counted(): void
    {
        $this->get('/no-such-dashboard-page')->assertStatus(404);

        $this->assertSame(0, $this->store()->counter(Sli::NotFound));
    }

    /**
     * 🛑 A penalty-box TRIP is counted, not every refusal after it.
     *
     * The distinction is the metric's whole value. A flood trips once and is
     * then refused from Valkey thousands of times without the application
     * deciding anything, so counting refusals would measure the flood's size -
     * which the 404 counter already does — while counting trips measures how
     * many distinct sources the limiter has had to hold off.
     *
     * §8.11.8's free allowance is 60 a minute, so the 61st request is the one
     * that trips. Driven through the middleware rather than over HTTP for the
     * reason `PenaltyBoxLimiterTest` gives: sixty-one round trips to assert one
     * increment is a slow way to learn nothing extra.
     */
    public function test_one_trip_is_counted_once_however_hard_the_source_pushes(): void
    {
        $middleware = $this->app->make(PenaltyBoxLimiter::class);
        $request = Request::create('http://flooded.'.$this->docsApex().'/missing');
        $request->server->set('REMOTE_ADDR', '203.0.113.77');

        $notFound = static fn (): Response => new Response('', 404);

        for ($i = 0; $i < PenaltyBox::FREE_PER_MINUTE; $i++) {
            $middleware->handle($request, $notFound);
        }

        $this->assertSame(
            0,
            $this->store()->counter(Sli::PenaltyBoxTrips),
            '§8.11.8: a reader with a stale bookmark is never a trip',
        );

        $tripped = $middleware->handle($request, $notFound);

        $this->assertSame(429, $tripped->getStatusCode(), 'the 61st request is refused');
        $this->assertSame(1, $this->store()->counter(Sli::PenaltyBoxTrips));

        /* And the refusals that follow are not further trips. */
        for ($i = 0; $i < 20; $i++) {
            $middleware->handle($request, $notFound);
        }

        $this->assertSame(
            1,
            $this->store()->counter(Sli::PenaltyBoxTrips),
            '§15.1 asks for trips, and this source crossed over once',
        );
    }

    /**
     * The resolution histogram moves on a real documentation request.
     *
     * One observation, holding the request's total — which is the property
     * {@see MetricRecordingTest} asserts in isolation and this one asserts is
     * actually reached from a controller.
     */
    public function test_a_documentation_request_observes_its_resolution(): void
    {
        $this->assertSame(0, $this->store()->histogram(Sli::Resolution)['count']);

        $this->get('http://no-such-project.'.$this->docsApex().'/nothing/here');

        $histogram = $this->store()->histogram(Sli::Resolution);

        $this->assertSame(1, $histogram['count'], '§15.1: resolution was not observed');
        $this->assertGreaterThan(0.0, $histogram['sum'], 'the observation has no duration');
    }
}
