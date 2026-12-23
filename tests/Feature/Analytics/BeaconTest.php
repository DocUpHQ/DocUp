<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Analytics;

use App\Analytics\AnalyticsContract;
use App\Analytics\AnalyticsRefusal;
use App\Analytics\DailySalt;
use App\Analytics\VisitorHash;
use App\Artifacts\Publisher;
use App\Auth\OrganisationContext;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Serving\CachePolicy;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\ArchiveWriter;
use Tests\TestCase;

/**
 * 🛑 §8.17's beacon, as a reader's request reaches it.
 *
 * The unit tests in `tests/Unit/Analytics` cover truncation, redaction and the
 * referrer trim in isolation. This file covers the three things that only exist
 * once the endpoint is wired: the two switches, §8.17.6's reader filtering, and
 * the authorisation that stops the endpoint being an existence oracle.
 *
 * 🛑 The oracle test is the one that would be hardest to recover from. See
 * {@see self::test_the_beacon_is_not_an_existence_oracle_for_a_private_version}:
 * the endpoint takes the path as a parameter, so without the gate it would
 * answer "does this private version exist" to anybody who asked, one request at
 * a time, and §8.2.2's "404, never 403" would have been undone by a feature
 * that has nothing to do with access control.
 */
final class BeaconTest extends TestCase
{
    use DatabaseTransactions;

    /** A reader on one /24, so two calls are one visitor (§8.17.2). */
    private const string READER = '198.51.100.7';

    /** A second reader on a different /24. */
    private const string OTHER_READER = '203.0.113.9';

    private OrganisationContext $context;

    private Organisation $organisation;

    private Project $project;

    private ProjectVersion $version;

    private string $host;

    private string $fixtures;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('artifacts');
        Storage::fake('branding');
        Cache::flush();

        /*
         * 🛑 The installation switch is turned ON here, because every test
         * below is about what happens once an operator has accepted the
         * controller obligation. The OFF case — which is the default and is
         * §17's exit criterion — is asserted explicitly in
         * {@see self::test_nothing_is_recorded_while_the_installation_switch_is_off}
         * and in `ExitCriteriaTest`, so the default is never merely assumed.
         */
        config()->set('analytics.enabled', true);
        config()->set('analytics.consent.mode', 'required');

        /*
         * 🛑 The salt memo is cross-request by design and therefore
         * cross-TEST in one process. `DatabaseTransactions` rolls the row back
         * and the static would not notice, so the next test would hash with a
         * salt that is no longer stored anywhere — see
         * {@see DailySalt::flushMemo()}.
         */
        DailySalt::flushMemo();

        $this->fixtures = sys_get_temp_dir().'/docup-beacon-'.getmypid();

        if (! is_dir($this->fixtures)) {
            mkdir($this->fixtures, 0o755, true);
        }

        $this->context = app(OrganisationContext::class);
        $this->context->spanAllOrganisations();

        $slug = 'beacon-'.bin2hex(random_bytes(3));
        $this->host = $slug.'.'.$this->docsApex();

        $this->organisation = Organisation::query()->create([
            'name' => 'Beacon Co',
            'slug' => 'beacon-'.bin2hex(random_bytes(4)),
        ]);

        $this->context->for($this->organisation->id);

        $this->project = Project::query()->create([
            'slug' => $slug,
            'name' => 'Beacon Demo',
            'visibility' => 'public',
        ]);

        /*
         * forceFill, because the switch is deliberately NOT in the model's
         * #[Fillable] set: §8.17.1 makes it an administrative act with an audit
         * entry, so the only writer is {@see AnalyticsController::update()} and
         * mass assignment is not a route to it.
         */
        $this->project->forceFill(['analytics_enabled' => true])->save();

        $this->version = $this->makeVersion('v1', 'public');
        $this->project->forceFill(['default_version_id' => $this->version->id])->save();

