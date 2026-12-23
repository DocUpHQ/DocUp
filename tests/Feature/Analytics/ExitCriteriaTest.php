<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Analytics;

use App\Analytics\AnalyticsReports;
use App\Analytics\AnalyticsRetention;
use App\Analytics\DailySalt;
use App\Auth\OrganisationContext;
use App\Models\Organisation;
use App\Models\Project;
use App\Support\Uuid;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 🛑 §17's Phase 31 exit criteria, each asserted rather than described.
 *
 * > "Page views aggregate daily with **no IP, user-agent or cookie column
 * > anywhere**, asserted by a schema test. Yesterday's salt cannot re-link
 * > today's visitors, and the rotated salt is destroyed, not archived.
 * > Analytics is **off on a fresh install**. A query seen by fewer than k
 * > visitors never displays. Day-91 rows are purged by the scheduled job.
 * > 🛑 No GeoIP database ships in any image."
 *
 * Six criteria. Four are asserted here. Two have a file of their own because
 * the assertion needs a fixture this one deliberately does not build:
 *
 * - **"Yesterday's salt cannot re-link today's visitors … destroyed, not
 *   archived"** is {@see RetentionTest}, which asserts both the rotation and —
 *   the part that survives a refactor — that `analytics_salts` has no column a
 *   rotated salt could be kept in.
 * - **"Analytics is off on a fresh install"** is asserted from three angles:
 *   the shipped configuration here, the payload in
 *   `tests/Feature/Addons/PayloadContractTest`, and the admin page in
 *   {@see DashboardTest}. Three, because "off" has to be true of the
 *   installation, of what reaches a reader's browser, and of what an operator
 *   is told.
 */
final class ExitCriteriaTest extends TestCase
{
    use DatabaseTransactions;

    /**
     * The whole of §8.17's schema. A table added here and nowhere else is the
     * failure this list exists to catch.
     */
    private const array TABLES = [
        'analytics_salts',
        'page_views',
        'search_queries',
        'page_feedback',
        'broken_links',
    ];

    /**
     * 🛑 §8.17.3's "no IP, user-agent or cookie column present in the schema,
     * asserted by a schema test". This is that test.
     *
     * Matched as **substrings**, because the column that breaks this
     * requirement will not be called `ip`: it will be called `client_ip`,
     * `remote_addr`, `ua_family` or `visitor_cookie`, added by somebody solving
     * a real problem who did not read §8.17. A substring test costs one
     * false-positive risk — a legitimate column containing one of these
     * fragments — and that risk is worth taking, because the whole point is to
     * stop a column whose name nobody chose to be caught by.
     *
     * 🛑 And the list of tables is asserted too. A `page_views_detailed` added
     * next to the five would otherwise be entirely unexamined.
     */
    public function test_no_analytics_column_can_hold_an_address_a_user_agent_or_a_cookie(): void
    {
        $forbidden = [
            'ip', 'addr', 'agent', 'cookie', 'geo', 'country', 'city',
            'region', 'latitude', 'longitude', 'asn', 'fingerprint', 'device',
            'browser', 'screen', 'resolution', 'session',
        ];

        foreach (self::TABLES as $table) {
            $columns = $this->columnsOf($table);

            $this->assertNotSame([], $columns, $table.' exists');

            foreach ($columns as $column) {
                foreach ($forbidden as $fragment) {
                    $this->assertStringNotContainsString(
                        $fragment,
                        $column,
                        $table.'.'.$column.' looks like it could hold '.$fragment.' — §8.17.3 forbids it',
                    );
                }
            }
        }
    }

    /** No sixth analytics table slipped in unexamined. */
    public function test_the_analytics_schema_is_the_five_tables_this_suite_knows_about(): void
    {
        /** @var list<object{name: string}> $rows */
        $rows = DB::table('information_schema.tables')
            ->selectRaw('TABLE_NAME AS `name`')
            ->where('TABLE_SCHEMA', DB::getDatabaseName())
            ->where(static function ($query): void {
                $query->where('TABLE_NAME', 'like', 'analytics%')
                    ->orWhere('TABLE_NAME', 'like', 'page_%')
                    ->orWhere('TABLE_NAME', 'like', '%_queries')
                    ->orWhere('TABLE_NAME', 'like', 'broken_%');
            })
            ->get()
            ->all();

        $found = array_map(static fn (object $row): string => strtolower((string) $row->name), $rows);

        sort($found);
        $expected = self::TABLES;
        sort($expected);

        $this->assertSame($expected, $found);
    }

