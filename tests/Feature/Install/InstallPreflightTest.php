<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Install;

use App\Console\Doctor\Checks\DashboardDnsCheck;
use App\Console\Doctor\Checks\DnsWildcardCheck;
use App\Console\Doctor\DoctorReport;
use App\Domains\AgreeingResolvers;
use App\Egress\DnsResolver;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\Support\FakeDnsRecords;
use Tests\Support\FakeDnsResolver;
use Tests\TestCase;

/**
 * 🛑 §8.1.8's install pre-flight: DNS, the wildcard records and certificates
 * (RM-37).
 *
 * The installer validated the origins and never asked whether anything
 * resolved to them. An installation whose dashboard name or documentation
 * wildcard had no record installed cleanly, and the operator found out from
 * the first reader who could not reach it, or from `doctor` if they thought
 * to run it.
 *
 * The resolvers are substituted in the container, never the HTTP layer, for
 * the reason `DoctorClockAndDnsTest::resolversSeeing()` records:
 * `HardenedEgressClient` is not the `Http` facade.
 */
final class InstallPreflightTest extends TestCase
{
    use DatabaseTransactions;

    private FakeDnsResolver $network;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('domains.resolvers', [
            'one' => 'https://dns.example.test/one',
            'two' => 'https://dns.example.test/two',
        ]);
        config()->set('domains.ingress_addresses', []);
        config()->set('docup.origins.app', 'console.acme.test');
        config()->set('docup.origins.docs', 'acme-docs.test');
        config()->set('docup.origins.preview', 'acme-previews.test');

