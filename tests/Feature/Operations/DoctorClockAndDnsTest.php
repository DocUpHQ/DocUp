<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Operations;

use App\Console\Commands\DoctorCommand;
use App\Domains\AgreeingResolvers;
use App\Egress\DnsResolver;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeDnsRecords;
use Tests\Support\FakeDnsResolver;
use Tests\TestCase;

/**
 * The last two checks §8.1.9 and §15.4 name, as `docup:doctor` reports them.
 *
 * 🛑 The DNS half is the one §8.1.9 lists **first**, and it was once reported
 * as `pending` through the whole of custom domains and TLS. That is the
 * defect shape this file exists to close: a check listed as pending is
 * visible, and a check listed as pending for long enough is read as a
 * permanent feature of the output.
 *
 * {@see DoctorCommand} resolves a **random label** under each wildcard zone,
 * because that is the only name whose answer proves a wildcard exists. Asking
 * for the apex would pass on every installation, wildcard or not.
 */
final class DoctorClockAndDnsTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        /*
         * Two resolvers, because §8.10.7 requires them to agree. The config
         * key is set as well as the pair substituted: the doctor reads the key
         * to decide whether it can check at all, and the pair to do the
         * checking, and those are two separate findings below.
         */
        config()->set('domains.resolvers', [
            'one' => 'https://dns.example.test/one',
            'two' => 'https://dns.example.test/two',
        ]);

        // This network's own resolver (RM-391), which knows nothing. Never the machine's.
        $this->app->instance(DnsResolver::class, new FakeDnsResolver);
    }

    // ------------------------------------------------------- §8.1.9, the wildcard

    /**
     * 🛑 The shipped default must be green.
     *
     * `*.localhost` resolves to the loopback by convention everywhere the
     * development compose file runs, so a missing-record finding here would
     * make `doctor` red on a correct first-run installation — the one moment
     * §4.3/8 says decides everything.
     */
    public function test_a_localhost_apex_needs_no_wildcard_record(): void
    {
        config()->set('docup.origins.docs', 'docup-docs.localhost');

        /*
         * 🛑 A resolver that answers for everything, so this test can only
         * pass by not asking it. A `.localhost` probe that went out would leak
         * the installation's own naming to a third-party resolver on every
         * doctor run — and would be answered by nothing, so the finding would
         * be wrong as well as leaky.
         */
        $this->resolversSeeing(['docup-docs.localhost' => ['198.51.100.1']]);

        $report = $this->check('Docs DNS wildcard');

        $this->assertSame('pass', $report['status'], $report['detail']);
        $this->assertStringContainsString('.localhost', $report['detail']);
        $this->assertStringNotContainsString('198.51.100.1', $report['detail'], 'a .localhost name was resolved over the network');
    }

    /** A random label that answers is a wildcard, and the only proof of one. */
    public function test_a_resolving_random_label_is_a_pass(): void
    {
        config()->set('docup.origins.docs', 'docs.example.test');

        // A public address: §8.10.6 refuses private, link-local and
        // documentation-range answers (RM-125), so a TEST-NET address here
        // would read as "answers only privately" rather than as a wildcard.
        $this->resolversSeeing(['docs.example.test' => ['93.184.215.14']]);

        $report = $this->check('Docs DNS wildcard');

        $this->assertSame('pass', $report['status'], $report['detail']);
        $this->assertStringContainsString('93.184.215.14', $report['detail']);
        $this->assertStringContainsString('a name nobody created', $report['detail']);
    }

    /**
     * 🛑 §8.1.9's named condition, and a **failure**: without it every project
     * this installation creates is unreachable at DNS, before any request
     * reaches the edge, so nothing in a log says why.
     */
    public function test_a_missing_docs_wildcard_is_a_failure(): void
    {
        config()->set('docup.origins.docs', 'docs.example.test');

        // The apex itself resolves; only the wildcard is absent. That is the
        // realistic misconfiguration, and the one a check that asked for the
        // apex would report as healthy.
        $this->resolversSeeing([], exact: ['docs.example.test' => ['93.184.215.14']]);

        $report = $this->check('Docs DNS wildcard');

        $this->assertSame('fail', $report['status'], $report['detail']);
        $this->assertStringContainsString('no wildcard record', $report['detail']);
        $this->assertStringContainsString('resolves to nothing', $report['detail']);
        $this->assertStringContainsString('unreachable at DNS', $report['detail']);

        // 🛑 And it does NOT blame the resolvers. An operator told their
        // resolvers disagree goes and checks their resolvers.
        $this->assertStringNotContainsString('disagree', $report['detail']);
    }

    /**
     * The same absence on the preview apex is a warning, not a failure.
     *
     * Previews silently not working is bad; it is not the product being down,
     * and a report that cannot tell those apart teaches an operator to ignore
     * its failures.
     */
    public function test_a_missing_preview_wildcard_is_only_a_warning(): void
    {
        config()->set('docup.origins.docs', 'docup-docs.localhost');
        config()->set('docup.origins.preview', 'previews.example.test');

        $this->resolversSeeing([]);

        $report = $this->check('Preview DNS wildcard');

        $this->assertSame('warn', $report['status'], $report['detail']);
        $this->assertStringContainsString('previews will not resolve', $report['detail']);

        // The docs zone is unaffected and still green, so the two zones are
        // genuinely independent findings.
        $this->assertSame('pass', $this->check('Docs DNS wildcard')['status']);
    }

    /**
     * 🛑 "Cannot check" is reported as cannot check, never as a pass.
     *
     * An installation with no resolvers configured has not proven it has a
     * wildcard. Reporting that as green is how a check becomes decoration.
     */
    public function test_no_configured_resolvers_is_a_warning_not_a_pass(): void
    {
        config()->set('docup.origins.docs', 'docs.example.test');
        config()->set('domains.resolvers', []);

        $this->resolversSeeing(['docs.example.test' => ['93.184.215.14']]);

        $report = $this->check('Docs DNS wildcard');

        $this->assertSame('warn', $report['status'], $report['detail']);
        $this->assertStringContainsString('DOCUP_DNS_RESOLVERS', $report['detail']);
    }

    /**
     * 🛑 Resolvers that disagree are a **warning**, even on the docs zone.
     *
     * Disagreement is what a half-propagated change looks like, and an
     * unanswered probe is somebody else's resolver having a bad minute.
     * Neither is a fact about this installation, so neither may be a failure:
     * a report that goes red for things the operator cannot fix is one they
     * learn to ignore, including the time it is right.
     */
    public function test_disagreeing_resolvers_do_not_confirm_a_wildcard(): void
    {
        config()->set('docup.origins.docs', 'docs.example.test');

        $this->app->instance(AgreeingResolvers::class, new AgreeingResolvers([
            (new FakeDnsRecords('alpha'))->withWildcard('docs.example.test', ['93.184.215.14']),
            (new FakeDnsRecords('beta'))->withWildcard('docs.example.test', ['151.101.1.69']),
        ]));

        $report = $this->check('Docs DNS wildcard');

        $this->assertSame('warn', $report['status'], $report['detail']);
        $this->assertStringContainsString('disagree', $report['detail']);
        $this->assertStringContainsString('half-propagated', $report['detail']);
    }

    /**
     * RM-125: a wildcard that answers only with private addresses is not a
     * missing wildcard. §8.10.6 refuses those answers, so the doctor says
     * that, and names the declaration that makes an internal ingress count.
     */
    public function test_a_wildcard_answering_only_privately_says_why_it_does_not_count(): void
    {
        config()->set('docup.origins.docs', 'docs.example.test');
        config()->set('domains.ingress_addresses', []);

        $this->resolversSeeing(['docs.example.test' => ['10.0.0.5']]);

        $report = $this->check('Docs DNS wildcard');

        $this->assertSame('warn', $report['status'], $report['detail']);
        $this->assertStringContainsString('DOCUP_INGRESS_ADDRESSES', $report['detail']);
    }

    /** Declared, the same private wildcard is a pass. */
    public function test_a_wildcard_answering_with_the_declared_ingress_is_a_pass(): void
    {
        config()->set('docup.origins.docs', 'docs.example.test');
        config()->set('domains.ingress_addresses', ['10.0.0.5']);

        $this->resolversSeeing(['docs.example.test' => ['10.0.0.5']]);

        $this->assertSame('pass', $this->check('Docs DNS wildcard')['status']);
    }

    /** A resolver outage is a warning too, and says so rather than blaming the zone. */
    public function test_a_resolver_outage_is_a_warning_not_a_missing_wildcard(): void
    {
        config()->set('docup.origins.docs', 'docs.example.test');

        // `null` from both is §8.10.7's "did not answer at all".
        $this->resolversSeeing(['docs.example.test' => null]);

        $report = $this->check('Docs DNS wildcard');

        $this->assertSame('warn', $report['status'], $report['detail']);
        $this->assertStringContainsString('fewer than two resolvers answered', $report['detail']);
        $this->assertStringNotContainsString('no wildcard record', $report['detail']);
    }

    // ------------------------------------------------------------ §15.4, the clock

    /**
     * The honest pass: the two clocks DocUp decides with, and what it cannot
     * prove said out loud.
     */
    public function test_the_clock_check_measures_the_pair_and_says_what_it_cannot_prove(): void
    {
        $this->resolversSeeing([]);

        $report = $this->check('Clock');

        $this->assertSame('pass', $report['status'], $report['detail']);
        $this->assertStringContainsString('between this process and the database', $report['detail']);
        $this->assertStringContainsString('session zone UTC', $report['detail']);

        // 🛑 The limitation is in the output, not only in a comment. A clock
        // check read as more than it is is worse than none.
        $this->assertStringContainsString('NTP', $report['detail']);
    }

    /** 🛑 A non-UTC application timezone is a failure, not a preference. */
    public function test_a_non_utc_application_timezone_is_a_failure(): void
    {
        config()->set('app.timezone', 'Europe/London');

        $this->resolversSeeing([]);

        $report = $this->check('Clock');

        $this->assertSame('fail', $report['status'], $report['detail']);
        $this->assertStringContainsString('Europe/London', $report['detail']);
        $this->assertStringContainsString('UTC', $report['detail']);
    }

    /**
     * 🛑 A database session zone other than UTC fails: retention and
     * partition boundaries compare raw NOW() values, so an offset deletes
     * data early (RM-770, B60-4: nothing tested this branch).
     */
    public function test_a_non_utc_database_zone_is_a_failure(): void
    {
        $this->resolversSeeing([]);
        DB::statement("SET SESSION time_zone = '+01:00'");

        try {
            $report = $this->check('Clock');
        } finally {
            DB::statement("SET SESSION time_zone = '+00:00'");
        }

        $this->assertSame('fail', $report['status'], $report['detail']);
    }

    /**
     * 🛑 §15.4's skew: the database clock moved by the session's own
     * timestamp, a few seconds to a warning and minutes to a failure
     * (RM-770, B60-4).
     */
    public function test_clock_skew_warns_then_fails(): void
    {
        $this->resolversSeeing([]);

        try {
            DB::statement('SET SESSION timestamp = UNIX_TIMESTAMP() + 10');
            $warned = $this->check('Clock');

            DB::statement('SET SESSION timestamp = UNIX_TIMESTAMP() + 600');
            $failed = $this->check('Clock');
        } finally {
            DB::statement('SET SESSION timestamp = DEFAULT');
        }

        $this->assertSame('warn', $warned['status'], $warned['detail']);
        $this->assertSame('fail', $failed['status'], $failed['detail']);
    }

    // ------------------------------------------------------------------ helpers

    /**
     * Two agreeing resolvers, substituted in the container.
     *
     * 🛑 The pair is swapped rather than the HTTP layer faked, because
     * `HardenedEgressClient` is not the `Http` facade — an `Http::fake()` here
     * would not intercept anything and every test would pass by the real
     * client failing. That mistake made the missing-wildcard case green for
     * the wrong reason before this method existed.
     *
     * @param  array<string, list<string>|null>  $wildcards  apex => addresses a wildcard answers with
     * @param  array<string, list<string>|null>  $exact  name => addresses for a specific name
     */
    private function resolversSeeing(array $wildcards, array $exact = []): void
    {
        $resolvers = [];

        foreach (['alpha', 'beta'] as $label) {
            $records = new FakeDnsRecords($label);

            foreach ($wildcards as $apex => $addresses) {
                $records = $records->withWildcard($apex, $addresses);
            }

            foreach ($exact as $name => $addresses) {
                $records = $records->withAddresses($name, $addresses);
            }

            $resolvers[] = $records;
        }

        $this->app->instance(AgreeingResolvers::class, new AgreeingResolvers($resolvers));
    }

    /**
     * One row of `docup:doctor --json`.
     *
     * Read from the JSON rather than scraped from the table, because the table
     * wraps its detail and a test matching wrapped text asserts the terminal
     * width as much as the finding.
     *
     * @return array{status: string, detail: string}
     */
    private function check(string $name): array
    {
        Artisan::call('docup:doctor', ['--json' => true]);

        /** @var list<array{check?: string, status?: string, detail?: string}> $results */
        $results = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);

        foreach ($results as $result) {
            if (($result['check'] ?? null) === $name) {
                return [
                    'status' => (string) ($result['status'] ?? ''),
                    'detail' => (string) ($result['detail'] ?? ''),
                ];
            }
        }

        $this->fail('docup:doctor no longer reports on '.$name);
    }
}
