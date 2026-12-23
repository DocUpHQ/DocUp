<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Readers;

use App\Auth\Providers\ReaderThrottle;
use App\Serving\IgnoredForwarding;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Tests\Support\AbuseCorpus;
use Tests\TestCase;

/**
 * RM-172 (S1-14, CWE-645): a stranger cannot close a password-protected
 * project, a passworded share link or a reader token to the readers who
 * already use it.
 */
final class ReaderThrottleTest extends TestCase
{
    private ReaderThrottle $throttle;

    /** A credential key of this test's own: the test cache is Valkey and outlives a test. */
    private string $credential;

    protected function setUp(): void
    {
        parent::setUp();

        $this->throttle = app(ReaderThrottle::class);
        $this->credential = 'test-credential-'.bin2hex(random_bytes(8));
    }

    public function test_a_full_credential_bucket_does_not_hold_back_a_reader_who_opened_it_before(): void
    {
        $this->assertSame('admitted', AbuseCorpus::expect('provider-026'));

        $this->throttle->succeed($this->credential, '192.0.2.10');

        $this->spray(20);

        $this->assertTrue(
            $this->throttle->permits($this->credential, '192.0.2.10'),
            '🛑 a stranger\'s guesses locked out a reader who already uses the credential',
        );
        $this->assertFalse(
            $this->throttle->permits($this->credential, '192.0.2.99'),
            'a client that never opened the credential must still be held back while it is under attack',
        );
        $this->assertFalse($this->throttle->permits($this->credential, null));
    }

    public function test_one_client_is_stopped_after_five_failures_even_if_it_opened_the_credential_before(): void
    {
        $this->throttle->succeed($this->credential, '192.0.2.10');

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->assertTrue($this->throttle->permits($this->credential, '192.0.2.10'));
            $this->throttle->fail($this->credential, '192.0.2.10');
        }

        $this->assertFalse($this->throttle->permits($this->credential, '192.0.2.10'));
    }

    /**
     * 🛑 RM-511: one address trying one password against many usernames. Each
     * username's own buckets see one failure; the address bucket sees them all.
     */
    public function test_one_address_is_stopped_across_usernames_and_a_success_does_not_reopen_it(): void
    {
        $scope = 'binding-'.bin2hex(random_bytes(8));
        $known = $scope.'|known-reader';
        $this->throttle->succeed($known, '192.0.2.20');

        for ($username = 1; $username <= 20; $username++) {
            $this->assertTrue($this->throttle->permitsAddress($scope, $scope.'|user'.$username, '192.0.2.20'));
            $this->throttle->failAddress($scope, '192.0.2.20');
        }

        $this->assertFalse($this->throttle->permitsAddress($scope, $scope.'|user21', '192.0.2.20'));
        $this->assertGreaterThan(0, $this->throttle->secondsUntilAddressRetry($scope, '192.0.2.20'));

        // A guesser holding one real account cannot empty the bucket with it.
        $this->throttle->succeed($known, '192.0.2.20');
        $this->assertFalse($this->throttle->permitsAddress($scope, $scope.'|user22', '192.0.2.20'));

        $this->assertTrue(
            $this->throttle->permitsAddress($scope, $known, '192.0.2.20'),
            'a reader who signs in from this address already must not be locked out by a neighbour',
        );
        $this->assertTrue($this->throttle->permitsAddress($scope, $scope.'|user21', '192.0.2.21'), 'another address is untouched');
        $this->assertTrue($this->throttle->permitsAddress('another-'.$scope, $scope.'|user21', '192.0.2.20'), 'another method is untouched');
    }

    /**
     * 🛑 Two attempts at once with four failures behind them: only one may be
     * compared. Both read four and were compared, so as many guesses as
     * there were workers got through (RM-788, B06-8).
     */
    public function test_attempts_in_flight_are_counted_before_they_are_compared(): void
    {
        for ($attempt = 1; $attempt <= 4; $attempt++) {
            $this->assertTrue($this->throttle->permits($this->credential, '192.0.2.30'));
            $this->throttle->fail($this->credential, '192.0.2.30');
        }

        // Two requests in flight, neither finished.
        $first = $this->throttle->permits($this->credential, '192.0.2.30');
        $second = $this->throttle->permits($this->credential, '192.0.2.30');

        $this->assertTrue($first);
        $this->assertFalse($second, 'a second attempt in flight reached the comparison');
    }

    public function test_below_the_credential_limit_everybody_may_try(): void
    {
        $this->spray(19);

        $this->assertTrue($this->throttle->permits($this->credential, '192.0.2.99'));
    }

    public function test_filling_the_credential_bucket_is_logged_once(): void
    {
        $log = Log::spy();

        $this->spray(25);

        $log->shouldHaveReceived('warning')
            ->withArgs(static fn (string $message): bool => str_contains($message, 'RM-172'))
            ->once();
    }

    public function test_a_forwarding_proxy_that_is_ignored_fails_the_doctor(): void
    {
        Config::set('docup.edge.trusted_proxies', '');
        IgnoredForwarding::forget();

        // A public client writing its own header is not a proxy, and must not
        // be able to make the doctor fail. A routable address: Symfony counts
        // the documentation ranges as private.
        $this->withServerVariables(['REMOTE_ADDR' => '8.8.8.8'])
            ->withHeader('X-Forwarded-For', '198.51.100.1')
            ->get('/login');
        $this->assertNull(IgnoredForwarding::seenFrom());
        $this->assertSame('pass', $this->doctorStatus());

        // A private peer forwarding addresses is a proxy being ignored.
        $this->withServerVariables(['REMOTE_ADDR' => '10.20.30.40'])
            ->withHeader('X-Forwarded-For', '198.51.100.1')
            ->get('/login');
        $this->assertSame('10.20.30.40', IgnoredForwarding::seenFrom());
        $this->assertSame('fail', $this->doctorStatus());

        IgnoredForwarding::forget();
    }

    public function test_a_trusted_proxy_is_not_reported(): void
    {
        Config::set('docup.edge.trusted_proxies', '10.20.30.40');
        IgnoredForwarding::forget();

        $this->withServerVariables(['REMOTE_ADDR' => '10.20.30.40'])
            ->withHeader('X-Forwarded-For', '198.51.100.1')
            ->get('/login');

        $this->assertNull(IgnoredForwarding::seenFrom());
    }

    /** Failures from as many different clients, none of which ever succeeded. */
    private function spray(int $failures): void
    {
        for ($client = 1; $client <= $failures; $client++) {
            // As every caller does: reserve the attempt, then keep it as a failure.
            $this->throttle->permits($this->credential, '198.51.100.'.$client);
            $this->throttle->fail($this->credential, '198.51.100.'.$client);
        }
    }

    private function doctorStatus(): string
    {
        Artisan::call('docup:doctor', ['--json' => true]);

        /** @var list<array{check?: string, status?: string}> $results */
        $results = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);

        foreach ($results as $result) {
            if (($result['check'] ?? null) === 'Client addresses') {
                return (string) ($result['status'] ?? '');
            }
        }

        $this->fail('docup:doctor has no "Client addresses" check');
    }
}