        // This network's own resolver, which knows nothing unless a test says so. Never the machine's.
        $this->network = new FakeDnsResolver;
        $this->app->instance(DnsResolver::class, $this->network);
    }

    public function test_a_missing_dashboard_record_and_wildcard_are_reported_and_the_install_still_finishes(): void
    {
        // The apex resolves and nothing else does: the realistic half-configured zone.
        $this->resolversSeeing([], ['acme-docs.test' => ['93.184.215.14']]);

        [$exit, $output] = $this->install();

        $this->assertSame(0, $exit, 'a DNS finding must not stop the install: DNS is often created afterwards');
        $this->assertStringContainsString('FAIL  Dashboard DNS: console.acme.test resolves to nothing', $output);
        $this->assertStringContainsString('FAIL  Docs DNS wildcard: no wildcard record', $output);
        $this->assertStringContainsString('warn  Preview DNS wildcard: no wildcard record', $output);
        $this->assertStringContainsString('Installation continues', $output);
        $this->assertStringContainsString('docup:doctor` asks again', $output);
    }

    public function test_a_configured_zone_passes_without_a_note(): void
    {
        $this->resolversSeeing(
            ['acme-docs.test' => ['93.184.215.14'], 'acme-previews.test' => ['93.184.215.14']],
            ['console.acme.test' => ['93.184.215.15']],
        );

        [$exit, $output] = $this->install();

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('ok    Dashboard DNS: console.acme.test resolves (93.184.215.15)', $output);
        $this->assertStringContainsString('ok    Docs DNS wildcard', $output);
        $this->assertStringContainsString('ok    Preview DNS wildcard', $output);
        $this->assertStringNotContainsString('Installation continues', $output);
    }

    public function test_a_production_install_asks_whether_certificates_can_be_issued(): void
    {
        $this->resolversSeeing([]);
        config()->set('tls.published_http_port', '8080');
        config()->set('tls.acme.directory', null);

        [, $output] = $this->install();

        // TlsIssuanceCheck's own rows: the port-80 trap and the ACME account.
        $this->assertStringContainsString('warn  ACME http-01 reachability: DOCUP_HTTP_PORT is 8080', $output);
        $this->assertStringContainsString('ok    ACME account', $output);
        $this->assertStringNotContainsString('development origins', $output);
    }

    /**
     * The shipped development defaults: no record to ask about and no
     * certificate to issue, and no network call either. A resolver that
     * failed this test if asked would be the stronger form, but the
     * `.localhost` short-circuit happens before the container is consulted, so
     * a missing call is proved by the rows saying `.localhost`, not by a fake.
     */
    public function test_development_origins_need_no_record_and_no_certificate(): void
    {
        config()->set('docup.origins.app', 'docup.localhost');
        config()->set('docup.origins.docs', 'docup-docs.localhost');
        config()->set('docup.origins.preview', 'docup-previews.localhost');

        [$exit, $output] = $this->install();

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('ok    Dashboard DNS: docup.localhost is a .localhost name', $output);
        $this->assertStringContainsString('ok    Docs DNS wildcard: docup-docs.localhost is a .localhost name', $output);
        $this->assertStringContainsString('ok    Certificates: development origins are served over HTTP on the loopback', $output);
        $this->assertStringNotContainsString('ACME', $output, 'the production issuance checks are noise on a loopback install');
    }

    /** One `.localhost` origin among public ones is a production install, and gets the production checks. */
    public function test_one_public_origin_makes_it_a_production_install(): void
    {
        config()->set('docup.origins.app', 'docup.localhost');
        config()->set('docup.origins.preview', 'docup-previews.localhost');
        $this->resolversSeeing(['acme-docs.test' => ['93.184.215.14']]);

        [, $output] = $this->install();

        $this->assertStringContainsString('ACME account', $output);
        $this->assertStringNotContainsString('development origins', $output);
    }

    public function test_doctor_reports_the_dashboard_record_too(): void
    {
        $this->resolversSeeing([]);

        $this->assertSame('fail', $this->doctorRow('Dashboard DNS')['status']);

        $this->resolversSeeing([], ['console.acme.test' => ['93.184.215.15']]);

        $this->assertSame('pass', $this->doctorRow('Dashboard DNS')['status']);
    }

    /** Only an empty answer is proof. An outage, disagreement or private-only answer is a warning that says which. */
    public function test_the_dashboard_check_fails_only_on_proof(): void
    {
        $this->resolversSeeing([], ['console.acme.test' => null]);
        $outage = $this->doctorRow('Dashboard DNS');
        $this->assertSame('warn', $outage['status']);
        $this->assertStringContainsString('fewer than two resolvers answered', $outage['detail']);

        $this->app->instance(AgreeingResolvers::class, new AgreeingResolvers([
            (new FakeDnsRecords('alpha'))->withAddresses('console.acme.test', ['93.184.215.15']),
            (new FakeDnsRecords('beta'))->withAddresses('console.acme.test', ['151.101.1.69']),
        ]));
        $split = $this->doctorRow('Dashboard DNS');
        $this->assertSame('warn', $split['status']);
        $this->assertStringContainsString('half-propagated', $split['detail']);

        $this->resolversSeeing([], ['console.acme.test' => ['10.0.0.5']]);
        $private = $this->doctorRow('Dashboard DNS');
        $this->assertSame('warn', $private['status']);
        $this->assertStringContainsString('DOCUP_INGRESS_ADDRESSES', $private['detail']);

        config()->set('domains.resolvers', []);
        $unconfigured = $this->doctorRow('Dashboard DNS');
        $this->assertSame('warn', $unconfigured['status']);
        $this->assertStringContainsString('DOCUP_DNS_RESOLVERS', $unconfigured['detail']);
    }

    /**
     * RM-391: names on an organisation's own DNS server, which the public
     * resolvers have never heard of. Both checks failed for good there, on an
     * installation where everything worked.
     */
    public function test_names_that_only_this_network_knows_are_a_warning_until_the_address_is_declared(): void
    {
        $this->resolversSeeing([]);
        $this->network
            ->stable('console.acme.test', ['10.0.0.5'])
            ->wildcard('acme-docs.test', ['10.0.0.5', 'fd12:3456::5'])
            ->wildcard('acme-previews.test', ['10.0.0.5']);

        foreach (['Dashboard DNS' => 'console.acme.test', 'Docs DNS wildcard' => '*.acme-docs.test', 'Preview DNS wildcard' => '*.acme-previews.test'] as $check => $name) {
            $row = $this->dnsRow($check);

            $this->assertSame('warn', $row['status'], $row['detail']);
            $this->assertStringContainsString($name.' resolves on this network (10.0.0.5', $row['detail']);
            $this->assertStringContainsString('not on the internet', $row['detail']);
            $this->assertStringContainsString('DOCUP_INGRESS_ADDRESSES', $row['detail']);
        }

        config()->set('domains.ingress_addresses', ['10.0.0.5', 'fd12:3456::5']);

        foreach (['Dashboard DNS', 'Docs DNS wildcard', 'Preview DNS wildcard'] as $check) {
            $row = $this->dnsRow($check);

            $this->assertSame('pass', $row['status'], $row['detail']);
            $this->assertStringContainsString('declared ingress', $row['detail']);
        }
    }

    /**
     * 🛑 And the failure stays where it is one. A public address the public
     * resolvers do not know is a record that has not spread, or a provider that
     * answers every unknown name; the loopback is this machine; and a record
     * for the apex alone does not answer for the names under it.
     */
    public function test_an_answer_on_this_network_that_proves_nothing_is_still_a_failure(): void
    {
        $this->resolversSeeing([]);

        foreach ([['93.184.215.14'], ['127.0.0.1'], ['169.254.169.254'], ['10.0.0.5', '93.184.215.14']] as $addresses) {
            $this->network->stable('console.acme.test', $addresses)->wildcard('acme-docs.test', $addresses);

            $this->assertSame('fail', $this->dnsRow('Dashboard DNS')['status'], implode(', ', $addresses));
            $this->assertSame('fail', $this->dnsRow('Docs DNS wildcard')['status'], implode(', ', $addresses));
        }

        $this->network->stable('acme-docs.test', ['10.0.0.5'])->wildcard('acme-docs.test', []);

        $this->assertSame('fail', $this->dnsRow('Docs DNS wildcard')['status'], 'the apex has a record and the wildcard has none');
    }

    /** The certificate and domain checks do not learn of it: they ask the public resolvers alone (§8.10.7). */
    public function test_a_name_only_this_network_knows_is_no_answer_to_the_agreeing_resolvers(): void
    {
        $this->resolversSeeing([]);
        $this->network->stable('console.acme.test', ['10.0.0.5']);

        $this->assertSame([], app(AgreeingResolvers::class)->addresses('console.acme.test')->values);
    }

    /** A URL-shaped origin is checked by its host, as the wildcard check reads it. */
    public function test_a_url_shaped_origin_is_checked_by_its_host(): void
    {
        config()->set('docup.origins.app', 'https://Console.acme.test./');
        $this->resolversSeeing([], ['console.acme.test' => ['93.184.215.15']]);

        $row = $this->doctorRow('Dashboard DNS');

        $this->assertSame('pass', $row['status'], $row['detail']);
        $this->assertStringContainsString('console.acme.test resolves', $row['detail']);
    }

    // ------------------------------------------------------------------ helpers

    /**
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
     * Run the installer without migrations or a terminal.
     *
     * @return array{0: int, 1: string} the exit code and everything printed, tags stripped
     */
    private function install(): array
    {
        $output = new BufferedOutput;
        $exit = Artisan::call('docup:install', ['--skip-migrations' => true, '--no-interaction' => true], $output);

        return [$exit, (string) preg_replace('/\s+\n/', "\n", $output->fetch())];
    }

    /**
     * One row of the two DNS checks, run without the rest of `docup:doctor`:
     * its certificate check would wait on the made-up private address.
     *
     * @return array{status: string, check: string, detail: string, ref: string}
     */
    private function dnsRow(string $check): array
    {
        $report = new DoctorReport;

        foreach ([DashboardDnsCheck::class, DnsWildcardCheck::class] as $class) {
            app($class)->run($report);
        }

        foreach ($report->results() as $row) {
            if ($row['check'] === $check) {
                return $row;
            }
        }

        $this->fail("the DNS checks printed no `{$check}` row");
    }

    /**
     * One row of `docup:doctor --json`.
     *
     * @return array{status: string, check: string, detail: string, ref: string}
     */
    private function doctorRow(string $check): array
    {
        $output = new BufferedOutput;
        Artisan::call('docup:doctor', ['--json' => true], $output);

        /** @var list<array{status: string, check: string, detail: string, ref: string}> $rows */
        $rows = json_decode(trim($output->fetch()), true, 512, JSON_THROW_ON_ERROR);

        foreach ($rows as $row) {
            if ($row['check'] === $check) {
                return $row;
            }
        }

        $this->fail("doctor printed no `{$check}` row");
    }
}
