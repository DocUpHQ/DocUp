<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Tls;

use App\Auth\Role;
use App\Console\Doctor\Checks\WildcardCertificateCheck;
use App\Console\Doctor\DoctorReport;
use App\Credentials\EnvelopeCipher;
use App\Egress\TlsHandshake;
use App\Egress\TlsHandshakeProbe;
use App\Models\User;
use App\Notifications\CatalogueNotification;
use App\Notifications\NotificationEvent;
use App\Notifications\Notifications;
use App\Support\Uuid;
use App\Tls\CertificateSourceKind;
use App\Tls\CertificateStore;
use App\Tls\Csr;
use App\Tls\IssuedCertificate;
use App\Tls\TlsProber;
use App\Tls\WildcardExpiry;
use App\Tls\WildcardZones;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\TestCase;

/**
 * 🛑 §8.10.10 as amended: the operator supplies the wildcard, and DocUp warns
 * before it expires (RM-48).
 *
 * The handshake is faked and everything after it is real, as in
 * {@see TlsProberTest}: a certificate on the point of expiry cannot be served
 * to order.
 */
final class WildcardExpiryTest extends TestCase
{
    use DatabaseTransactions;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        Notification::fake();
        Carbon::setTestNow('2026-06-01 12:00:00');

        config([
            'docup.origins.app' => 'https://docup.example.com',
            'docup.origins.docs' => 'https://docs.example.net',
            'docup.origins.preview' => 'https://preview.example.net',
            'docup.origins.assets' => null,
        ]);

        DB::table('role_assignments')->where('scope_type', 'installation')->delete();
        $this->owner = $this->installationOwner();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * 🛑 The requirement, day by day, for a certificate nobody renews:
     * 30, 14 and 7 days, then daily, and on past the day it expired.
     */
    public function test_it_warns_at_30_14_and_7_days_and_then_daily(): void
    {
        $expires = Carbon::now()->addDays(40);
        $warnedAt = [];

        // Four runs a day, as scheduled, until three days after it expired.
        for ($hours = 0; $hours < 43 * 24; $hours += 6) {
            Carbon::setTestNow('2026-06-01 12:00:00');
            Carbon::setTestNow(Carbon::now()->addHours($hours));
            $left = (int) floor((40 * 24 - $hours) / 24);

            if ($this->warn($this->serving($expires)) > 0) {
                $warnedAt[] = $left;
            }
        }

        $this->assertSame([30, 14, 7, 6, 5, 4, 3, 2, 1, 0, -1, -2, -3], $warnedAt);
        Notification::assertCount(count($warnedAt));
    }

    /** A scheduler that was down on day 30 warns late, not never. */
    public function test_a_missed_day_is_warned_about_on_the_next_run(): void
    {
        $this->assertSame(1, $this->warn($this->serving(Carbon::now()->addDays(22))));
        $this->assertSame(1, $this->warn($this->serving(Carbon::now()->addDays(10), 'other')));
    }

    /** One certificate on two zones is one message naming both. */
    public function test_one_certificate_is_one_message_naming_every_address_it_covers(): void
    {
        $this->assertSame(1, $this->warn($this->serving(Carbon::now()->addDays(5))));

        Notification::assertCount(1);
        Notification::assertSentOnDemand(
            CatalogueNotification::class,
            function (CatalogueNotification $sent, array $channels, AnonymousNotifiable $to): bool {
                $mail = $sent->toMail($to);
                $lines = implode("\n", array_map(strval(...), $mail->introLines));

                $this->assertSame('[certificate.wildcard_expiring] '.NotificationEvent::WildcardExpiring->describe(), $mail->subject);
                $this->assertStringContainsString('host: docup.example.com, *.docs.example.net, *.preview.example.net', $lines);
                $this->assertStringContainsString('expires: 2026-06-06 12:00 UTC', $lines);

                return $to->routes['mail'] === $this->owner->email;
            },
        );
    }

    /** Two certificates at one stage are two facts, and two messages. */
    public function test_a_second_certificate_has_its_own_warning(): void
    {
        $expires = Carbon::now()->addDays(5);

        $this->assertSame(1, $this->warn($this->serving($expires, 'one')));
        $this->assertSame(0, $this->warn($this->serving($expires, 'one')), 'said already');
        $this->assertSame(1, $this->warn($this->serving($expires, 'two')));
    }

    /** 🛑 A renewed certificate stops the daily message. */
    public function test_a_renewed_certificate_is_quiet(): void
    {
        $this->assertSame(1, $this->warn($this->serving(Carbon::now()->addDays(2), 'old')));
        Carbon::setTestNow(Carbon::now()->addDay());
        $this->assertSame(0, $this->warn($this->serving(Carbon::now()->addDays(89), 'new')));
        Notification::assertCount(1);
    }

    /** 🛑 A warning the mail server refused is not recorded as sent. */
    public function test_a_warning_nobody_received_is_tried_again(): void
    {
        $handshake = $this->serving(Carbon::now()->addDays(5));
        Notification::swap(new ChannelManager($this->app));
        Mail::shouldReceive('mailer')->once()->andThrow(new TransportException('refused'));
        $this->assertSame(0, $this->warn($handshake));

        Notification::fake();
        $this->assertSame(1, $this->warn($handshake));
    }