    /**
     * 🛑 "Page views aggregate daily" — the rollup shape, read off the unique
     * key rather than inferred from behaviour.
     *
     * The visitor hash is **part of the key**, which is what makes a unique
     * visitor countable at all, and the counter is what makes it a rollup
     * rather than a hit table. §8.17.3's sentence forces both, and a key that
     * dropped the visitor would still pass every test that counts views.
     */
    public function test_page_views_are_keyed_as_a_daily_rollup_per_visitor(): void
    {
        $this->assertSame(
            ['day', 'project_id', 'domain_id', 'path_hash', 'visitor_hash'],
            $this->uniqueKeyOf('page_views', 'page_views_rollup_unique'),
        );

        $this->assertContains('views', $this->columnsOf('page_views'), 'a rollup has a counter');
    }

    /**
     * 🛑 §17: "Analytics is **off on a fresh install**" — the shipped
     * configuration, with nothing a test has set.
     *
     * Asserted against `config/analytics.php`'s own defaults rather than the
     * runtime value, because a test that had set the value would be asserting
     * itself. The `env()` calls default to off; this is what an operator who
     * sets no variable at all gets.
     */
    public function test_analytics_is_off_and_consent_is_required_on_a_fresh_install(): void
    {
        /** @var array<string, mixed> $shipped */
        $shipped = require base_path('config/analytics.php');

        $this->assertFalse($shipped['enabled'], 'a fresh install does not measure');
        $this->assertSame('required', $shipped['consent']['mode'], 'and does not assume consent');
        $this->assertTrue($shipped['honour_objection_headers']);

        /*
         * §8.17.4's 90 days. The figure lives in `config/retention.php`,
         * §8.22.8's one retention block, so this asserts it there. It is the
         * SHIPPED file being read rather than the runtime value, because the
         * requirement is about what a fresh install does before anyone touches
         * it.
         */
        /** @var array{classes: array<string, array{default: int}>} $retention */
        $retention = require base_path('config/retention.php');
        $this->assertSame(90, $retention['classes']['page_views']['default'], '§8.17.4');
        $this->assertArrayNotHasKey(
            'retention_days',
            $shipped,
            '🛑 §8.22.8: one retention table. A second copy here is how a published period and an applied one come apart.',
        );

        /*
         * 🛑 And there is no setting whose NAME asserts consent-freedom.
         * §8.17.1's "cookieless means consent-free MUST NOT be written into
         * this product" is a claim about the product's own vocabulary, so the
         * absence of the word is part of the requirement — an `exempt` mode
         * would be that claim, made in a configuration key where no lawyer
         * would ever see it.
         */
        foreach ($this->leaves($shipped) as $name => $value) {
            foreach (['exempt', 'consent_free', 'consentfree', 'no_consent'] as $claim) {
                $this->assertStringNotContainsString($claim, strtolower($name), $name.' asserts consent-freedom');
                $this->assertStringNotContainsString($claim, strtolower($value), $name.' = '.$value);
            }
        }

        /*
         * The word "exemption" does appear in the file's PROSE, and must:
         * §8.17.2 requires the product to document a CNIL-style
         * audience-measurement exemption profile. The distinction this test
         * holds is between describing a profile an operator may be able to meet
         * and naming a setting as though DocUp had met it for them.
         */
        $this->assertStringContainsString(
            'exemption profile',
            (string) file_get_contents(base_path('config/analytics.php')),
            '§8.17.2: the profile is named, and named as something the operator must meet',
        );
    }

