<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Telemetry;

use App\Auth\OrganisationContext;
use App\Console\Doctor\Checks\TelemetryCheck;
use App\Console\Doctor\DoctorReport;
use App\Egress\DnsResolver;
use App\Egress\Transport;
use App\Features\Feature;
use App\Features\Features;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Models\User;
use App\Support\Uuid;
use App\Telemetry\Telemetry;
use App\Telemetry\TelemetryOutcome;
use App\Telemetry\TelemetryPayload;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeDnsResolver;
use Tests\Support\FakeTransport;
use Tests\TestCase;

/**
 * §8.22.12's telemetry and advisory check.
 *
 * > "Telemetry MUST be **off by default and opt-in**, aggregate only (version,
 * > PHP and MySQL version, bucketed project and version counts, enabled
 * > drivers), never hostnames, domains or email addresses, one documented
 * > payload, one endpoint, trivially disabled, with a written promise it will
 * > never gate a feature."
 *
 * 🛑 The test that matters is {@see test_the_payload_contains_nothing_that_
 * identifies_the_installation()}: it builds an installation with a name, a
 * slug, a user's email address and a custom domain, then asserts that none of
 * those strings appears anywhere in the encoded payload. "Never hostnames,
 * domains or email addresses" is a claim about the bytes that leave, so it is
 * checked against the bytes rather than against the code that produced them.
 */
final class TelemetryTest extends TestCase
{
    use DatabaseTransactions;

    private const string ENDPOINT = 'https://telemetry.example.test/v1/report';

    private const string ADVISORIES = 'https://advisories.example.test/v1/check';

    /** What the check asks: the feed, with this installation's release (RM-641). */
    private const string ADVISORIES_ASKED = self::ADVISORIES.'?release=1.4.0';

    private FakeTransport $transport;

    protected function setUp(): void
    {
        parent::setUp();

        app(OrganisationContext::class)->spanAllOrganisations();

        $this->transport = new FakeTransport;

        $this->app->instance(Transport::class, $this->transport);
        $this->app->instance(DnsResolver::class, (new FakeDnsResolver)
            ->stable('telemetry.example.test', ['93.184.216.34'])
            ->stable('advisories.example.test', ['93.184.216.35']));
    }

    protected function tearDown(): void
    {
        app(OrganisationContext::class)->forget();

        parent::tearDown();
    }

    private function features(): Features
    {
        $features = app(Features::class);
        $features->flush();

        return $features;
    }

    private function optIn(bool $telemetry = true, bool $advisories = false): void
    {
        config()->set('docup.telemetry.enabled', $telemetry);
        config()->set('docup.telemetry.advisory_check', $advisories);
        config()->set('docup.telemetry.endpoint', self::ENDPOINT);
        config()->set('docup.telemetry.advisory_endpoint', self::ADVISORIES);
        config()->set('docup.release', '1.4.0');

        app(Features::class)->flush();
    }

    /** 🛑 §8.22.12's default, and the one a fresh installation gets. */
    public function test_telemetry_is_off_by_default_and_sends_nothing(): void
    {
        config()->set('docup.telemetry.endpoint', self::ENDPOINT);

        $result = app(Telemetry::class)->send();

        $this->assertSame(TelemetryOutcome::Disabled, $result['outcome']);
        $this->assertSame([], $this->transport->requests, 'a disabled installation made a request');
    }

    /** Opted in, it posts the payload to the one endpoint, through the hardened client. */
    public function test_an_opted_in_installation_posts_the_payload(): void
    {
        $this->optIn();
        $this->transport->json(self::ENDPOINT, ['ok' => true], 202);

        $result = app(Telemetry::class)->send();

        $this->assertSame(TelemetryOutcome::Sent, $result['outcome'], (string) $result['detail']);
        $this->assertSame(1, $this->transport->callsFor(self::ENDPOINT));
        $this->assertSame('POST', $this->transport->requests[0]['method']);

        /** @var array<string, mixed> $sent */
        $sent = json_decode((string) $this->transport->lastBody(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame(TelemetryPayload::SCHEMA, $sent['schema']);
    }

    /** 🛑 The documented key set is closed. */
    public function test_the_payload_carries_exactly_the_documented_keys(): void
    {
        $payload = app(TelemetryPayload::class)->build();

        $this->assertSame(TelemetryPayload::KEYS, array_keys($payload));
    }

    /**
     * 🛑 "never hostnames, domains or email addresses" — checked against the
     * bytes.
     */
    public function test_the_payload_contains_nothing_that_identifies_the_installation(): void
    {
        $organisation = Organisation::query()->create([
            'name' => 'Acme Telemetry Ltd',
            'slug' => 'acme-telemetry-'.bin2hex(random_bytes(3)),
        ]);

        app(OrganisationContext::class)->for($organisation->id);

        $project = Project::query()->create([
            'organisation_id' => $organisation->id,
            'name' => 'Secret Internal Handbook',
            'slug' => 'secret-handbook-'.bin2hex(random_bytes(3)),
            'visibility' => 'members',
        ]);

        // A verified custom domain, which the class comment always claimed (RM-771, B65-4).
        $customHost = 'docs.acme-telemetry-'.bin2hex(random_bytes(3)).'.example';
        DB::table('domains')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => $organisation->id,
            'host' => $customHost,
            'kind' => 'custom',
            'state' => 'active',
            'verified_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $user = User::query()->create([
            'name' => 'Jane Telemetry',
            'email' => 'jane.telemetry@acme-internal.example',
            'password' => 'correct-horse-battery-staple',
        ]);

        app(OrganisationContext::class)->spanAllOrganisations();

        $encoded = (string) json_encode(app(TelemetryPayload::class)->build());

        foreach ([
            $organisation->name,
            $organisation->slug,
            $project->name,
            $project->slug,
            $user->name,
            $user->email,
            'acme-internal.example',
            $customHost,
            (string) config('docup.origins.app'),
            (string) config('docup.origins.docs'),
        ] as $secret) {
            if ($secret === '') {
                continue;
            }

            $this->assertStringNotContainsString(
                $secret,
                $encoded,
                'the telemetry payload carries "'.$secret.'"',
            );
        }
    }