    public function test_a_certificate_nobody_could_read_warns_nobody_and_says_why(): void
    {
        $expiry = $this->expiry($this->answering(['trusted' => false, 'error' => 'host_not_resolvable', 'certificate' => null]));
        $served = $expiry->served();

        $this->assertNull($served[0]->notAfter);
        $this->assertNull($served[0]->daysLeft(Carbon::now()));
        $this->assertSame('host_not_resolvable', $served[0]->error);
        $this->assertSame(0, $expiry->warn($served));
        Notification::assertNothingSent();
    }

    /**
     * 🛑 RM-608 (§8.10.10): an imported wildcard that has expired is withheld
     * by the edge, so the handshake has no certificate to read; the warning
     * and doctor then read the certificate DocUp holds. They stopped on the
     * day every project went offline.
     */
    public function test_an_expired_imported_certificate_still_warns_and_fails_doctor(): void
    {
        [$chain, $key] = Csr::selfSigned('*.docs.example.net', Csr::key(), 1);
        $store = new CertificateStore(app(EnvelopeCipher::class));
        $stored = $store->store('*.docs.example.net', IssuedCertificate::fromPem($chain, $key), CertificateSourceKind::Uploaded);
        $this->travelTo($stored->not_after->copy()->addDays(2));

        $nothing = $this->answering(['trusted' => false, 'error' => 'no certificate', 'certificate' => null]);
        $served = $this->expiry($nothing)->served();
        $docs = array_values(array_filter($served, static fn ($one): bool => $one->zone === '*.docs.example.net'))[0];

        $this->assertNotNull($docs->notAfter, '🛑 the stored certificate was not read');
        $this->assertLessThan(0, $docs->daysLeft(Carbon::now()));
        $this->assertSame('fail', $this->doctor($nothing)[0], '🛑 doctor fell to a warning on the day it expired');
    }

    /**
     * 🛑 The wildcard zones are asked under a name nobody created, so only the
     * wildcard can answer. A development zone has nothing to renew.
     */
    public function test_the_names_it_asks_for(): void
    {
        config(['docup.origins.assets' => 'https://assets.localhost']);

        $this->assertSame([
            'docup.example.com' => 'docup.example.com',
            '*.docs.example.net' => 'docup-certificate-check.docs.example.net',
            '*.preview.example.net' => 'docup-certificate-check.preview.example.net',
        ], WildcardZones::probeHosts());

        config([
            'docup.origins.app' => 'http://localhost',
            'docup.origins.docs' => 'http://docup-docs.localhost',
            'docup.origins.preview' => '',
        ]);

        $this->assertSame([], WildcardZones::probeHosts());
    }

    /** The scheduled command does it, and a run for one host does not. */
    public function test_the_scheduled_probe_sends_the_warnings(): void
    {
        $this->app->instance(WildcardExpiry::class, $this->expiry($this->serving(Carbon::now()->addDays(5))));

        // Also the one-host run's own test: it used to need an organisation. A
        // host with no domain row exits 1 (RM-802, B26-13), and still sends nothing.
        $this->assertSame(1, Artisan::call('docup:tls:probe', ['--host' => 'nobody.example.org', '--json' => true]));
        Notification::assertNothingSent();

        Artisan::call('docup:tls:probe', ['--json' => true]);
        $this->assertStringContainsString('"wildcard_warnings":1', Artisan::output());
        Notification::assertCount(1);

        Carbon::setTestNow(Carbon::now()->addDay());
        Artisan::call('docup:tls:probe');
        $this->assertStringContainsString('needs renewing', Artisan::output());
    }

    /** §8.1.9: what each address is serving, and for how much longer. */
    public function test_doctor_reports_each_address(): void
    {
        $this->assertSame(['pass', 'served until 2026-08-30'], $this->doctor($this->serving(Carbon::now()->addDays(90))));
        $this->assertSame(['pass', 'served until 2026-07-02'], $this->doctor($this->serving(Carbon::now()->addDays(31))));
        $this->assertSame(['warn', 'expires on 2026-07-01. '], $this->doctor($this->serving(Carbon::now()->addDays(30))));
        $this->assertSame(['warn', 'expires on 2026-06-01. '], $this->doctor($this->serving(Carbon::now()->addHours(2))));
        $this->assertSame(['fail', 'expired on 2026-05-31. '], $this->doctor($this->serving(Carbon::now()->subDay(), trusted: false)));
        $this->assertSame(['warn', 'served until 2026-08-30'], $this->doctor($this->serving(Carbon::now()->addDays(90), trusted: false)));
        $this->assertSame(['warn', 'cannot read what is ser'], $this->doctor($this->answering(['trusted' => false, 'error' => 'timed out', 'certificate' => null])));
    }