    /**
     * 🛑 §8.17.5: "a query seen by fewer than k visitors is never shown".
     *
     * Over **distinct visitors**, never over searches: one person searching
     * their own name forty times is one visitor, and a threshold counting
     * searches would publish it on the fortieth. Both halves are seeded here,
     * and the forty-searches case is the one that would pass a wrong
     * implementation.
     */
    public function test_a_query_seen_by_fewer_than_k_visitors_never_displays(): void
    {
        $projectId = $this->seedProject();
        $today = CarbonImmutable::now('UTC')->startOfDay();

        /* Five distinct visitors: exactly the floor, so it displays. */
        $this->seedQuery($projectId, $today, 'install docup', visitors: 5, searchesEach: 1);

        /* Four visitors: one short, so it does not. */
        $this->seedQuery($projectId, $today, 'upgrade notes', visitors: 4, searchesEach: 1);

        /*
         * 🛑 One visitor, forty searches. A `SUM(searches) >= k` threshold
         * would publish this; the requirement is about visitors.
         */
        $this->seedQuery($projectId, $today, 'my own name', visitors: 1, searchesEach: 40);

        $reports = app(AnalyticsReports::class);
        $queries = $reports->topQueries($projectId, $today, $today);

        $this->assertSame(
            ['install docup'],
            array_column($queries, 'query'),
            'one query clears a floor of five; the other two do not, however often they were typed',
        );

        $this->assertSame(2, $reports->suppressedQueryCount($projectId, $today, $today));

        /* And the floor cannot be configured away. */
        config()->set('analytics.k_anonymity', 1);
        $this->assertSame(AnalyticsReports::MIN_K, $reports->threshold());
    }

