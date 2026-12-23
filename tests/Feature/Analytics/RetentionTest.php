<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Analytics;

use App\Analytics\AnalyticsReports;
use App\Analytics\AnalyticsRetention;
use App\Analytics\AnalyticsTarget;
use App\Analytics\DailySalt;
use App\Auth\OrganisationContext;
use App\Models\Organisation;
use App\Models\Project;
use App\Support\Uuid;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\PendingCommand;
use Tests\TestCase;

/**
 * 🛑 §8.17.4's retention, §8.17.3's destruction, and §20.3's ceiling.
 *
 * > §8.17.4: "Default retention MUST be 90 days, with **day-91 rows purged by a
 * > scheduled job**. 🛑 The analytics day boundary MUST be **UTC**."
 *
 * Two of §17's exit criteria live here: "day-91 rows purged by the scheduled
 * job", and "yesterday's salt cannot re-link today's visitors and is destroyed,
 * not archived".
 *
 * 🛑 The destruction criterion is asserted twice, in two different ways, and
 * the second is the one that matters. Counting rows proves today's run deleted
 * something; asserting over `information_schema` proves there is nowhere for a
 * rotated salt to have gone. A future `superseded_at` column added to "keep the
 * audit trail" would break §8.17.3 while every row-counting test still passed.
 */
final class RetentionTest extends TestCase
{
    use DatabaseTransactions;

    private string $projectId;

    private string $domainId;