    /** Zones that differ are told apart, and the worst of them decides the row. */
    public function test_doctor_reports_the_worst_zone(): void
    {
        $this->app->instance(WildcardExpiry::class, $this->expiry(new class implements TlsHandshake
        {
            public function probe(string $host, int $port = 443): array
            {
                $days = str_contains($host, 'preview') ? 3 : 90;

                return ['trusted' => true, 'error' => null, 'certificate' => ['validTo_time_t' => Carbon::now()->addDays($days)->getTimestamp(), 'docup_fingerprint' => $host]];
            }
        }));
        $report = new DoctorReport;
        app(WildcardCertificateCheck::class)->run($report);

        $this->assertSame('warn', $report->results()[0]['status']);
        $this->assertStringContainsString('docup.example.com, *.docs.example.net: served until 2026-08-30.', $report->results()[0]['detail']);
        $this->assertStringContainsString('*.preview.example.net: expires on 2026-06-04.', $report->results()[0]['detail']);
    }

    /** A `.localhost` installation has one row, and it passes. */
    public function test_doctor_passes_a_development_installation(): void
    {
        config(['docup.origins.app' => 'http://docup.localhost', 'docup.origins.docs' => null, 'docup.origins.preview' => null]);

        $this->assertSame(['pass', 'every zone is a .localh'], $this->doctor($this->serving(Carbon::now())));
    }

    /**
     * 🛑 Only the installation's own zones may be read at a private address.
     * The prober for tenants' domains keeps the whole policy (§8.3.4).
     */
    public function test_only_the_installations_own_zones_may_be_private(): void
    {
        $permits = static function (object $holder): bool {
            $handshake = (new \ReflectionProperty($holder, 'handshake'))->getValue($holder);
            self::assertInstanceOf(TlsHandshakeProbe::class, $handshake);

            return (bool) (new \ReflectionProperty($handshake, 'permitPrivateAddress'))->getValue($handshake);
        };

        $this->assertTrue($permits(app(WildcardExpiry::class)));
        $this->assertFalse($permits(app(TlsProber::class)));
    }

    /** The installation path takes the installation's own events and no others. */
    public function test_an_organisations_event_cannot_go_to_the_installations_owners(): void
    {
        foreach ([NotificationEvent::BreakGlassOpened, NotificationEvent::MfaEnrolled, NotificationEvent::BuildFailed] as $event) {
            try {
                app(Notifications::class)->tellInstallationOwners($event);
                $this->fail("{$event->value} was sent to the installation's owners");
            } catch (\LogicException $refused) {
                $this->assertStringContainsString('does not belong to the installation itself', $refused->getMessage());
            }
        }

        Notification::assertNothingSent();
        $this->assertFalse(NotificationEvent::WildcardExpiring->isSubscribable());
        $this->assertNotContains(NotificationEvent::WildcardExpiring, NotificationEvent::subscribable());
    }

    // ---------------------------------------------------------------- helpers

    private function warn(TlsHandshake $handshake): int
    {
        $expiry = $this->expiry($handshake);

        return $expiry->warn($expiry->served());
    }

    private function expiry(TlsHandshake $handshake): WildcardExpiry
    {
        return new WildcardExpiry($handshake, app(Notifications::class), app(Repository::class));
    }

    private function serving(Carbon $until, string $fingerprint = 'one', bool $trusted = true): TlsHandshake
    {
        return $this->answering([
            'trusted' => $trusted,
            'error' => $trusted ? null : 'certificate verify failed',
            'certificate' => ['validTo_time_t' => $until->getTimestamp(), 'docup_fingerprint' => $fingerprint],
        ]);
    }

    /** @param  array{trusted: bool, error: string|null, certificate: array<array-key, mixed>|null}  $answer */
    private function answering(array $answer): TlsHandshake
    {
        return new class($answer) implements TlsHandshake
        {
            /** @param  array{trusted: bool, error: string|null, certificate: array<array-key, mixed>|null}  $answer */
            public function __construct(private readonly array $answer) {}

            public function probe(string $host, int $port = 443): array
            {
                return $this->answer;
            }
        };
    }

    /** @return array{0: string, 1: string} the one row's status, and how it starts after the zones */
    private function doctor(TlsHandshake $handshake): array
    {
        $this->app->instance(WildcardExpiry::class, $this->expiry($handshake));
        $report = new DoctorReport;
        app(WildcardCertificateCheck::class)->run($report);

        $rows = $report->results();
        $this->assertCount(1, $rows, 'one row, however many zones there are');
        $this->assertSame('Installation certificate', $rows[0]['check']);
        $zones = 'docup.example.com, *.docs.example.net, *.preview.example.net: ';

        return [$rows[0]['status'], mb_substr(str_replace($zones, '', $rows[0]['detail']), 0, 23)];
    }

    private function installationOwner(): User
    {
        $user = User::factory()->create(['email' => 'owner-'.bin2hex(random_bytes(4)).'@example.com']);

        DB::table('role_assignments')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => null,
            'subject_type' => 'user',
            'subject_id' => $user->id,
            'scope_type' => 'installation',
            'scope_id' => null,
            'role' => Role::InstallationOwner->value,
            'source' => 'manual',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $user;
    }
}