    /** 🛑 Counts are bucketed, because an exact count is a fingerprint. */
    public function test_counts_are_bucketed(): void
    {
        $payload = app(TelemetryPayload::class);

        $this->assertSame('0', $payload->bucket(0));
        $this->assertSame('1', $payload->bucket(1));
        $this->assertSame('2-5', $payload->bucket(4));
        $this->assertSame('6-20', $payload->bucket(11));
        $this->assertSame('21-100', $payload->bucket(100));
        $this->assertSame('101-500', $payload->bucket(101));
        $this->assertSame('500+', $payload->bucket(4000));

        /*
         * And the built payload carries a bucket, never a number, for both
         * counts. Only `projects` was looked at, so an exact `versions` count
         * would have passed (RM-771, B65-4). Three projects with two versions
         * each make both counts at least six, where no exact count is also a
         * bucket's name.
         */
        $organisation = Organisation::query()->create(['name' => 'Counted', 'slug' => 'counted-'.bin2hex(random_bytes(3))]);
        app(OrganisationContext::class)->for($organisation->id);

        foreach (range(1, 3) as $n) {
            $project = Project::query()->create([
                'organisation_id' => $organisation->id,
                'name' => 'Counted '.$n,
                'slug' => 'counted-'.$n.'-'.bin2hex(random_bytes(3)),
            ]);

            foreach (['v1', 'v2'] as $slug) {
                (new ProjectVersion)->forceFill([
                    'organisation_id' => $organisation->id,
                    'project_id' => $project->id,
                    'slug' => $slug,
                    'kind' => 'release',
                    'language' => 'en',
                    'visibility' => 'public',
                    'listed' => true,
                    'active' => true,
                    'ref_name' => $slug,
                    'ref_kind' => 'tag',
                ])->save();
            }
        }

        app(OrganisationContext::class)->spanAllOrganisations();

        $built = $payload->build();
        $buckets = ['0', '1', '2-5', '6-20', '21-100', '101-500', '500+'];

        $this->assertContains($built['projects'], $buckets);
        $this->assertContains($built['versions'], $buckets);
        $this->assertNotContains($built['versions'], ['0', '1'], 'the premise: six versions at least');
    }

    /** Opted in with no endpoint is reported, not silently skipped. */
    public function test_enabled_with_no_endpoint_is_an_error(): void
    {
        config()->set('docup.telemetry.enabled', true);
        config()->set('docup.telemetry.endpoint', null);
        app(Features::class)->flush();

        $result = app(Telemetry::class)->send();

        $this->assertSame(TelemetryOutcome::NoEndpoint, $result['outcome']);
        $this->assertSame([], $this->transport->requests);
        $this->assertSame(1, Artisan::call('docup:telemetry', ['--send' => true]));
    }

    /** A send is audited, and the chain still verifies. */
    public function test_a_send_is_audited(): void
    {
        $this->optIn();
        $this->transport->json(self::ENDPOINT, ['ok' => true], 202);

        app(Telemetry::class)->send();

        /** @var object{total: int|string}|null $row */
        $row = DB::selectOne(
            'SELECT COUNT(*) AS total FROM `audit_events` WHERE `action` = ?',
            ['telemetry.sent'],
        );

        $this->assertSame(1, (int) ($row->total ?? 0));
        $this->assertSame(0, Artisan::call('docup:audit:verify'), Artisan::output());
    }

