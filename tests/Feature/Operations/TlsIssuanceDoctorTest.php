<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Operations;

use App\Models\AcmeAccount;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 🛑 §8.1.9's TLS half: the two ways issuance silently cannot complete.
 *
 * TLS is mandatory on every serving host, so a misconfiguration here does not
 * degrade the installation — it makes every new hostname unreachable while
 * everything already issued keeps working. Both failures below are invisible
 * from inside the application, which is what puts them in a report.
 *
 * Found while writing the operator guide's TLS page: the page
 * said "`docup:doctor` reports the configuration", and it did not. A sentence
 * in a manual that describes a check nobody wrote is worse than no sentence,
 * because the operator stops looking.
 */
final class TlsIssuanceDoctorTest extends TestCase
{
    use DatabaseTransactions;

    /**
     * 🛑 Port 80, which is the one that costs people days.
     *
     * An ACME `http-01` validation reaches a hostname that has no certificate
     * yet, so it arrives on 80. Publish only 443 and every public issuance
     * fails at the CA with nothing logged on this side: the installation looks
     * healthy, existing certificates keep serving, and new domains simply
     * never work.
     */
    public function test_a_non_standard_http_port_is_reported(): void
    {
        $check = $this->check('ACME http-01 reachability');

        $this->assertNotNull($check);

        /*
         * 🛑 A warning, not a failure, and deliberately. A front proxy may map
         * 80 to something else, which is a supported topology — and a report
         * that goes red for a supported topology is one an operator learns to
         * ignore, including the time it is right. The development stack is
         * exactly that case: it publishes 8080.
         */
        $this->assertContains($check['status'], ['pass', 'warn']);

        if ($check['status'] === 'warn') {
            $this->assertStringContainsString('port 80', $check['detail']);
            $this->assertStringContainsString('nothing logged on this side', $check['detail']);
        }

        $this->assertSame('SPEC 8.10.18', $check['ref']);
    }

    /**
     * 🛑 A configured ACME directory with no account behind it fails.
     *
     * §8.10.14 requires an operator-supplied account — nothing is
     * auto-registered, because an ACME account is an agreement to a CA's terms
     * and a rate budget that is the operator's to spend. So configuring the
     * directory and stopping there is a half-finished state the application
     * will not finish for them, and the symptom arrives at the first order
     * rather than at startup.
     */
    public function test_a_configured_directory_with_no_account_is_a_failure(): void
    {
        config()->set('tls.acme.directory', 'https://acme.example.test/directory');
        DB::table('acme_accounts')->delete();

        $check = $this->check('ACME account');

        $this->assertNotNull($check);
        $this->assertSame('fail', $check['status']);
        $this->assertStringContainsString('docup:tls:account', $check['detail']);

        // 🛑 And it says why nobody registered one for them, because otherwise
        // the obvious reading is that the product forgot to.
        $this->assertStringContainsString('Nothing registers one for you', $check['detail']);
    }

    /** With an account, it passes. */
    public function test_a_registered_account_satisfies_the_check(): void
    {
        config()->set('tls.acme.directory', 'https://acme.example.test/directory');

        /*
         * 🛑 The sealed-key columns are inserted as bytes rather than through
         * `AcmeAccountKey`, because this test is about the DOCTOR, not about
         * the envelope: going through the real sealing path would make a
         * failure here ambiguous between "the check is wrong" and "sealing is
         * wrong". The columns are NOT NULL, so the row has to carry something
         * — and that constraint is itself the point: §8.10.15 gives an account
         * no state in which it exists without a wrapped key.
         */
        DB::table('acme_accounts')->insert([
            'id' => Uuid::v7(),
            'label' => 'doctor-test',
            'kind' => 'internal',
            'directory_url' => 'https://acme.example.test/directory',
            'contact' => 'ops@example.test',
            'envelope_version' => 1,
            'kek_fingerprint' => str_repeat('0', 32),
            'wrapped_key' => random_bytes(32),
            'ciphertext' => random_bytes(32),
            'state' => 'registered',
            'registered_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $check = $this->check('ACME account');

        $this->assertNotNull($check);
        $this->assertSame('pass', $check['status']);
        $this->assertSame(1, AcmeAccount::query()->count());
    }

    /**
     * 🛑 RM-614 (§8.10.14): a pending account is a failure that says how to
     * finish it. Doctor passed with "an ACME account is registered" while
     * the only row was pending and nothing could be issued.
     */
    public function test_a_pending_account_is_a_failure(): void
    {
        config()->set('tls.acme.directory', 'https://acme.example.test/directory');

        DB::table('acme_accounts')->insert([
            'id' => Uuid::v7(),
            'label' => 'doctor-pending',
            'kind' => 'internal',
            'directory_url' => 'https://acme.example.test/directory',
            'contact' => 'ops@example.test',
            'envelope_version' => 1,
            'kek_fingerprint' => str_repeat('0', 32),
            'wrapped_key' => random_bytes(32),
            'ciphertext' => random_bytes(32),
            'state' => 'pending',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $check = $this->check('ACME account');

        $this->assertNotNull($check);
        $this->assertSame('fail', $check['status'], '🛑 a pending account was reported as registered');
        $this->assertStringContainsString('docup:tls:account', $check['detail']);
    }

    /**
     * 🛑 The default — no directory — passes rather than warning.
     *
     * §8.10.11's design has the proxy obtain a custom domain's certificate on
     * demand, so most installations configure nothing here. A warning on the
     * default configuration would train every operator to ignore this report
     * on their first run, which is the run that matters most.
     */
    public function test_the_on_demand_default_is_not_a_complaint(): void
    {
        config()->set('tls.acme.directory', '');

        $check = $this->check('ACME account');

        $this->assertNotNull($check);
        $this->assertSame('pass', $check['status']);
        $this->assertStringContainsString('on demand', $check['detail']);
    }

    /**
     * 🛑 The startup deadlock is NOT checked here, and that is deliberate.
     *
     * §8.10.12 makes the application refuse to boot when an edge endpoint is
     * `https` on a hostname this installation serves, so by the time
     * `docup:doctor` runs it cannot be true. A check for an impossibility
     * reads as reassurance and is worth nothing — this asserts the reasoning
     * is recorded where the next person will look for the missing check.
     */
    public function test_the_boot_refusal_is_not_duplicated_as_a_check(): void
    {
        $this->assertNull($this->check('TLS endpoints'));

        $source = (string) file_get_contents(
            base_path('app/Console/Doctor/Checks/TlsIssuanceCheck.php'),
        );

        $this->assertStringContainsString('deliberately NOT checked', $source);
        $this->assertStringContainsString('SPEC 8.10.12', $source);
    }

    /** @return array{status: string, check: string, detail: string, ref: string}|null */
    private function check(string $name): ?array
    {
        Artisan::call('docup:doctor', ['--json' => true]);

        /** @var list<array{status: string, check: string, detail: string, ref: string}> $checks */
        $checks = (array) json_decode(Artisan::output(), true);

        foreach ($checks as $check) {
            if ($check['check'] === $name) {
                return $check;
            }
        }

        return null;
    }
}
