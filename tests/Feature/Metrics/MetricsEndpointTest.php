<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Metrics;

use App\Metrics\MetricsToken;
use App\Operations\MaintenanceMode;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * §15.1's endpoint, at §20.2's path and behind §20.2's two constraints:
 * "served at the application root on the dashboard origin only, never on a
 * documentation host".
 */
final class MetricsEndpointTest extends TestCase
{
    use DatabaseTransactions;

    /** Long enough to be honoured; not a value anybody should copy. */
    private const string TOKEN = 'metrics-test-token-0123456789abcdefgh';

    protected function setUp(): void
    {
        parent::setUp();

        Cache::store('array')->clear();
        config(['cache.default' => 'array']);
    }

    /**
     * @param  array<string, string>  $headers
     * @return TestResponse<Response>
     */
    private function scrape(array $headers = []): TestResponse
    {
        return $this->withHeaders($headers)->get('/metrics');
    }

    /**
     * 🛑 Unconfigured, the endpoint does not exist.
     *
     * Not 403 and not an empty 200. A 403 confirms the endpoint is there, and
     * an empty 200 would make Prometheus report the target as UP while
     * publishing nothing — the worst of the three, because the monitoring looks
     * healthy.
     */
    public function test_it_is_absent_until_a_token_is_configured(): void
    {
        config(['docup.metrics.token' => null]);

        $this->scrape()->assertStatus(404);
        $this->scrape(['Authorization' => 'Bearer '.self::TOKEN])->assertStatus(404);
    }

    /**
     * 🛑 A short token is REFUSED, not accepted weakly.
     *
     * The endpoint's entire protection is one string. An operator who typed
     * eight characters has a token that can be guessed, and honouring it would
     * leave them believing the endpoint is protected — so the endpoint stays
     * absent and `doctor` reports why.
     */
    public function test_a_token_below_the_minimum_length_is_refused(): void
    {
        $short = str_repeat('a', MetricsToken::MINIMUM_LENGTH - 1);

        config(['docup.metrics.token' => $short]);

        $this->scrape(['Authorization' => 'Bearer '.$short])->assertStatus(404);
    }

    /** A wrong token, a missing header and the wrong scheme all 404. */
    public function test_only_the_configured_bearer_token_is_honoured(): void
    {
        config(['docup.metrics.token' => self::TOKEN]);

        $this->scrape()->assertStatus(404);
        $this->scrape(['Authorization' => 'Bearer wrong-but-long-enough-0123456789abc'])->assertStatus(404);
        $this->scrape(['Authorization' => 'Basic '.base64_encode('x:'.self::TOKEN)])->assertStatus(404);
        $this->scrape(['Authorization' => self::TOKEN])->assertStatus(404);

        $this->scrape(['Authorization' => 'Bearer '.self::TOKEN])->assertStatus(200);
    }

    /**
     * The exposition, with the headers a scraper and §9.3.2 both need.
     *
     * 🛑 `no-store`. A cached exposition is worse than no exposition: two
     * identical samples make `rate()` zero, so a cached scrape reports an idle
     * installation rather than an error.
     */
    public function test_a_good_scrape_is_the_prometheus_format_and_uncacheable(): void
    {
        config(['docup.metrics.token' => self::TOKEN]);

        $response = $this->scrape(['Authorization' => 'Bearer '.self::TOKEN]);

        $response->assertStatus(200);

        $this->assertSame(
            'text/plain; version=0.0.4; charset=utf-8',
            $response->headers->get('Content-Type'),
        );
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('noindex', (string) $response->headers->get('X-Robots-Tag'));
        $this->assertStringContainsString('# TYPE docup_not_found_total counter', (string) $response->getContent());
    }

    /**
     * 🛑 §20.2: never on a documentation host.
     *
     * Asserted by asking one. `routes/docs.php` declares domain-scoped groups
     * and Laravel matches a route carrying a domain ahead of every route that
     * does not, so `/metrics` on a documentation host is the documentation
     * catch-all and resolves through the §7.3 grammar like any other path. What
     * must NOT happen is an exposition coming back — and the token being
     * correct is what makes the test meaningful, because an unconfigured
     * installation would 404 either way.
     */
    public function test_a_documentation_host_never_serves_the_exposition(): void
    {
        config(['docup.metrics.token' => self::TOKEN]);

        $response = $this->app->handle(Request::create(
            'http://unknown-project.'.$this->docsApex().'/metrics',
            'GET',
            server: ['HTTP_AUTHORIZATION' => 'Bearer '.self::TOKEN],
        ));

        $this->assertNotSame(
            'text/plain; version=0.0.4; charset=utf-8',
            $response->headers->get('Content-Type'),
            '§20.2: the exposition reached a documentation host',
        );
        $this->assertStringNotContainsString(
            'docup_not_found_total',
            (string) $response->getContent(),
        );
    }

    /**
     * 🛑 Monitoring survives the window it exists to observe.
     *
     * §15.3's maintenance mode takes the dashboard down, and `/metrics` is
     * registered in the same route file. A 503 here would lose the graphs for
     * exactly the period an operator will later want to inspect, and any alert
     * on the scrape target being up would page somebody about a planned event.
     */
    public function test_it_answers_while_the_dashboard_is_down(): void
    {
        config(['docup.metrics.token' => self::TOKEN]);

        $maintenance = $this->app->make(MaintenanceMode::class);
        $maintenance->enable('upgrading to 1.2.0', 900);

        try {
            $this->get('/login')->assertStatus(503);

            $response = $this->scrape(['Authorization' => 'Bearer '.self::TOKEN]);

            $response->assertStatus(200);
            $this->assertStringContainsString('# TYPE docup_not_found_total counter', (string) $response->getContent());
        } finally {
            $maintenance->disable();
        }
    }

    private function docsApex(): string
    {
        $apex = config('docup.origins.docs');

        return is_string($apex) && $apex !== '' ? $apex : 'docup-docs.test';
    }
}