    /**
     * 🛑 The threshold is applied across the window, not per day.
     *
     * One person typing the same query on each of seven days must not clear a
     * threshold of five.
     *
     * 🛑 Each day gets its OWN hash, which is what production does. The
     * first version of this test reused a single `random_bytes(32)` for all
     * seven rows, and it passed against an implementation that counted
     * `COUNT(DISTINCT visitor_hash)` across the window - because with one hash
     * repeated, that count is 1.
     *
     * Production cannot produce that row set. §8.17.3 gives every UTC day an
     * independent salt, so the same reader is seven DIFFERENT hashes across
     * seven days, the count was 7, and the query was published to an operator
     * who had been told it took five people to appear. The test was asserting
     * the one input the salt rotation guarantees cannot occur, which is how a
     * green suite coexisted with a broken exit criterion.
     *
     * So the fixture now rotates the hash per day, and the assertion is the
     * requirement rather than the old implementation's arithmetic.
     */
    public function test_one_visitor_over_seven_days_does_not_clear_the_threshold(): void
    {
        $projectId = $this->seedProject();
        $today = CarbonImmutable::now('UTC')->startOfDay();

        for ($back = 0; $back < 7; $back++) {
            DB::table('search_queries')->insert([
                'id' => Uuid::v7(),
                'project_id' => $projectId,
                'day' => $today->subDays($back)->toDateString(),
                'query' => 'one persons question',

                /* A new identity each day, as the daily salt produces. */
                'visitor_hash' => random_bytes(32),

                'searches' => 1,
                'results_found' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $reports = app(AnalyticsReports::class);

        $this->assertSame(
            [],
            $reports->topQueries($projectId, $today->subDays(6), $today),
            'seven daily identities of one reader are not seven visitors',
        );

        $this->assertSame(
            1,
            $reports->suppressedQueryCount($projectId, $today->subDays(6), $today),
            'and the withheld count must agree with the list it explains',
        );
    }

    /**
     * 🛑 The other half of the boundary: k distinct visitors on ONE day do
     * clear it, and the window may be longer than that day.
     *
     * Asserted beside the case above so the fix cannot be "suppress
     * everything". A threshold that never releases anything satisfies §8.17.6
     * and makes the feature useless, which is the failure mode an operator
     * responds to by looking for a setting to turn the threshold off - the
     * thing {@see AnalyticsReports::MIN_K} exists to prevent.
     */
    public function test_k_visitors_on_a_single_day_clear_the_threshold(): void
    {
        $projectId = $this->seedProject();
        $today = CarbonImmutable::now('UTC')->startOfDay();
        $k = AnalyticsReports::MIN_K;

        for ($visitor = 0; $visitor < $k; $visitor++) {
            DB::table('search_queries')->insert([
                'id' => Uuid::v7(),
                'project_id' => $projectId,
                'day' => $today->toDateString(),
                'query' => 'a question five people asked',
                'visitor_hash' => random_bytes(32),
                'searches' => 1,
                'results_found' => 0,
                'zero_result_searches' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $rows = app(AnalyticsReports::class)->topQueries($projectId, $today->subDays(6), $today);

        $this->assertCount(1, $rows);
        $this->assertSame('a question five people asked', $rows[0]['query']);
        $this->assertSame($k, $rows[0]['searches']);
        $this->assertSame($k, $rows[0]['peak_daily_visitors']);
        $this->assertSame($k, $rows[0]['zero_result_searches']);
    }

    /**
     * 🛑 §17: "No GeoIP database ships in any image."
     *
     * §8.17.6 gives the reasons and they are licence reasons rather than size
     * ones: GeoLite2 requires an account and a licence key, caps at 30
     * downloads a day, forbids redistribution without written consent, and
     * requires destroying superseded databases within 30 days. A self-hosted
     * product that bundled one would be redistributing it on every pull.
     *
     * 🛑 Asserted over the build inputs rather than over a built image,
     * because a test that needed an image could not run in CI's unit job and
     * would therefore not run. The three things that could put a database in
     * an image are a dependency, a `COPY`/download in a Dockerfile, and a file
     * committed to the repository — so all three are checked.
     */
    public function test_no_geoip_database_ships_in_any_image(): void
    {
        $markers = ['geolite', 'geoip', 'maxmind', 'mmdb', 'dbip', 'ip2location'];

        /* 1. No dependency, direct or locked. */
        foreach (['composer.json', 'composer.lock', 'package.json', 'package-lock.json'] as $manifest) {
            $path = base_path($manifest);

            if (! is_file($path)) {
                continue;
            }

            $contents = strtolower((string) file_get_contents($path));

            foreach ($markers as $marker) {
                $this->assertStringNotContainsString($marker, $contents, $manifest.' pulls in '.$marker);
            }
        }

        /* 2. Nothing in an image definition fetches or copies one. */
        foreach ($this->buildInputs() as $file) {
            $contents = strtolower((string) file_get_contents($file));

            foreach ($markers as $marker) {
                $this->assertStringNotContainsString(
                    $marker,
                    $contents,
                    basename($file).' would put '.$marker.' in an image',
                );
            }
        }

        /* 3. And no database is committed where a COPY . could pick it up. */
        $this->assertSame([], $this->mmdbFiles(), 'a committed GeoIP database is shipped by any COPY');
    }

    /**
     * 🛑 §17: "Day-91 rows are purged by the scheduled job" — the job, not a
     * method.
     *
     * {@see RetentionTest} asserts the boundary arithmetic. This asserts the
     * criterion's other half: that the purge is actually **scheduled**, with a
     * UTC timezone. A correct purge nobody runs is the failure mode an
     * operator discovers from a subject-access request.
     */
    public function test_the_purge_is_scheduled_daily_in_utc(): void
    {
        $events = collect(app(Schedule::class)->events())
            ->filter(static fn ($event): bool => str_contains((string) $event->command, 'docup:analytics-retention'))
            ->values();

        $this->assertCount(1, $events, 'scheduled exactly once');

        $event = $events[0];

        $timezone = $event->timezone;

        $this->assertSame(
            'UTC',
            $timezone instanceof \DateTimeZone ? $timezone->getName() : (string) $timezone,
            '§8.17.4: the day boundary is UTC',
        );
        $this->assertSame('50 3 * * *', $event->expression, 'daily');
    }

    /** The retention the job uses is §8.17.4's 90 days, clamped to §20.3. */
    public function test_the_retention_in_force_is_ninety_days(): void
    {
        $this->assertSame(90, app(AnalyticsRetention::class)->retentionDays());
        $this->assertFalse(app(AnalyticsRetention::class)->clamped());
        $this->assertSame(760, AnalyticsRetention::MAX_DAYS, '§20.3: 25 months');
    }

    /* ------------------------------------------------------------------ */

    /**
     * Every scalar leaf of a nested configuration array, keyed by dotted name.
     *
     * @param  array<string, mixed>  $config
     * @return array<string, string>
     */
    private function leaves(array $config, string $prefix = ''): array
    {
        $leaves = [];

        foreach ($config as $key => $value) {
            $name = $prefix === '' ? (string) $key : $prefix.'.'.$key;

            if (is_array($value)) {
                $leaves += $this->leaves($value, $name);

                continue;
            }

            $leaves[$name] = is_scalar($value) ? (string) $value : '';
        }

        return $leaves;
    }

    /** @return list<string> */
    private function columnsOf(string $table): array
    {
        /** @var list<object{name: string}> $rows */
        $rows = DB::table('information_schema.columns')
            ->selectRaw('COLUMN_NAME AS `name`')
            ->where('TABLE_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', $table)
            ->orderBy('ORDINAL_POSITION')
            ->get()
            ->all();

        return array_map(static fn (object $row): string => strtolower((string) $row->name), $rows);
    }

    /** @return list<string> */
    private function uniqueKeyOf(string $table, string $index): array
    {
        /** @var list<object{name: string}> $rows */
        $rows = DB::table('information_schema.statistics')
            ->selectRaw('COLUMN_NAME AS `name`')
            ->where('TABLE_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', $table)
            ->where('INDEX_NAME', $index)
            ->orderBy('SEQ_IN_INDEX')
            ->get()
            ->all();

        return array_map(static fn (object $row): string => strtolower((string) $row->name), $rows);
    }

    /**
     * Every file that can put bytes into an image.
     *
     * @return list<string>
     */
    private function buildInputs(): array
    {
        $files = [];

        /*
         * deploy/ is where every Dockerfile and the scripts they copy live;
         * this read `docker/`, which does not exist, so no Dockerfile was
         * ever checked (RM-766, B50-2).
         */
        foreach (['deploy', '.'] as $directory) {
            foreach ((array) glob(base_path($directory).'/*') as $path) {
                if (is_string($path) && is_file($path) && $this->isBuildInput($path)) {
                    $files[] = $path;
                }
            }
        }

        $read = array_map(static fn (string $path): string => str_replace([base_path().DIRECTORY_SEPARATOR, '\\'], ['', '/'], $path), $files);

        foreach (['deploy/Dockerfile', 'deploy/Dockerfile.fpm'] as $image) {
            $this->assertContains($image, $read, 'the test did not read '.$image);
        }

        return $files;
    }

    private function isBuildInput(string $path): bool
    {
        $name = strtolower(basename($path));

        return str_contains($name, 'dockerfile')
            || str_starts_with($name, 'compose')
            || str_starts_with($name, 'docker-compose')
            // The entrypoints and setup scripts the Dockerfiles copy and run.
            || (str_contains($path, DIRECTORY_SEPARATOR.'deploy'.DIRECTORY_SEPARATOR) && str_ends_with($name, '.sh'));
    }

    /** @return list<string> */
    private function mmdbFiles(): array
    {
        $found = [];

        $tree = new \RecursiveIteratorIterator(
            new \RecursiveCallbackFilterIterator(
                new \RecursiveDirectoryIterator(base_path(), \FilesystemIterator::SKIP_DOTS),
                static function (\SplFileInfo $file): bool {
                    $name = $file->getFilename();

                    /* `vendor` is checked through composer.lock instead. */
                    return ! in_array($name, ['vendor', 'node_modules', '.git', 'storage'], true);
                },
            ),
        );

        foreach ($tree as $file) {
            if ($file instanceof \SplFileInfo && strtolower($file->getExtension()) === 'mmdb') {
                $found[] = $file->getPathname();
            }
        }

        return $found;
    }

    private function seedProject(): string
    {
        $context = app(OrganisationContext::class);
        $context->spanAllOrganisations();

        $organisation = Organisation::query()->create([
            'name' => 'Exit Co',
            'slug' => 'exit-'.bin2hex(random_bytes(4)),
        ]);

        $context->for($organisation->id);

        $project = Project::query()->create([
            'slug' => 'exit-'.bin2hex(random_bytes(3)),
            'name' => 'Exit Demo',
            'visibility' => 'public',
        ]);

        return (string) $project->getRawOriginal('id');
    }

    private function seedQuery(string $projectId, CarbonImmutable $day, string $query, int $visitors, int $searchesEach): void
    {
        for ($i = 0; $i < $visitors; $i++) {
            DB::table('search_queries')->insert([
                'id' => Uuid::v7(),
                'project_id' => $projectId,
                'day' => $day->toDateString(),
                'query' => $query,
                'visitor_hash' => hash('sha256', $query.':'.$i, true),
                'searches' => $searchesEach,
                'results_found' => 2,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    protected function setUp(): void
    {
        parent::setUp();

        DailySalt::flushMemo();
    }
}