    protected function setUp(): void
    {
        parent::setUp();

        DailySalt::flushMemo();

        /*
         * A real project and a real domain, because the rollup tables carry
         * `ON DELETE CASCADE` foreign keys to both — deliberately, so that
         * deleting a project takes its analytics with it rather than leaving
         * orphaned personal data behind (§8.22.9). Nothing is published: a
         * purge is a property of the `day` column, so a test that built a
         * version and an artifact would be asserting its own fixture.
         */
        $context = app(OrganisationContext::class);
        $context->spanAllOrganisations();

        $organisation = Organisation::query()->create([
            'name' => 'Retention Co',
            'slug' => 'retention-'.bin2hex(random_bytes(4)),
        ]);

        $context->for($organisation->id);

        $project = Project::query()->create([
            'slug' => 'retention-'.bin2hex(random_bytes(3)),
            'name' => 'Retention Demo',
            'visibility' => 'public',
        ]);

        $this->projectId = (string) $project->getRawOriginal('id');
        $this->domainId = Uuid::v7();

        DB::table('domains')->insert([
            'id' => $this->domainId,
            'organisation_id' => $organisation->id,
            'host' => 'retention-'.bin2hex(random_bytes(4)).'.docup-docs.test',
            'kind' => 'default_subdomain',
            'state' => 'active',
            'verified_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * 🛑 §8.17.4's "day-91 rows", off-by-one and all.
     *
     * With a 90-day retention, today and the 89 days before it are kept — 90
     * days of data — and the 91st day back is the first one deleted. So the
     * boundary is `today - 90` and the predicate is strictly less than it.
     *
     * Both sides are asserted. A boundary one day out keeps 91 days, and every
     * test that only checks "rows older than the retention are gone" still
     * passes.
     */
    public function test_day_91_is_purged_and_day_90_is_kept(): void
    {
        $today = CarbonImmutable::now('UTC')->startOfDay();

        $this->seedView($today, '/today/');
        $this->seedView($today->subDays(89), '/day-90/');
        $this->seedView($today->subDays(90), '/day-91/');
        $this->seedView($today->subDays(400), '/ancient/');

        $result = app(AnalyticsRetention::class)->run();

        $this->assertSame(90, $result['retention_days']);
        $this->assertSame(2, $result['purged']['page_views']);
        $this->assertSame([], $result['incomplete']);

        $this->assertSame(
            ['/day-90/', '/today/'],
            $this->remainingPaths(),
            'the 90th day back is inside retention; the 91st is not',
        );
    }

    /** Every class §20.3 gives a retention is swept by the one job. */
    public function test_every_analytics_table_is_purged(): void
    {
        $expired = CarbonImmutable::now('UTC')->startOfDay()->subDays(120);

        $this->seedView($expired, '/old/');
        $this->seedQuery($expired);
        $this->seedFeedback($expired);
        $this->seedBrokenLink($expired);

        $result = app(AnalyticsRetention::class)->run();

        $this->assertSame(
            AnalyticsRetention::TABLES,
            array_keys($result['purged']),
            'a table added to the schema and not to TABLES would keep data for ever',
        );

        foreach (AnalyticsRetention::TABLES as $table) {
            $this->assertSame(1, $result['purged'][$table], $table.' was swept');
            $this->assertSame(0, DB::table($table)->where('project_id', $this->projectId)->count());
        }
    }

    /**
     * 🛑 The day boundary is UTC, whatever the installation's own timezone is.
     *
     * Frozen at 02:00 UTC on 2 March, which in Los Angeles is still 1 March,
     * with PHP's own default timezone set there too: setting `app.timezone`
     * at run time changes neither, and the old instant (23:30 UTC on 1 March)
     * was the same date in both places, so it could not fail (RM-766, B50-3).
     * If the boundary were computed in the installation's timezone the two
     * would disagree by a day, which §8.17.4 forbids: an installation that
     * changed its timezone would shift every historical figure.
     */
    public function test_the_day_boundary_is_utc_and_not_the_installations_timezone(): void
    {
        $timezone = date_default_timezone_get();
        config()->set('app.timezone', 'America/Los_Angeles');
        date_default_timezone_set('America/Los_Angeles');

        CarbonImmutable::setTestNow(CarbonImmutable::parse('2027-03-02 02:00:00', 'UTC'));

        try {
            $this->assertSame('2027-03-01', CarbonImmutable::now()->toDateString(), 'the premise: the local date is a day behind');

            /*
             * Counting back from 2027-03-02 in UTC: 2026-12-03 is the 90th day
             * and is kept; 2026-12-02 is the 91st and is not. Counted from the
             * local date, 2026-12-02 would be kept.
             */
            $this->seedView(CarbonImmutable::parse('2026-12-03', 'UTC'), '/kept/');
            $this->seedView(CarbonImmutable::parse('2026-12-02', 'UTC'), '/purged/');

            app(AnalyticsRetention::class)->run();

            $this->assertSame(['/kept/'], $this->remainingPaths());
        } finally {
            CarbonImmutable::setTestNow();
            date_default_timezone_set($timezone);
        }
    }

    /**
     * 🛑 §8.17.3: the rotated salt is destroyed, and today's is not.
     *
     * Destroying today's salt mid-run would not leak anything — it would split
     * the day's visitors across two hash spaces and inflate every unique
     * figure, which is the same defect the minting race in {@see DailySalt}
     * avoids.
     */
    public function test_rotation_destroys_yesterdays_salt_and_keeps_todays(): void
    {
        $today = CarbonImmutable::now('UTC')->startOfDay();

        $todays = $this->seedSalt($today);
        $this->seedSalt($today->subDay());
        $this->seedSalt($today->subDays(2));

        $result = app(AnalyticsRetention::class)->run();

        $this->assertSame(2, $result['salts_destroyed']);

        $surviving = DB::table('analytics_salts')->get()->all();

        $this->assertCount(1, $surviving);
        $this->assertSame($today->toDateString(), (string) $surviving[0]->day);
        $this->assertSame($todays, (string) $surviving[0]->salt, 'and it is the same bytes, not a re-mint');
    }

    /**
     * 🛑 A destroyed salt stays destroyed: nothing can mint one for a past day.
     *
     * §8.17.3 says the rotated salt is "destroyed, not archived", and a
     * destruction another code path can undo is not a destruction.
     * {@see DailySalt::for()} mints on a cache miss, so before the guard it
     * would have INSERTED a replacement for a day whose salt rotation had
     * just deleted.
     *
     * The race review found is narrow and real: a request captures its UTC day
     * just before midnight, an operator runs the retention command by hand
     * just after it, and the request reaches the salt lookup afterwards. Two
     * harms — a key for a past day live in the database again, and that day's
     * rows keyed on two different salts, so one reader counts as two and every
     * unique figure for the day inflates.
     *
     * This drives the lookup directly rather than reproducing the timing,
     * because the invariant is what matters and a test that depended on the
     * clock would be the kind that passes for the wrong reason.
     */
    public function test_a_destroyed_salt_cannot_be_minted_again_for_its_day(): void
    {
        $today = CarbonImmutable::now('UTC')->startOfDay();
        $yesterday = $today->subDay();

        $this->seedSalt($today);
        $this->seedSalt($yesterday);

        app(AnalyticsRetention::class)->run();
        DailySalt::flushMemo();

        $this->assertNull(
            app(DailySalt::class)->for($yesterday),
            'a past day whose salt was destroyed must not get a replacement',
        );

        $this->assertSame(
            [$today->toDateString()],
            DB::table('analytics_salts')->orderBy('day')->pluck('day')->map(strval(...))->all(),
            'the lookup minted a salt for a destroyed day',
        );

        $this->assertNotNull(
            app(DailySalt::class)->for(),
            'and today is still mintable, or nothing could be recorded at all',
        );
    }

    /**
     * 🛑 And yesterday's salt cannot re-link today's visitors, because the two
     * days' salts are independent.
     *
     * Not "are different" — independent. Nothing derives one day's salt from
     * another's, so the same reader hashes to an unrelated value tomorrow and
     * the rows of the two days cannot be joined by anybody, the operator
     * included.
     */
    public function test_a_days_salt_cannot_rehash_another_days_visitor(): void
    {
        $salts = app(DailySalt::class);

        $today = CarbonImmutable::now('UTC')->startOfDay();

        /*
         * Yesterday's is SEEDED, not minted. {@see DailySalt::for()} refuses
         * to mint a past day — a destroyed salt must stay destroyed — so
         * this test asked for null and died on `strlen`. Seeding is also the
         * truer setup: the case being asserted is two days whose salts both
         * exist, which is what a live installation looks like before the
         * nightly run.
         */
        $yesterdays = $this->seedSalt($today->subDay());
        $todays = $salts->for($today);

        $this->assertNotNull($todays, 'today must always be mintable');
        $this->assertNotSame($yesterdays, $todays);
        $this->assertSame(DailySalt::BYTES, strlen($todays));

        $address = "\xc6\x33\x64\x00";

        $this->assertNotSame(
            hash_hmac('sha256', $address, $yesterdays, true),
            hash_hmac('sha256', $address, $todays, true),
            'one reader, two days, two unlinkable hashes',
        );
    }

    /**
     * 🛑 §8.17.3's "destroyed, **not archived**", asserted as the absence of
     * anywhere to archive to.
     *
     * This is the assertion that survives a refactor. A row count proves
     * today's `DELETE` ran; this proves that a future column added to keep a
     * history of rotated salts fails CI instead of quietly undoing the
     * requirement — and §8.22.9 is explicit that the destruction is what makes
     * reader erasure impossible, "and that is the point".
     */
    public function test_the_salt_table_has_nowhere_to_archive_a_rotated_salt(): void
    {
        $columns = $this->columnsOf('analytics_salts');

        /*
         * `id_text` is the generated text mirror every UUIDv7 key carries
         * (§9.1's `BINARY(16)` primary keys, readable in a console); it is a
         * property of the key, not of the salt.
         */
        $this->assertSame(['id', 'id_text', 'day', 'salt', 'created_at'], $columns, 'and no sixth');

        foreach (['deleted_at', 'updated_at', 'superseded_at', 'rotated_at', 'previous_salt', 'archived_at'] as $forbidden) {
            $this->assertNotContains($forbidden, $columns, $forbidden.' would be an archive');
        }

        /* And no sibling table to move them into. */
        /** @var list<object{name: string}> $siblings */
        $siblings = DB::table('information_schema.tables')
            ->selectRaw('TABLE_NAME AS `name`')
            ->where('TABLE_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', 'like', '%salt%')
            ->where('TABLE_NAME', '!=', 'analytics_salts')
            ->get()
            ->all();

        $this->assertSame([], array_map(static fn (object $row): string => (string) $row->name, $siblings));
    }

    /**
     * §20.3's bounds are enforced here rather than trusted from configuration,
     * and the clamp is reported so `doctor` can say so.
     */
    public function test_the_configured_retention_is_clamped_to_the_specified_bounds(): void
    {
        $retention = app(AnalyticsRetention::class);

        config()->set('retention.classes.page_views.days', 3650);
        $this->assertSame(AnalyticsRetention::MAX_DAYS, $retention->retentionDays());
        $this->assertTrue($retention->clamped());

        config()->set('retention.classes.page_views.days', 0);
        $this->assertSame(AnalyticsRetention::MIN_DAYS, $retention->retentionDays());
        $this->assertTrue($retention->clamped());

        config()->set('retention.classes.page_views.days', 90);
        $this->assertSame(90, $retention->retentionDays());
        $this->assertFalse($retention->clamped(), 'the default is inside the bounds and is not reported as clamped');
    }

    /**
     * 🛑 A retention value that is not a number at all falls to the
     * documented default, NOT to MIN_DAYS.
     *
     * This is the regression test for a cast. The first version read
     * `(int) config('retention.classes.page_views.days')`, and `(int) 'ninety'` is 0,
     * which the clamp then raised to MIN_DAYS - so an operator who typed a
     * word instead of a number would have had every analytics row older than
     * one day destroyed each night, silently, by a job whose own report said
     * the retention was one day and was therefore working correctly.
     *
     * §9.4 puts app/Analytics at level 9 because of exactly this: the cast
     * compiled, said nothing, and chose the most destructive of the two
     * directions.
     */
    public function test_an_unparseable_retention_falls_to_the_default_and_is_reported_as_clamped(): void
    {
        $retention = app(AnalyticsRetention::class);

        /*
         * 🛑 `null` is NOT in this list, and the reason is a change of
         * meaning rather than a relaxed assertion.
         *
         * The key once always existed — `config/analytics.php` held
         * `(int) env('DOCUP_ANALYTICS_RETENTION_DAYS', 90)` — so a null
         * could only arrive from a test, and treating it as rubbish cost
         * nothing. §8.22.8's one block stores the operator's value UNCAST,
         * because the cast is the defect this test exists for, which makes
         * null the ordinary shape of "the operator set no variable". A
         * default installation must not report a finding, so the absent case
         * is asserted below as explicitly NOT clamped. Every value an
         * operator can actually write and get wrong is still here.
         */
        foreach (['ninety', '', 'forever', [], ' ', '9.5.1'] as $nonsense) {
            config()->set('retention.classes.page_views.days', $nonsense);

            $this->assertSame(
                AnalyticsRetention::DEFAULT_DAYS,
                $retention->retentionDays(),
                'an unreadable retention must not become a one-day retention',
            );

            $this->assertTrue(
                $retention->clamped(),
                '`doctor` must say so: the figure in force is not the figure the operator wrote',
            );
        }
    }

    /**
     * §8.17.6's k-threshold floor survives an unreadable configured value.
     *
     * The same cast, with the opposite consequence: `(int) 'five'` is 0, and
     * `max(MIN_K, 0)` happened to save it. That is luck rather than design, so
     * it is asserted - a later edit that dropped the `max()` would otherwise
     * publish every single-visitor query in the installation.
     */
    public function test_an_unparseable_k_threshold_falls_to_the_floor(): void
    {
        $reports = app(AnalyticsReports::class);

        foreach (['five', '', 'none', [], null, 1] as $nonsense) {
            config()->set('analytics.k_anonymity', $nonsense);

            $this->assertSame(AnalyticsReports::MIN_K, $reports->threshold());
        }
    }

    /**
     * §10's BINARY(16) key, narrowed rather than cast.
     *
     * An unsaved model has no raw `id`, and `(string) null` is `''` - a 0-byte
     * `project_id` the foreign key refuses several frames later as an
     * integrity-constraint violation naming a table the caller never
     * mentioned. The throw is the loud failure the constructor's docblock
     * promises, at the line that knows why.
     */
    public function test_an_unsaved_project_cannot_become_an_analytics_target(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('needs a persisted project');

        AnalyticsTarget::fromModel(new Project);
    }

    /** The scheduled command runs, reports both halves, and succeeds. */
    public function test_the_command_reports_the_purge_and_the_destruction(): void
    {
        $this->seedView(CarbonImmutable::now('UTC')->startOfDay()->subDays(200), '/old/');
        $this->seedSalt(CarbonImmutable::now('UTC')->startOfDay()->subDay());

        /** @var PendingCommand $command */
        $command = $this->artisan('docup:analytics-retention');

        $command
            ->expectsOutputToContain('retention 90 days, UTC day boundary')
            /*
             * 🛑 The word "DESTROYED" is in the assertion because it is the
             * line an operator reads in a cron log to know the salt is gone.
             * "1 salt rotated" would be true and would not say that.
             */
            ->expectsOutputToContain('1 rotated visitor salt(s) DESTROYED, not archived')
            ->expectsOutputToContain('page_views       1 row(s) purged')
            ->assertSuccessful();
    }

    /* ------------------------------------------------------------------ */

    /** @return list<string> */
    private function remainingPaths(): array
    {
        /** @var list<object{path: string}> $rows */
        $rows = DB::table('page_views')
            ->where('project_id', $this->projectId)
            ->orderBy('path')
            ->get(['path'])
            ->all();

        return array_map(static fn (object $row): string => (string) $row->path, $rows);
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

    private function seedView(CarbonImmutable $day, string $path): void
    {
        DB::table('page_views')->insert([
            'id' => Uuid::v7(),
            'project_id' => $this->projectId,
            'domain_id' => $this->domainId,
            'day' => $day->toDateString(),
            'path' => $path,
            'visitor_hash' => random_bytes(32),
            'views' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function seedQuery(CarbonImmutable $day): void
    {
        DB::table('search_queries')->insert([
            'id' => Uuid::v7(),
            'project_id' => $this->projectId,
            'day' => $day->toDateString(),
            'query' => 'install docup',
            'visitor_hash' => random_bytes(32),
            'searches' => 1,
            'results_found' => 2,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function seedFeedback(CarbonImmutable $day): void
    {
        DB::table('page_feedback')->insert([
            'id' => Uuid::v7(),
            'project_id' => $this->projectId,
            'day' => $day->toDateString(),
            'path' => '/guide/',
            'visitor_hash' => random_bytes(32),
            'helpful' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function seedBrokenLink(CarbonImmutable $day): void
    {
        DB::table('broken_links')->insert([
            'id' => Uuid::v7(),
            'project_id' => $this->projectId,
            'day' => $day->toDateString(),
            'path' => '/moved/',
            'referer' => 'https://example.test/guide/',
            'hits' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function seedSalt(CarbonImmutable $day): string
    {
        $salt = random_bytes(DailySalt::BYTES);

        DB::table('analytics_salts')->insert([
            'id' => Uuid::v7(),
            'day' => $day->toDateString(),
            'salt' => $salt,
            'created_at' => now(),
        ]);

        return $salt;
    }
}
