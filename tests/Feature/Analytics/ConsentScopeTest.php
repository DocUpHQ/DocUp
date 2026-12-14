<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Analytics;

use App\Analytics\AnalyticsContract;
use App\Analytics\AnalyticsGate;
use App\Analytics\AnalyticsTarget;
use App\Analytics\BotFilter;
use App\Analytics\ConsentEvidence;
use App\Analytics\DailySalt;
use App\Analytics\VisitorHash;
use App\Auth\OrganisationContext;
use App\Http\Controllers\Serving\SearchController;
use App\Metrics\SwallowedErrors;
use App\Metrics\SwallowSite;
use App\Models\Project;
use App\Search\Indexer;
use App\Search\SearchContract;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\CommitsSearchDocuments;
use Tests\Support\SearchFixture;
use Tests\TestCase;

/**
 * 🛑 §8.17.1's amended scope: what `DOCUP_ANALYTICS_CONSENT_MODE=required`
 * governs, asserted on the one write that used to sit outside it.
 *
 * > §8.17.1 (amended 2026-12-06): "`required` MUST gate **every
 * > visitor-linked write** … A request that exists only to measure asserts
 * > consent by arriving; a request the reader would have made anyway MUST
 * > carry the assertion explicitly. A search MUST still be answered in full
 * > when no assertion is present."
 *
 * Before this amendment `search_queries` was written whenever both analytics
 * switches were on and the reader was neither a bot nor objecting — carrying
 * the same daily `visitor_hash` as a page view, with no consent consulted.
 * The lawful basis was therefore decided by which transport happened to carry
 * the request, which is the same move as deciding it by whether a cookie was
 * involved, and §8.17.1 exists to forbid that move.
 *
 * ## 🛑 Why every assertion here goes through the real HTTP pipeline
 *
 * The thing being asserted is a property of a *request*: a reader searching
 * with no consent must get the same answer and leave no trace. A test that
 * called {@see AnalyticsGate} directly would prove the gate refuses and would
 * say nothing about whether the search still answered — which is the half an
 * operator cannot afford to have wrong, because a consent mode that quietly
 * withheld search results would be a worse defect than the one this fixes.
 *
 * The one exception is {@see self::test_an_unrecognised_consent_mode_is_treated_as_required()},
 * which asks the gate directly: the question there is about a config value, and
 * running it through a fixture would add a hundred lines of setup to assert one
 * comparison.
 */
final class ConsentScopeTest extends TestCase
{
    /**
     * 🛑 Not `DatabaseTransactions`: InnoDB FULLTEXT indexes are written at
     * **commit**, so inside a wrapping transaction every indexed document is
     * invisible to `MATCH … AGAINST` while being perfectly visible to a
     * `SELECT`. A search that matches nothing records nothing, and every
     * assertion below would pass for the wrong reason. The trait says it at
     * length.
     */
    use CommitsSearchDocuments;

    /** A browser-shaped user agent; {@see BotFilter} discards everything else. */
    private const string BROWSER = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 '
        .'(KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';

    private OrganisationContext $context;

    private SearchFixture $fixture;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('artifacts');
        Cache::flush();

        $this->context = app(OrganisationContext::class);
        $this->fixture = $this->searchFixture('consent');

        /*
         * Both of §8.17.1's switches on, which is the only state in which this
         * file's question is even askable: with either one off the gate refuses
         * before it reaches consent, and every assertion would pass vacuously.
         *
         * `forceFill`, because the project switch is deliberately absent from
         * the model's fillable set — §8.17.1 makes it an administrative act
         * with an audit entry, so mass assignment is not a route to it.
         */
        config()->set('analytics.enabled', true);
        config()->set('analytics.consent.mode', 'required');
        config()->set('analytics.consent.signal', 'docupAnalyticsConsent');

        $this->fixture->project->forceFill(['analytics_enabled' => true])->save();

        $version = $this->fixture->version('v1');
        $this->fixture->publish($version, $this->page('deadlock'));
        $this->fixture->channels(default: $version, stable: $version, latest: $version);