    /**
     * 🛑 The two switches are separate.
     *
     * Telemetry on and the advisory check off makes no advisory request, and
     * the reverse sends no payload. An installation that wants to hear about
     * vulnerabilities and tell nobody anything is the normal case.
     */
    public function test_the_advisory_check_is_separately_toggleable(): void
    {
        $this->optIn(telemetry: true, advisories: false);
        $this->transport->json(self::ENDPOINT, ['ok' => true], 202);

        app(Telemetry::class)->send();
        $advisories = app(Telemetry::class)->advisories();

        $this->assertSame(TelemetryOutcome::Disabled, $advisories['outcome']);
        $this->assertSame(0, $this->transport->callsFor(self::ADVISORIES_ASKED));

        $this->optIn(telemetry: false, advisories: true);
        $this->transport->json(self::ADVISORIES_ASKED, ['advisories' => [['id' => 'DOCUP-1', 'summary' => 'x']]]);

        $sent = app(Telemetry::class)->send();
        $found = app(Telemetry::class)->advisories();

        $this->assertSame(TelemetryOutcome::Disabled, $sent['outcome']);
        $this->assertSame(TelemetryOutcome::Sent, $found['outcome']);
        $this->assertCount(1, $found['advisories']);
    }

    /** The advisory check sends no body: it is a GET and reveals an IP and a version. */
    public function test_the_advisory_check_sends_no_payload(): void
    {
        $this->optIn(telemetry: false, advisories: true);
        $this->transport->json(self::ADVISORIES_ASKED, ['advisories' => []]);

        app(Telemetry::class)->advisories();

        $this->assertSame('GET', $this->transport->requests[0]['method']);
        $this->assertNull($this->transport->requests[0]['body']);
    }

    /**
     * 🛑 RM-641 (§8.22.12): only a JSON object with an advisories list is an
     * answer. A parked domain's page was read as "no advisories".
     */
    public function test_an_answer_of_another_shape_is_a_failed_check_not_a_clean_one(): void
    {
        $this->optIn(telemetry: false, advisories: true);
        $this->transport->json(self::ADVISORIES_ASKED, ['status' => 'parked']);

        $result = app(Telemetry::class)->advisories();

        $this->assertSame(TelemetryOutcome::Rejected, $result['outcome']);
        $this->assertSame([], $result['advisories']);
        $this->assertNotSame(0, Artisan::call('docup:telemetry', ['--advisories' => true]), 'a feed that said nothing reported a clean installation');
    }

    /** RM-641: the release goes in the query, and an unstamped tree is not told none apply. */
    public function test_the_release_is_sent_and_an_unstamped_tree_cannot_be_matched(): void
    {
        $this->optIn(telemetry: false, advisories: true);
        $this->transport->json(self::ADVISORIES_ASKED, ['advisories' => []]);

        app(Telemetry::class)->advisories();
        $this->assertSame(1, $this->transport->callsFor(self::ADVISORIES_ASKED), 'the check did not say which release it runs');

        config()->set('docup.release', '');
        $unstamped = app(Telemetry::class)->advisories();
        $this->assertSame(TelemetryOutcome::Rejected, $unstamped['outcome']);
        $this->assertStringContainsString('names no release', (string) $unstamped['detail']);
    }

    /** RM-641: what the check found reaches docup:doctor, which fails on an advisory. */
    public function test_the_doctor_reports_what_the_last_check_found(): void
    {
        $this->optIn(telemetry: false, advisories: true);
        $this->transport->json(self::ADVISORIES_ASKED, ['advisories' => [['id' => 'DOCUP-2026-0001', 'summary' => 'x']]]);

        app(Telemetry::class)->advisories();

        $report = new DoctorReport;
        app(TelemetryCheck::class)->run($report);
        $finding = collect($report->results())->firstWhere('check', 'Security advisory check');

        $this->assertIsArray($finding, 'the doctor says nothing about the advisory check');
        $this->assertSame('fail', $finding['status']);
        $this->assertStringContainsString('DOCUP-2026-0001', $finding['detail']);
    }

    /** `docup:telemetry` prints what it would send, and sends nothing. */
    public function test_the_command_previews_without_sending(): void
    {
        $this->optIn();

        $this->assertSame(0, Artisan::call('docup:telemetry', ['--json' => true]));

        /** @var array<string, mixed> $payload */
        $payload = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame(TelemetryPayload::KEYS, array_keys($payload));
        $this->assertSame([], $this->transport->requests);
    }

    /**
     * A disabled send exits SUCCESS.
     *
     * The scheduler runs it weekly on every installation, and a non-zero exit
     * because a privacy default is working would report a failed task forever.
     */
    public function test_a_disabled_send_is_not_a_failed_scheduled_task(): void
    {
        $this->assertSame(0, Artisan::call('docup:telemetry', ['--send' => true]));
        $this->assertSame(0, Artisan::call('docup:telemetry', ['--advisories' => true]));
    }

    /** Both flags are §8.22.10 registry flags, so turning one on is audited. */
    public function test_the_switches_are_registry_flags(): void
    {
        $features = $this->features();

        $this->assertFalse($features->enabled(Feature::Telemetry));
        $this->assertFalse($features->enabled(Feature::AdvisoryCheck));

        config()->set('docup.telemetry.advisory_check', true);
        $features->flush();

        $this->assertTrue($features->enabled(Feature::AdvisoryCheck));
        $this->assertFalse($features->enabled(Feature::Telemetry), 'one switch moved the other');

        // Both are declared security flags, so neither may default open.
        $features->assertRegistryIsSound();
    }
}