        $this->mountOnADefaultSubdomain($slug);
        $this->publish($this->version);
    }

    protected function tearDown(): void
    {
        $this->context->forget();

        if (is_dir($this->fixtures)) {
            foreach ((array) glob($this->fixtures.'/*') as $file) {
                if (is_string($file)) {
                    @unlink($file);
                }
            }

            @rmdir($this->fixtures);
        }

        parent::tearDown();
    }

    /**
     * 🛑 §8.17.3's rollup shape: one row per (day, project, path, visitor),
     * with a counter.
     *
     * Two views from the same /24 are one visitor and two views. The assertion
     * is over both numbers because each catches a different mistake: one row
     * with `views = 1` means the upsert is replacing rather than incrementing,
     * and two rows mean the visitor hash is not stable within a day.
     */
    public function test_a_page_view_is_one_row_per_visitor_per_day_with_a_counter(): void
    {
        $first = $this->decisionFor('/en/v1/');
        $second = $this->decisionFor('/en/v1/');

        $this->assertSame(AnalyticsRefusal::Permitted, $first);
        $this->assertSame(AnalyticsRefusal::Permitted, $second, 'the second view is recorded as an increment');

        $rows = $this->pageViews();

        $this->assertCount(1, $rows, 'one visitor, one path, one day');
        $this->assertSame(2, (int) $rows[0]->views);
        $this->assertSame('/en/v1/', $rows[0]->path);
        $this->assertSame(32, strlen((string) $rows[0]->visitor_hash), 'HMAC-SHA256, raw');

        /*
         * 🛑 And the stored hash is NOT the address, in any spelling. Stated as
         * a test because "we hash it" is the kind of claim that survives a
         * refactor which quietly stopped being true.
         */
        foreach ([self::READER, '198.51.100.0', inet_pton(self::READER)] as $spelling) {
            $this->assertNotSame(
                (string) $spelling,
                (string) $rows[0]->visitor_hash,
                'the address itself is never a stored value',
            );
        }
    }

    /** Two networks are two visitors (§8.17.2's truncation, end to end). */
    public function test_two_networks_are_two_visitors(): void
    {
        $this->recordView('/en/v1/');
        $this->recordView('/en/v1/', ip: self::OTHER_READER);

        $this->assertCount(2, $this->pageViews());
    }

    /**
     * 🛑 §17's exit criterion: analytics is off on a fresh install, and the
     * installation switch cannot be overridden by a project.
     *
     * The project switch is ON in this test's fixture, which is the whole
     * point: §8.17.1's asymmetry runs one way, and a project admin cannot turn
     * measurement on for an installation whose operator has not.
     */
    public function test_nothing_is_recorded_while_the_installation_switch_is_off(): void
    {
        config()->set('analytics.enabled', false);

        $this->assertSame(AnalyticsRefusal::InstallationDisabled->value, $this->recordView('/en/v1/'));
        $this->assertSame([], $this->pageViews());
    }

    /** And the project switch, which is the half an operator delegates. */
    public function test_nothing_is_recorded_while_the_project_switch_is_off(): void
    {
        $this->project->forceFill(['analytics_enabled' => false])->save();
        Cache::flush();

        $this->assertSame(AnalyticsRefusal::ProjectDisabled->value, $this->recordView('/en/v1/'));
        $this->assertSame([], $this->pageViews());
    }

    /**
     * 🛑 §8.17.2's "free objection mechanism", as the two headers a browser
     * actually sends.
     *
     * There is deliberately no setting to disable this. The rejected
     * alternative — DocUp storing an opt-out — is incoherent: storing one
     * requires an identifier for the visitor, which is the thing the reader is
     * objecting to.
     */
    public function test_a_reader_who_objects_is_not_counted(): void
    {
        $this->assertSame(
            AnalyticsRefusal::ReaderObjected->value,
            $this->recordView('/en/v1/', headers: ['HTTP_SEC_GPC' => '1']),
        );

        $this->assertSame(
            AnalyticsRefusal::ReaderObjected->value,
            $this->recordView('/en/v1/', headers: ['HTTP_DNT' => '1']),
        );

        $this->assertSame([], $this->pageViews());
    }

    /**
     * 🛑 §8.17.6's "bot filtering", including the clients a device-detector
     * `Bot` lookup alone does not classify as bots.
     *
     * `curl` is in the list because it is the gap that was actually found:
     * device-detector reports HTTP libraries as a `Client\Library`, not as a
     * bot, so a filter built on the bot parser alone counted every `curl` loop
     * as a reader. An absent user agent counts as a bot for the same reason —
     * no browser omits one.
     */
    public function test_a_non_browser_client_is_not_a_reader(): void
    {
        foreach (['curl/8.5.0', 'python-requests/2.32.3', 'Go-http-client/2.0', 'Googlebot/2.1', ''] as $agent) {
            $this->assertSame(
                AnalyticsRefusal::NotAReader->value,
                $this->recordView('/en/v1/', headers: ['HTTP_USER_AGENT' => $agent]),
                $agent === '' ? 'an absent user agent is not a browser' : $agent.' is not a reader',
            );
        }

        $this->assertSame([], $this->pageViews());
    }

    /**
     * 🛑 The endpoint is not an existence oracle for a private version.
     *
     * The response to a private path and the response to a path that does not
     * exist at all must be indistinguishable: same status, same headers, same
     * body. If they differed in any observable way, an anonymous caller could
     * enumerate private version slugs one request at a time — and would not
     * need to be able to read a single byte of the documentation to do it.
     *
     * 🛑 Asserted as an equality of the whole observable response rather than
     * as "returns 204", because 204 is what the refused case returns too and
     * the bug this prevents is a *difference*, not a status.
     */
    public function test_the_beacon_is_not_an_existence_oracle_for_a_private_version(): void
    {
        /*
         * `restricted` is §12.3's "only a reader satisfying an explicit allow
         * rule", which is the version visibility an operator means by private
         * — and with no rule in place, an anonymous caller is refused.
         */
        $private = $this->makeVersion('secret-release', 'restricted');
        $this->publish($private);

        /*
         * §7's URL grammar, both times: `/{language}/{version}/`. A path that
         * is not in the grammar does not resolve for a reason that has nothing
         * to do with access, so comparing one of those against the private
         * version would have compared two unresolved paths and asserted
         * nothing.
         */
        $refused = $this->beacon('/en/secret-release/');
        $absent = $this->beacon('/en/no-such-version/');

        $this->assertSame(204, $refused->getStatusCode());
        $this->assertSame($absent->getStatusCode(), $refused->getStatusCode());

        $this->assertSame(
            $this->observable($absent),
            $this->observable($refused),
            'a refused private path and a path that does not exist are the same response',
        );

        /*
         * 🛑 And in particular the decision header is ABSENT on both. A
         * `project_disabled` on one and nothing on the other would be the
         * oracle, spelled out in a header added for the operator's benefit.
         */
        $this->assertFalse($refused->headers->has(AnalyticsContract::DECISION_HEADER));
        $this->assertSame([], $this->pageViews());

        /*
         * 🛑 And the comparison is not vacuous: a path this reader IS allowed
         * to read differs from both, so the equality above is a property of the
         * two refusals rather than of a beacon that never says anything.
         */
        $this->assertNotSame(
            $this->observable($refused),
            $this->observable($this->beacon('/en/v1/')),
            'an allowed page view is distinguishable, or the test above proves nothing',
        );
    }

    /**
     * 🛑 RM-620 (§9.3.5): a view of a page the published build does not hold
     * writes nothing, and answers as a refusal does. Every invented path
     * under a real version used to become its own row.
     */
    public function test_a_page_the_build_does_not_hold_is_not_recorded(): void
    {
        $invented = $this->beacon('/en/v1/invented-'.bin2hex(random_bytes(4)).'/');
        $refused = $this->beacon('/en/secret-release/');

        $this->assertSame($this->observable($refused), $this->observable($invented));
        $this->assertSame([], $this->pageViews(), '🛑 a page that does not exist was recorded');

        $this->beacon('/en/v1/other/');
        $this->assertCount(1, $this->pageViews(), 'the control: a page the build holds is recorded');
    }

    /**
     * 🛑 RM-670 (§8.17.1): a beacon another site makes the reader's browser
     * post is not recorded, nor one with no Sec-Fetch-Site at all. A form
     * post is a CORS simple request, so nothing else stops it.
     */
    public function test_a_beacon_from_another_site_is_not_recorded(): void
    {
        foreach (['cross-site', 'same-site', ''] as $site) {
            $response = $this->beacon('/en/v1/', headers: ['HTTP_SEC_FETCH_SITE' => $site]);

            $this->assertSame(204, $response->getStatusCode(), $site);
            $this->assertFalse($response->headers->has(AnalyticsContract::DECISION_HEADER), $site);
        }

        $this->assertSame([], $this->pageViews(), '🛑 another site recorded a view in a reader\'s name');

        $this->beacon('/en/v1/');
        $this->assertCount(1, $this->pageViews(), 'the control: the chrome\'s own beacon is recorded');
    }

    /**
     * An unknown event is refused before anything is resolved.
     *
     * 🛑 400 rather than a silent 204, and that is safe for exactly one
     * reason: it is decided before the host, the path or any project is looked
     * at, so it says something about the request's shape and nothing about any
     * project, version or reader. The decision header is absent for the same
     * reason — there is no decision about a reader to report.
     */
    public function test_an_unknown_event_is_refused_before_anything_is_resolved(): void
    {
        $response = $this->beacon('/en/v1/', event: 'exfiltrate');

        $this->assertSame(400, $response->getStatusCode());
        $this->assertFalse($response->headers->has(AnalyticsContract::DECISION_HEADER));
        $this->assertSame([], $this->pageViews());
    }

    /** An absent path is 400, not a page view attributed to the root. */
    public function test_an_absent_path_is_refused_rather_than_attributed_to_the_root(): void
    {
        $response = $this->send(['event' => AnalyticsContract::EVENT_VIEW]);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame([], $this->pageViews());
    }

    /**
     * 🛑 A non-canonical path is refused here, not normalised.
     *
     * §8.9.6's middleware ran against `/_/analytics` and not against this
     * parameter, so the check happens in the controller or the parameter is a
     * hole beside a locked door. Normalising instead would mean a traversal
     * attempt silently recorded as a view of the path it resolved to.
     */
    public function test_a_non_canonical_path_is_refused(): void
    {
        foreach (['/en/v1/../../etc/passwd', '/en//v1/', '/en/v1/./', 'en/v1/'] as $path) {
            $this->assertSame(400, $this->beacon($path)->getStatusCode(), $path);
        }

        $this->assertSame([], $this->pageViews());
    }

    /** The size cap is read from `Content-Length`, before the body is decoded. */
    public function test_an_oversized_body_is_refused(): void
    {
        $response = TestResponse::fromBaseResponse($this->app->handle(Request::create(
            'http://'.$this->host.AnalyticsContract::PATH,
            'POST',
            ['event' => AnalyticsContract::EVENT_VIEW, 'path' => '/en/v1/'],
            [],
            [],
            [
                'REMOTE_ADDR' => self::READER,
                'HTTP_USER_AGENT' => self::browser(),
                'CONTENT_LENGTH' => (string) (AnalyticsContract::MAX_BODY_BYTES + 1),
            ],
        )));

        $this->assertSame(413, $response->getStatusCode());
        $this->assertSame([], $this->pageViews());
    }

    /**
     * 🛑 §9.3.2: every beacon response is private and uncacheable, including
     * the ones that recorded nothing.
     *
     * This response is about one reader on one path. There is no circumstance
     * in which an intermediary may keep it, and a `public` directive on a 204
     * is the kind of thing nobody looks at twice.
     */
    public function test_every_response_is_private_and_uncacheable(): void
    {
        foreach ([$this->beacon('/en/v1/'), $this->beacon('/no-such/'), $this->beacon('/en/v1/', event: 'nope')] as $response) {
            $control = (string) $response->headers->get('Cache-Control');

            /*
             * 🛑 `private` present and `public` ABSENT is the §9.3.2
             * invariant CI enforces; `no-cache` is what
             * {@see CachePolicy::forAbsence()} adds, and it is asserted so a
             * change that made this response storable would have to come
             * through this test.
             */
            $this->assertStringContainsString('private', $control);
            $this->assertStringContainsString('no-store', $control);
            $this->assertStringNotContainsString('public', $control);
            $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        }
    }

    /**
     * §8.17.7's feedback: one opinion per visitor per page per day.
     *
     * A reader who clicks "No" and then "Yes" has one opinion, and it is the
     * second one. Forty clicks are still one row, which is what makes the
     * widget's disabled buttons a courtesy rather than the control.
     */
    public function test_feedback_is_one_opinion_per_visitor_per_page_per_day(): void
    {
        $this->assertSame(
            AnalyticsRefusal::Permitted->value,
            $this->feedback('/en/v1/', helpful: false),
        );

        $this->assertSame(
            AnalyticsRefusal::Permitted->value,
            $this->feedback('/en/v1/', helpful: true),
        );

        $rows = DB::table('page_feedback')->where('project_id', $this->projectId())->get()->all();

        $this->assertCount(1, $rows, 'one visitor, one path, one day, one opinion');
        $this->assertSame(1, (int) $rows[0]->helpful, 'the later answer wins');
    }

    /**
     * 🛑 A rollup row's timestamps carry the day, not the moment.
     *
     * The migration says the view counter exists "so there is no per-request
     * trail to reconstruct an order of visits from", and `timestamps()` held
     * request times, which put the trail back. The row is keyed by (day,
     * project, path, visitor), so `created_at` was when this visitor first
     * opened this page and `updated_at` when they last did - two columns that,
     * compared across one visitor's rows for a day, order their visits to the
     * minute.
     *
     * Asserted against midnight of the row's own `day` rather than against a
     * frozen clock, so the test states the property ("no sub-day precision is
     * stored") instead of a time this test happened to run at.
     */
    public function test_a_rollup_row_stores_no_time_of_day(): void
    {
        $this->recordView('/en/v1/');
        $this->recordView('/en/v1/other/');

        $rows = $this->pageViews();

        $this->assertCount(2, $rows, 'two paths, two rows, one visitor');

        foreach ($rows as $row) {
            $midnight = (string) $row->day.' 00:00:00';

            $this->assertSame(
                $midnight,
                (string) $row->created_at,
                'created_at must not say when in the day the visit happened',
            );

            $this->assertSame(
                $midnight,
                (string) $row->updated_at,
                'nor updated_at, which would mark the LAST visit of the day',
            );
        }
    }

    /**
     * 🛑 The visitor hash cannot be re-derived from the row by somebody who
     * knows the address, because the salt is not in the row.
     *
     * The test recomputes the hash with the salt the installation holds — which
     * is the one derivation that IS possible — and then asserts that the same
     * address under a different salt gives a different hash. That is the
     * property §8.17.3's rotation depends on: once the salt is destroyed, the
     * link is not recoverable from anything that remains.
     */
    public function test_the_hash_is_salted_so_a_destroyed_salt_cannot_be_recovered_from(): void
    {
        $this->recordView('/en/v1/');

        $stored = (string) $this->pageViews()[0]->visitor_hash;

        $truncated = VisitorHash::truncate(self::READER);
        $this->assertIsString($truncated);

        $salt = DB::table('analytics_salts')->value('salt');
        $this->assertIsString($salt);

        $this->assertSame(
            hash_hmac('sha256', $this->projectId()."\0".$truncated, $salt, true),
            $stored,
            'the stored hash is HMAC(salt, project id + truncated address)',
        );

        /*
         * 🛑 The project id is IN the input, and this is the assertion that
         * says so. The first version hashed the address alone, so one reader
         * produced identical bytes in every project on the installation - and
         * the rows carry `project_id` beside the hash, so anybody who could
         * read the table could join on it and learn which projects one visitor
         * bucket had read. The operator-facing page promises that cannot be
         * done.
         */
        $this->assertNotSame(
            hash_hmac('sha256', $truncated, $salt, true),
            $stored,
            'the address alone must not be the HMAC input, or every project shares one identity',
        );

        $this->assertNotSame(
            hash_hmac('sha256', Uuid::v7()."\0".$truncated, $salt, true),
            $stored,
            'and a different project gives this reader a different identity',
        );

        $this->assertNotSame(
            hash_hmac('sha256', $truncated, random_bytes(32), true),
            $stored,
            'and a different salt gives a different hash, which is why rotation works',
        );
    }

    /* ------------------------------------------------------------------ */

    /**
     * Post a view and return the decision the endpoint reported.
     *
     * @param  array<string, string>  $headers
     */
    private function recordView(string $path, string $ip = self::READER, array $headers = []): string
    {
        return (string) $this->beacon($path, ip: $ip, headers: $headers)
            ->headers->get(AnalyticsContract::DECISION_HEADER, '');
    }

    /**
     * The decision as the enum case it names.
     *
     * Parsed back from the header rather than compared as a string, so a
     * value this suite does not know about fails here instead of comparing
     * unequal to everything.
     */
    private function decisionFor(string $path): AnalyticsRefusal
    {
        $header = $this->recordView($path);
        $decision = AnalyticsRefusal::tryFrom($header);

        $this->assertInstanceOf(AnalyticsRefusal::class, $decision, 'unknown decision: '.$header);

        return $decision;
    }

    /** Post a feedback answer and return the decision. */
    private function feedback(string $path, bool $helpful): string
    {
        return (string) $this->beacon($path, event: AnalyticsContract::EVENT_FEEDBACK, extra: ['helpful' => $helpful])
            ->headers->get(AnalyticsContract::DECISION_HEADER, '');
    }

    /**
     * @param  array<string, string>  $headers
     * @param  array<string, mixed>  $extra
     */
    private function beacon(
        string $path,
        string $event = AnalyticsContract::EVENT_VIEW,
        string $ip = self::READER,
        array $headers = [],
        array $extra = [],
    ): Response {
        return $this->send(['event' => $event, 'path' => $path, ...$extra], $ip, $headers);
    }

    /**
     * @param  array<string, mixed>  $body
     * @param  array<string, string>  $headers
     */
    private function send(array $body, string $ip = self::READER, array $headers = []): Response
    {
        return $this->app->handle(Request::create(
            'http://'.$this->host.AnalyticsContract::PATH,
            'POST',
            $body,
            [],
            [],
            // The chrome's own beacon is same-origin; a test that needs otherwise overrides it.
            ['REMOTE_ADDR' => $ip, 'HTTP_USER_AGENT' => self::browser(), 'HTTP_SEC_FETCH_SITE' => 'same-origin', ...$headers],
        ));
    }

    /**
     * What a caller can observe about a response, for the oracle comparison.
     *
     * 🛑 `Date` is excluded because it is a clock and not a signal. Every other
     * header is compared, so a difference deliberately fails this test rather
     * than being filtered out of it.
     *
     * @return array<string, mixed>
     */
    private function observable(Response $response): array
    {
        $headers = $response->headers->all();

        unset($headers['date']);

        return ['status' => $response->getStatusCode(), 'body' => $response->getContent(), 'headers' => $headers];
    }

    /**
     * @return list<object{
     *     path: string,
     *     visitor_hash: string,
     *     views: int|string,
     *     day: string,
     *     created_at: string,
     *     updated_at: string,
     * }>
     */
    private function pageViews(): array
    {
        /** @var list<object{
         *     path: string,
         *     visitor_hash: string,
         *     views: int|string,
         *     day: string,
         *     created_at: string,
         *     updated_at: string,
         * }> $rows */
        $rows = array_values(
            DB::table('page_views')
                ->where('project_id', $this->projectId())
                ->orderBy('path')
                ->get()
                ->all()
        );

        return $rows;
    }

    private function projectId(): string
    {
        return (string) $this->project->getRawOriginal('id');
    }

    /** A real browser's user agent, so §8.17.6 does not discard the request. */
    private static function browser(): string
    {
        return 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';
    }

    private function makeVersion(string $slug, string $visibility): ProjectVersion
    {
        $version = new ProjectVersion;

        $version->forceFill([
            'organisation_id' => $this->organisation->id,
            'project_id' => $this->project->id,
            'slug' => $slug,
            'kind' => 'release',
            'language' => 'en',
            'visibility' => $visibility,
            'ref_name' => $slug,
            'ref_kind' => 'tag',
        ])->save();

        return $version;
    }

    private function publish(ProjectVersion $version): void
    {
        $writer = new ArchiveWriter;
        $writer->add('html/index.html', '<!doctype html><html lang="en"><head></head><body><h1>Page</h1></body></html>');
        $writer->add('html/other/index.html', '<!doctype html><html lang="en"><head></head><body><h1>Other</h1></body></html>');

        $archive = $writer->toTarGz($this->fixtures.'/'.bin2hex(random_bytes(4)).'.tar.gz');

        $this->context->for($this->organisation->id);

        /** @var Publisher $publisher */
        $publisher = app(Publisher::class);
        $publisher->publishUpload($version, $archive);
        $version->refresh();

        $this->context->forget();
        $this->context->for($this->organisation->id);
    }

    private function docsApex(): string
    {
        $apex = config('docup.origins.docs');

        return is_string($apex) && $apex !== '' ? $apex : 'docup-docs.test';
    }

    private function mountOnADefaultSubdomain(string $slug): void
    {
        $domainId = Uuid::v7();

        DB::table('domains')->insert([
            'id' => $domainId,
            'organisation_id' => $this->organisation->id,
            'host' => $slug.'.'.$this->docsApex(),
            'kind' => 'default_subdomain',
            'state' => 'active',
            'verified_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('domain_mounts')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'domain_id' => $domainId,
            'project_id' => $this->project->id,
            'path_prefix' => '',
            'mode' => 'canonical',
            'mount_exposure' => 'inherit',
            'position' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