        app(Indexer::class)->indexProject($this->fixture->project);

        $this->context->forget();
    }

    /**
     * 🛑 Every analytics row this file wrote has to be deleted by hand.
     *
     * This test commits — {@see CommitsSearchDocuments} explains why FULLTEXT
     * leaves it no choice — so unlike every other file in this directory
     * nothing here is rolled back. Two tables outlive it and one of them is
     * not scoped to a project:
     *
     * - `search_queries`, scoped to this fixture's project, because another
     *   test's rows are none of this file's business.
     * - 🛑 `analytics_salts`, **unscoped**, because §8.17.3 gives it one row
     *   per UTC day for the whole installation and there is nothing to scope
     *   by. Recording one search mints today's salt; left behind, it is a
     *   committed row for today that the next transactional test to insert its
     *   own salt for today collides with — which is exactly how this was found,
     *   as two `RetentionTest` failures in a file this change never touched.
     *
     * The memo goes with it. {@see DailySalt} caches the salt in the process,
     * so deleting the row without flushing would leave a later test in this
     * process hashing against a salt the database no longer has.
     */
    protected function tearDown(): void
    {
        DB::table('search_queries')
            ->where('project_id', (string) $this->fixture->project->getRawOriginal('id'))
            ->delete();

        DB::table('analytics_salts')->delete();
        DailySalt::flushMemo();

        $this->cleanUpCommittedSearchData();

        Request::setTrustedProxies([], 0);

        parent::tearDown();
    }

    // ------------------------------------------------------------------- 1

    /**
     * The control: a search that asserts consent is recorded.
     *
     * 🛑 First, and not merely for tidiness. Every other assertion in this file
     * is that a row is **absent**, and an absent row is also what a broken
     * fixture produces — an unindexed project, an uncommitted FULLTEXT index, a
     * bot-shaped user agent, a project switch that never took. This case fails
     * loudly in all of those, so the negatives below mean what they say.
     */
    public function test_a_search_asserting_consent_is_recorded(): void
    {
        $response = $this->search('deadlock', consent: '1');

        $response->assertOk();
        $this->assertNotSame([], $this->resultsOf($response), 'the fixture must match something');

        $this->assertSame(
            1,
            $this->recordedQueries(),
            'with consent asserted, §8.17.5 records the query',
        );
    }

    /**
     * 🛑 A query that cannot be recorded is still answered, and counted
     * (RM-238). The results exist before the upsert; a deadlocked rollup
     * must not be able to discard them, and must not vanish either.
     */
    public function test_a_search_that_cannot_be_recorded_is_answered_and_counted(): void
    {
        $before = SwallowedErrors::count(SwallowSite::AnalyticsSearchQuery);
        $lock = new \ArrayObject(['held' => true]);
        DB::connection()->beforeExecuting(static function (string $query) use ($lock): void {
            if ($lock['held'] === true && str_contains($query, 'search_queries')) {
                throw new \RuntimeException('search_queries deadlocked');
            }
        });

        $response = $this->search('deadlock', consent: '1');
        $lock['held'] = false; // tearDown clears this table too

        $response->assertOk();
        $this->assertNotSame([], $this->resultsOf($response));
        $this->assertSame($before + 1, SwallowedErrors::count(SwallowSite::AnalyticsSearchQuery));
    }

    // ------------------------------------------------------------------- 2

    /**
     * 🛑 The amendment, in one case: no assertion, no row — and the reader is
     * answered in full anyway.
     *
     * This is the test that fails without the change. Before it, the second
     * assertion passed and the third did not exist: the row was written for a
     * reader who had agreed to nothing, on an installation whose operator had
     * configured `required` and read the word.
     *
     * The order of the assertions is deliberate. The result set is checked
     * **first**, because if consent enforcement ever starts withholding search
     * results that is a far worse defect than the one being fixed, and it
     * should be the sentence a failing build prints.
     */
    public function test_a_search_without_an_assertion_answers_in_full_and_records_nothing(): void
    {
        $response = $this->search('deadlock');

        $response->assertOk();

        $this->assertNotSame(
            [],
            $this->resultsOf($response),
            '🛑 consent governs whether a search is COUNTED, never whether it is ANSWERED',
        );

        $this->assertSame(
            0,
            $this->recordedQueries(),
            '🛑 §8.17.1: in `required` mode a visitor-linked row needs a consent assertion',
        );
    }

    // ------------------------------------------------------------------- 3

    /**
     * 🛑 The assertion is the string `1`, strictly, and nothing else is one.
     *
     * The same discipline `hasAnalyticsConsent()` applies in the chrome, for
     * the same reason: a truthiness test would read `pending` as consent, and
     * `0`, `no` and `false` are all non-empty strings. `consent[]=1` is here
     * because an array reaching a `===` against a string is exactly the
     * coercion §9.4 puts this namespace at level 9 to prevent — a cast would
     * have turned it into `Array` or into `1`, and one of those is a yes.
     *
     * 🛑 `'1 '` is deliberately **not** in this list, and finding out why is
     * what this test was for. Laravel's global `TrimStrings` middleware cleans
     * the query bag before any route runs, so a padded value arrives as `'1'`
     * and is a perfectly good assertion. That is the framework normalising
     * transport whitespace uniformly rather than this gate being loose — but it
     * means the strictness here is `===` against a *normalised* value, which is
     * a different claim from `===` against the raw query string and is pinned
     * on its own in {@see self::test_a_padded_assertion_is_normalised_not_rejected()}.
     */
    public function test_only_the_string_one_asserts_consent(): void
    {
        foreach (['0', 'true', 'yes', 'on', '01', 'false', ''] as $value) {
            $response = $this->search('deadlock', consent: $value);

            $response->assertOk();
            $this->assertNotSame([], $this->resultsOf($response), 'still answered: '.var_export($value, true));

            $this->assertSame(
                0,
                $this->recordedQueries(),
                var_export($value, true).' is not a consent assertion',
            );
        }

        $response = $this->read(SearchContract::PATH, [
            SearchContract::QUERY => 'deadlock',
            AnalyticsContract::CONSENT => ['1'],
        ]);

        $response->assertOk();
        $this->assertSame(
            0,
            $this->recordedQueries(),
            'an array must not be coerced into a yes',
        );
    }

    /**
     * 🛑 A whitespace-padded assertion is normalised, not rejected — and that
     * is the framework's doing rather than this gate's.
     *
     * Laravel registers `TrimStrings` globally, and it cleans `$request->query`
     * before any route runs, so `consent=1%20` reaches
     * {@see AnalyticsGate} as `'1'`. This is pinned rather than left implicit
     * for two reasons. It is the correct behaviour — a trailing space in a
     * query string is a transport artifact and every other input in this
     * application is normalised the same way, so treating this one parameter as
     * raw bytes would be the inconsistency. And it is **load-bearing on where
     * the value is read**: a later change that reached past the framework for
     * the raw query string would quietly make padded assertions fail, which is
     * the failure nobody reports because the search still answers.
     */
    public function test_a_padded_assertion_is_normalised_not_rejected(): void
    {
        $response = $this->search('deadlock', consent: '1 ');

        $response->assertOk();
        $this->assertSame(
            1,
            $this->recordedQueries(),
            'TrimStrings normalises the query bag before the gate sees it',
        );
    }

    // ------------------------------------------------------------------- 4

    /**
     * 🛑 The parameter cannot change the answer, which is what keeps §8.16.12's
     * injected-filter defence intact.
     *
     * {@see SearchController} reads three named
     * parameters and this is a fourth with meaning on the endpoint, so the
     * claim that it is inert has to be a failing build rather than a sentence
     * in a docblock. Byte-identical envelopes, not merely equal result counts:
     * a parameter that changed the ordering, the highlight segments or the echo
     * would be a parameter that had reached the query.
     */
    public function test_the_consent_parameter_cannot_change_the_answer(): void
    {
        $withConsent = $this->bodyOf($this->search('deadlock', consent: '1'));
        $withDenial = $this->bodyOf($this->search('deadlock', consent: '0'));
        $without = $this->bodyOf($this->search('deadlock'));

        $this->assertSame($without, $withConsent, 'consent must not reach the query');
        $this->assertSame($without, $withDenial, 'nor must a denial');
    }

    // ------------------------------------------------------------------- 5

    /**
     * 🛑 An objection beats an assertion, because the ordering in
     * {@see AnalyticsGate::decide()} is correctness and not tidiness.
     *
     * `Sec-GPC: 1` is the reader's own word, sent by their own browser. A
     * consent assertion is a claim made *about* the reader by a page they are
     * reading. If consent were checked first, a misconfigured consent platform
     * — or a hostile page — could undo §8.17.2's free objection mechanism by
     * agreeing on the reader's behalf, and §8.17.2's exemption profile names
     * that mechanism as one of its conditions.
     */
    public function test_an_objecting_reader_is_not_recorded_even_with_an_assertion(): void
    {
        foreach (['HTTP_SEC_GPC', 'HTTP_DNT'] as $header) {
            $response = $this->search('deadlock', consent: '1', server: [$header => '1']);

            $response->assertOk();
            $this->assertNotSame([], $this->resultsOf($response), 'still answered: '.$header);

            $this->assertSame(
                0,
                $this->recordedQueries(),
                $header.': an objection cannot be consented away',
            );
        }
    }

    // ------------------------------------------------------------------- 6

    /**
     * §8.17.1's other mode: `assumed` needs no assertion from anybody.
     *
     * The operator has asserted a lawful basis established elsewhere, so no
     * surface carries evidence and the gate stops asking. Asserted because the
     * fail-closed default is easy to write in a way that closes both modes, and
     * an operator who set `assumed` and then measured nothing would have no way
     * to tell that from a broken installation.
     */
    public function test_assumed_mode_records_without_an_assertion(): void
    {
        config()->set('analytics.consent.mode', 'assumed');

        $response = $this->search('deadlock');

        $response->assertOk();
        $this->assertNotSame([], $this->resultsOf($response));

        $this->assertSame(1, $this->recordedQueries(), '`assumed` asks for no evidence');
    }

    // ------------------------------------------------------------------- 7

    /**
     * 🛑 A mistyped mode is `required`, never `assumed`.
     *
     * The comparison in {@see AnalyticsGate} is against `assumed` rather than
     * against `required`, so every unrecognised value — a typo, a mode from a
     * future version, a `true` from a `.env` somebody edited in a hurry —
     * lands on the strict side. Written against the gate directly because the
     * question is about one comparison on a config value, and the two shapes
     * of evidence are both covered above.
     */
    public function test_an_unrecognised_consent_mode_is_treated_as_required(): void
    {
        $gate = app(AnalyticsGate::class);
        $target = $this->target();

        foreach (['requried', 'Assumed', 'assumed ', 'exempt', '', 'true', '1'] as $mode) {
            config()->set('analytics.consent.mode', $mode);

            $this->assertFalse(
                $gate->decide($this->bare(), $target, ConsentEvidence::Parameter)->recorded(),
                var_export($mode, true).' must not be read as `assumed`',
            );
        }

        /* The control: the one value that IS `assumed` still is. */
        config()->set('analytics.consent.mode', 'assumed');

        $this->assertTrue(
            $gate->decide($this->bare(), $target, ConsentEvidence::Parameter)->recorded(),
        );
    }

    // ------------------------------------------------------------------- 8

    /**
     * 🛑 The refusal has its own name, because "every reader objects" and
     * "nobody's consent ever reaches us" have different causes.
     *
     * The `X-DocUp-Analytics` vocabulary is what an operator debugging a
     * consent integration reads, and a missing assertion reported as
     * `reader_objected` would send them to look at browser settings instead of
     * at their consent platform.
     */
    public function test_a_missing_assertion_is_reported_as_its_own_refusal(): void
    {
        $gate = app(AnalyticsGate::class);

        $this->assertSame(
            'consent_withheld',
            $gate->decide($this->bare(), $this->target(), ConsentEvidence::Parameter)->value,
        );

        /*
         * And the beacon's shape is unaffected: a request that exists only to
         * measure asserts by arriving, so the same gate with the same empty
         * request permits it. This is the half that must NOT have changed —
         * requiring a new body key would have stopped page views recording for
         * every reader holding a cached older runtime.
         */
        $this->assertSame(
            'recorded',
            $gate->decide($this->bare(), $this->target(), ConsentEvidence::Arrival)->value,
        );
    }

    // ------------------------------------------------------------------- 9

    /**
     * 🛑 The chrome and the server spell the parameter the same way.
     *
     * The name crosses a language boundary with no shared declaration, so
     * nothing but a test can keep the two halves in agreement — and a
     * disagreement is silent in the worst way: every search answers, the
     * operator's consent platform works, and `search_queries` simply stays
     * empty for ever.
     */
    public function test_the_chrome_sends_the_parameter_the_server_reads(): void
    {
        $runtime = (string) file_get_contents(resource_path('js/chrome/docup.js'));

        $this->assertStringContainsString(
            '&'.AnalyticsContract::CONSENT.'='.AnalyticsContract::CONSENT_GIVEN,
            $runtime,
            'the chrome must assert consent with the name and value the gate reads',
        );
    }

    // ------------------------------------------------------------------ 10

    /**
     * 🛑 A third-party page cannot assert consent for somebody else's reader.
     *
     * The case the first version of this change missed, and the reason the
     * asymmetry argument in {@see AnalyticsGate} had to be rewritten.
     * `GET /_/search` is a public read, so any page on the internet can cause a
     * reader's browser to issue one — an `<img src>` is enough, and the
     * response being unreadable cross-origin does not matter because the row is
     * written before anything is returned. With only the parameter checked, the
     * attacker's chosen query would be recorded against **the reader's**
     * truncated network, which is the precise thing `required` exists to
     * prevent, and the reader consented to nothing.
     *
     * 🛑 `same-site` is refused as well, and on this product that is not
     * paranoia: §2 states that built documentation is "attacker-controlled HTML
     * and JavaScript served from your own domain" and §8.1.4 puts every
     * project's documentation on one registrable domain, so a hostile build is
     * same-site with its neighbours' readers.
     *
     * An absent header is refused for the fail-closed reason
     * {@see AnalyticsContract::FETCH_SITE} gives — and because the attack needs
     * a browser, so accepting absence would leave the hole open for exactly the
     * readers whose browser does not report the site.
     */
    public function test_only_the_documents_own_origin_may_assert_consent(): void
    {
        $cases = [
            'cross-site' => 'a third-party page causing a reader\'s browser to assert',
            'same-site' => 'a hostile sibling documentation host (§2, §8.1.4)',
            'none' => 'a direct navigation, which the chrome never makes',
            '' => 'a client that reports no site at all',
        ];

        foreach ($cases as $site => $why) {
            $response = $this->search('deadlock', consent: '1', server: ['HTTP_SEC_FETCH_SITE' => $site]);

            $response->assertOk();
            $this->assertNotSame([], $this->resultsOf($response), 'still answered: '.$why);

            $this->assertSame(
                0,
                $this->recordedQueries(),
                '🛑 '.$why.' must not be able to assert consent (Sec-Fetch-Site: '.$site.')',
            );
        }

        /*
         * The control, in the same breath: the chrome's own fetch, which is
         * same-origin, still records. Without it this case would pass against a
         * gate that had stopped recording searches altogether.
         */
        $this->search('deadlock', consent: '1')->assertOk();

        $this->assertSame(1, $this->recordedQueries(), 'the document\'s own origin asserts');
    }

    // ------------------------------------------------------------------ 11

    /**
     * 🛑 The direct-gate cases must not be passing on a default user agent.
     *
     * `Request::create()` supplies `HTTP_USER_AGENT: Symfony` when a test does
     * not, and `BotFilter` happens not to match it. So the cases that ask the
     * gate directly would pass whether or not {@see self::bare()} set a user
     * agent — until `matomo/device-detector` learns about Symfony's HTTP
     * client, at which point they would fail for a reason with nothing to do
     * with consent.
     *
     * This asserts the premise instead of trusting it: `bare()` is a reader to
     * the bot filter, and the framework's default is **not**. If the second
     * assertion ever fails, the signature list has changed and the comment in
     * `bare()` needs rewriting — which is a better outcome than three
     * consent cases quietly going green for the wrong reason.
     */
    public function test_the_direct_gate_cases_are_not_passing_on_a_default_user_agent(): void
    {
        $bots = app(BotFilter::class);

        $this->assertFalse(
            $bots->isBot($this->bare()),
            'bare() must look like a reader, or every direct-gate case asserts nothing',
        );

        $this->assertSame(
            'Symfony',
            Request::create('https://'.$this->fixture->host, 'GET')->userAgent(),
            'the framework default these cases must not rely on',
        );
    }

    // ------------------------------------------------------------------ 12

    /**
     * 🛑 Neither edge driver may strip the header the assertion now depends on.
     *
     * §8.9.5 has nginx blank a named list of inbound headers unconditionally —
     * `X-Accel-Redirect`, `X-DocUp-Project` and the rest — because a request
     * arriving with one set would reach the application looking trusted. That
     * list is exactly where somebody would add `Sec-Fetch-Site` while tidying,
     * and the consequence would be invisible: every search would still answer,
     * the consent platform would still work, and `search_queries` would simply
     * stop filling. Caddy manipulates no headers at all today, so the
     * assertion is that neither file mentions this one.
     *
     * The real-edge proof is CI's two edge-driver jobs; this is the cheap guard
     * that fails in the pull request instead of in an operator's figures.
     */
    public function test_neither_edge_driver_strips_the_fetch_site_header(): void
    {
        foreach (['deploy/nginx.conf', 'deploy/Caddyfile'] as $relative) {
            $config = (string) file_get_contents(base_path($relative));

            $this->assertStringNotContainsStringIgnoringCase(
                'sec_fetch_site',
                $config,
                '🛑 '.$relative.' must not blank the header §8.17.1\'s assertion rests on',
            );
            $this->assertStringNotContainsStringIgnoringCase(
                AnalyticsContract::FETCH_SITE,
                $config,
                '🛑 '.$relative.' must not touch the header §8.17.1\'s assertion rests on',
            );
        }
    }

    // ------------------------------------------------------------------ fin

    /**
     * How many `search_queries` rows this project has, across all days.
     *
     * 🛑 `getRawOriginal('id')`: the key is `BINARY(16)` and the model casts it
     * to a 36-character string for display, so a query builder comparison
     * against `$project->id` matches nothing — which would make every "records
     * nothing" assertion in this file pass unconditionally. The same trap
     * {@see AnalyticsTarget::fromModel()} exists to keep out of the writes.
     */
    private function recordedQueries(): int
    {
        return (int) DB::table('search_queries')
            ->where('project_id', (string) $this->fixture->project->getRawOriginal('id'))
            ->count();
    }

    /**
     * One real search request.
     *
     * 🛑 With a browser user agent and a reader address, both of which the
     * recording path needs: {@see BotFilter} treats an absent
     * user agent as a bot, and {@see VisitorHash} returns null
     * without an address. Either omission would make every negative assertion
     * in this file pass for a reason that has nothing to do with consent.
     *
     * @param  array<string, string>  $server
     * @return TestResponse<Response>
     */
    private function search(string $query, ?string $consent = null, array $server = []): TestResponse
    {
        return $this->read(
            SearchContract::PATH,
            [
                SearchContract::QUERY => $query,
                ...($consent === null ? [] : [AnalyticsContract::CONSENT => $consent]),
            ],
            $server,
        );
    }

    /**
     * @param  array<string, mixed>  $parameters
     * @param  array<string, string>  $server
     * @return TestResponse<Response>
     */
    private function read(string $path, array $parameters = [], array $server = []): TestResponse
    {
        /*
         * 🛑 No tenant context, which is what makes this a documentation
         * request rather than a dashboard one: §8.9.4 resolves the project from
         * the host and the path alone, so anything that needed an organisation
         * would fail here as it would in production.
         */
        $this->context->forget();

        $request = Request::create(
            'https://'.$this->fixture->host.$path,
            'GET',
            $parameters,
            [],
            [],
            [
                'REMOTE_ADDR' => '198.51.100.7',
                'HTTP_USER_AGENT' => self::BROWSER,
                /*
                 * 🛑 What a browser sends on the chrome's own search fetch, and
                 * {@see AnalyticsContract::FETCH_SITE} is why the gate insists
                 * on it. Set here rather than per case so that every case which
                 * is *about* consent is asking about consent; the cases about
                 * this header override it explicitly.
                 */
                'HTTP_SEC_FETCH_SITE' => AnalyticsContract::FETCH_SITE_OWN_ORIGIN,
                ...$server,
            ],
        );

        return TestResponse::fromBaseResponse($this->app->handle($request));
    }

    /**
     * A request carrying no consent parameter, but otherwise a reader's.
     *
     * 🛑 The user agent and the fetch-site header are **not** decoration, and
     * leaving them out is how the direct-gate cases pass while asserting
     * nothing. Review flagged this and its diagnosis was wrong — it said those
     * cases *fail* without a user agent, and they passed — but the point stands
     * and is worse than the diagnosis: `Request::create()` defaults
     * `HTTP_USER_AGENT` to the literal `Symfony`, which the bot filter happens
     * not to match today. So the cases passed on a coincidence in
     * `matomo/device-detector`'s signature list, and the day it learns about
     * Symfony's HTTP client they would have failed for a reason with nothing to
     * do with consent. Stated explicitly here, and
     * {@see self::test_the_direct_gate_cases_are_not_passing_on_a_default_user_agent()}
     * makes the coincidence impossible to re-introduce.
     */
    private function bare(): Request
    {
        return Request::create(
            'https://'.$this->fixture->host.SearchContract::PATH,
            'GET',
            server: [
                'REMOTE_ADDR' => '198.51.100.7',
                'HTTP_USER_AGENT' => self::BROWSER,
                'HTTP_SEC_FETCH_SITE' => AnalyticsContract::FETCH_SITE_OWN_ORIGIN,
            ],
        );
    }

    private function target(): AnalyticsTarget
    {
        return new AnalyticsTarget(
            projectId: (string) $this->fixture->project->getRawOriginal('id'),
            analyticsEnabled: true,
            brokenLinkReportsEnabled: true,
        );
    }

    /**
     * The whole envelope, for the byte-identical comparison.
     *
     * @param  TestResponse<Response>  $response
     */
    private function bodyOf(TestResponse $response): string
    {
        return (string) $response->getContent();
    }

    /**
     * @param  TestResponse<Response>  $response
     * @return list<array<string, mixed>>
     */
    private function resultsOf(TestResponse $response): array
    {
        $payload = json_decode((string) $response->getContent(), true);

        $this->assertIsArray($payload);
        $this->assertArrayHasKey('results', $payload);
        $this->assertIsArray($payload['results']);

        /** @var list<array<string, mixed>> */
        return $payload['results'];
    }

    /**
     * One indexable page carrying a distinctive term.
     *
     * @return array<string, string>
     */
    private function page(string $term): array
    {
        return [
            'html/index.html' => '<!DOCTYPE html><html><head><meta charset="utf-8"><title>T</title></head>'
                .'<body><main><h1 id="top">Title</h1>'
                .'<h2 id="s">Section</h2><p>Body mentioning '.$term.' once.</p>'
                .'</main></body></html>',
        ];
    }
}
