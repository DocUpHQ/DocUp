<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Metrics;

use App\Access\AccessDecision;
use App\Access\AccessReason;
use App\Access\AccessSurface;
use App\Access\DecisionLog;
use App\Auth\AccessLevel;
use App\Metrics\Exposition;
use App\Metrics\MetricStore;
use App\Metrics\SwallowedErrors;
use App\Metrics\SwallowSite;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/**
 * 🛑 Q-18: a fail-open catch reports what it swallowed.
 *
 * The paths stay fail-open — a decision the trail could not record is still
 * answered — and what these tests hold is that the failure is no longer
 * invisible: counted on `/metrics`, logged at a level that separates a defect
 * from an outage, and never logged with the bindings that would put a raw
 * address in a second place.
 */
final class SwallowedErrorsTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::store('array')->clear();
        config(['cache.default' => 'array']);

        SwallowedErrors::forgetThrottle();
    }

    protected function tearDown(): void
    {
        SwallowedErrors::forgetThrottle();

        parent::tearDown();
    }

    /**
     * 🛑 The access-decision trail's failure is counted, and the request is
     * still answered.
     *
     * The write is made to fail the way a defect makes it fail — an
     * organisation id one byte too long for `BINARY(16)`, refused by strict
     * mode — because that is the class of error the bare catch used to hide:
     * not an outage that ends, but a bug that silently empties §8.22.2's trail
     * for as long as it ships.
     */
    public function test_a_decision_the_trail_could_not_write_is_counted(): void
    {
        $log = Log::spy();

        $before = SwallowedErrors::count(SwallowSite::AccessDecisionLog);

        DecisionLog::record(
            decision: new AccessDecision(
                allowed: false,
                reason: AccessReason::PolicyDefaultDeny,
                status: 404,
                required: AccessLevel::Authenticated,
                established: AccessLevel::Public,
            ),
            surface: AccessSurface::Proxy,
            organisationId: str_repeat("\x01", 17),
            projectId: null,
            versionId: null,
            mountId: null,
            subject: null,
            authzEpoch: 0,
            now: time(),
            policyGeneration: null,
            breakGlassGrantId: null,
            readerBindings: [],
        );

        $this->assertSame(
            $before + 1,
            SwallowedErrors::count(SwallowSite::AccessDecisionLog),
            '🛑 Q-18: the decision trail failed and nothing counted it',
        );

        $this->assertSame(1, app(MetricStore::class)->swallowed(SwallowSite::AccessDecisionLog));

        $this->assertStringContainsString(
            'docup_swallowed_errors_total{site="access_decision_log"} 1'."\n",
            app(Exposition::class)->render(),
            'the count is published where an alert can read it',
        );

        $log->shouldHaveReceived('log')->withArgs(
            static fn (string $level, string $message, array $context): bool => $level === 'warning'
                && $message === SwallowedErrors::MESSAGE
                && ($context['site'] ?? null) === 'access_decision_log',
        )->once();
    }

    /** A defect is logged as an error, with the message that locates it. */
    public function test_a_defect_is_logged_as_an_error(): void
    {
        $log = Log::spy();

        SwallowedErrors::report(
            SwallowSite::PreviewProgress,
            new \TypeError('Argument #1 ($request) must be of type BuildRequest, null given'),
        );

        $log->shouldHaveReceived('log')->withArgs(
            static fn (string $level, string $message, array $context): bool => $level === 'error'
                && str_contains((string) ($context['message'] ?? ''), 'must be of type BuildRequest'),
        )->once();
    }

    /**
     * 🛑 §8.22.2: a database error is logged without its bindings.
     *
     * A failed insert carries its bindings, a query exception interpolates
     * them into its message, and the bindings of a security record include a
     * raw address. Logging the message would make the log the second place a
     * raw address exists, for as long as logs are kept.
     */
    public function test_a_database_error_is_logged_without_its_bindings(): void
    {
        $log = Log::spy();

        $address = '198.51.100.23';

        SwallowedErrors::report(
            SwallowSite::AccessDecisionLog,
            new QueryException(
                'mysql',
                'insert into `access_decisions` (`reason_code`) values (?)',
                [$address],
                new \PDOException('SQLSTATE[HY000] [2002] Connection refused'),
            ),
        );

        $log->shouldHaveReceived('log')->withArgs(
            static fn (string $level, string $message, array $context): bool => $level === 'warning'
                && ! str_contains((string) json_encode($context), $address)
                && ! array_key_exists('message', $context),
        )->once();
    }

    /**
     * 🛑 A flood is one line and every failure still counts.
     *
     * The reason {@see MetricStore} once refused to log at all: a line per
     * failure, at request volume, is an outage of its own.
     */
    public function test_a_flood_logs_once_and_counts_every_failure(): void
    {
        $log = Log::spy();

        $before = SwallowedErrors::count(SwallowSite::ContainmentVerdict);

        for ($i = 0; $i < 25; $i++) {
            SwallowedErrors::report(SwallowSite::ContainmentVerdict, new \RuntimeException('disk full'));
        }

        $this->assertSame($before + 25, SwallowedErrors::count(SwallowSite::ContainmentVerdict));
        $this->assertSame(25, app(MetricStore::class)->swallowed(SwallowSite::ContainmentVerdict));

        $log->shouldHaveReceived('log')->once();
    }

    /**
     * Every counted site publishes a sample before it has ever failed, so the
     * first failure is an increase `increase()` can see.
     */
    public function test_every_counted_site_publishes_a_zero(): void
    {
        $body = app(Exposition::class)->render();

        $this->assertStringContainsString('# TYPE docup_swallowed_errors_total counter'."\n", $body);

        foreach (SwallowSite::cases() as $site) {
            $line = 'docup_swallowed_errors_total{site="'.$site->value.'"}';

            if ($site->counted()) {
                $this->assertStringContainsString($line.' 0'."\n", $body);
            } else {
                $this->assertStringNotContainsString($line, $body, $site->value.' is not counted in the store');
            }
        }
    }

    /**
     * 🛑 A scrape the cache cannot answer says so, and publishes no false zero.
     *
     * Before Q-18 such a scrape reported every counter as absent and zero
     * errors — indistinguishable from a quiet installation.
     */
    public function test_a_scrape_the_store_cannot_answer_says_so(): void
    {
        Cache::swap(new Repository(self::brokenStore()));

        $body = app(Exposition::class)->render();

        $this->assertMatchesRegularExpression('/^docup_metrics_collection_errors [1-9][0-9]*$/m', $body);
        $this->assertStringNotContainsString(
            'docup_swallowed_errors_total{',
            $body,
            'a count that could not be read is a gap, not a zero that later reads as a burst',
        );
    }

    /** And a store that refuses the count cannot recurse into itself. */
    public function test_a_broken_store_ends_the_report_one_level_down(): void
    {
        Cache::swap(new Repository(self::brokenStore()));

        $decisions = SwallowedErrors::count(SwallowSite::AccessDecisionLog);
        $writes = SwallowedErrors::count(SwallowSite::MetricStoreWrite);

        SwallowedErrors::report(SwallowSite::AccessDecisionLog, new \RuntimeException('database gone'));

        $this->assertSame($decisions + 1, SwallowedErrors::count(SwallowSite::AccessDecisionLog));
        $this->assertSame(
            $writes + 1,
            SwallowedErrors::count(SwallowSite::MetricStoreWrite),
            'the count that could not be stored is itself on record',
        );
    }

    /**
     * Every site names a catch that reports it, so the `site` vocabulary
     * cannot drift ahead of the code — a case with no reporter is an alert
     * that can never fire, which reads as health.
     */
    public function test_every_site_has_a_catch_that_reports_it(): void
    {
        $reported = [];

        foreach ((new Finder)->files()->in(base_path('app'))->name('*.php') as $file) {
            preg_match_all('/SwallowedErrors::report\(\s*SwallowSite::(\w+)/', $file->getContents(), $found);

            foreach ($found[1] as $case) {
                $reported[$case] = true;
            }
        }

        $silent = [];

        foreach (SwallowSite::cases() as $site) {
            if (! isset($reported[$site->name])) {
                $silent[] = $site->name;
            }
        }

        $this->assertSame([], $silent, 'these sites are declared and nothing reports them');
    }

    /** A cache store that refuses everything, the way an outage looks from inside. */
    private static function brokenStore(): ArrayStore
    {
        return new class extends ArrayStore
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

            public function increment($key, $value = 1): int|bool
            {
                throw new \RuntimeException('cache is down');
            }

            public function forever($key, $value): bool
            {
                throw new \RuntimeException('cache is down');
            }
        };
    }
}
