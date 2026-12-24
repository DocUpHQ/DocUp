<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Console\Commands\DoctorCommand;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Tests\TestCase;

/**
 * 🛑 §8.18.5, and Phase 33's fifth exit criterion verbatim:
 *
 * > "`docup:doctor` reports a mail-delivery failure on an installation with no
 * > SMTP, rather than failing silently."
 *
 * The requirement's own reason is the whole test: "A self-hoster with no
 * working SMTP otherwise gets silent failure on exactly the notification that
 * matters most" — §8.18.2's build-failure email, whose absence a migrating team
 * notices within a day.
 *
 * {@see DoctorCommand} has carried a mail check since an earlier phase and
 * nothing measured it, which is the same defect one layer down: a check with no
 * test reports on an installation nobody has run it against.
 */
final class MailDoctorTest extends TestCase
{
    /**
     * 🛑 An SMTP mailer with nothing listening is a **failure**, named.
     *
     * This is the criterion's "installation with no SMTP": the operator has
     * said mail should leave, and it cannot.
     */
    public function test_an_unreachable_smtp_host_is_a_failure(): void
    {
        config()->set('mail.default', 'smtp');
        config()->set('mail.mailers.smtp', [
            'transport' => 'smtp',
            // Port 1 on loopback: nothing can be listening, and the check
            // never reaches a real service a developer happens to be running.
            'host' => '127.0.0.1',
            'port' => 1,
            'timeout' => 1,
        ]);

        $report = $this->doctor();

        $this->assertSame('fail', $report['status'], $report['detail']);
        $this->assertNotSame('', $report['detail'], 'a failure with no detail is not a report');
    }

    /**
     * 🛑 The check sends nothing. It mailed doctor@localhost on every run, so a
     * relay that refuses a localhost recipient failed a working installation
     * (RM-802, B26-16). A transport that would refuse that recipient passes,
     * and is never asked to send.
     */
    public function test_the_check_sends_no_message(): void
    {
        $sent = 0;

        Mail::extend('refuses-localhost', static fn (): AbstractTransport => new class($sent) extends AbstractTransport
        {
            public function __construct(private int &$sent)
            {
                parent::__construct();
            }

            protected function doSend(SentMessage $message): void
            {
                $this->sent++;

                throw new TransportException('550 recipient domain localhost refused');
            }

            public function __toString(): string
            {
                return 'refuses-localhost';
            }
        });

        config()->set('mail.mailers.refusing', ['transport' => 'refuses-localhost']);
        config()->set('mail.default', 'refusing');

        $report = $this->doctor();

        $this->assertSame('pass', $report['status'], $report['detail']);
        $this->assertSame(0, $sent, 'the doctor sent a message');
    }

    /**
     * The `log` mailer is a **warning**, and it is the shipped default.
     *
     * §8.18.3 makes the `log` driver a legitimate channel "when no SMTP is
     * configured", so an operator who chose it is not broken — but an operator
     * who configured nothing lands here too, and the two are indistinguishable
     * from configuration alone. So the row says what it costs rather than
     * passing.
     */
    public function test_the_log_mailer_warns_and_says_what_it_costs(): void
    {
        config()->set('mail.default', 'log');

        $report = $this->doctor();

        $this->assertSame('warn', $report['status'], $report['detail']);
        $this->assertStringContainsString('no mail leaves', $report['detail']);
    }

    /**
     * 🛑 The row exists at all, under a name a test and an operator agree on.
     *
     * The criterion is about `docup:doctor` **reporting**. A check renamed or
     * dropped in a refactor would leave this suite green if every assertion
     * went looking for its own name, so the absence of the row is itself a
     * failure here.
     */
    public function test_the_doctor_reports_on_mail_at_all(): void
    {
        $names = array_map(
            static fn (array $row): string => (string) ($row['check'] ?? ''),
            $this->rows(),
        );

        $this->assertContains(
            'Mail delivery',
            $names,
            'SPEC 8.18.5 requires docup:doctor to test mail delivery, and no row reports on it. '
            .'Rows: ['.implode(', ', $names).'].',
        );
    }

    /**
     * 🛑 The mail row cites §8.18.5.
     *
     * An operator reading a red line needs the section to go to, and the
     * citation is what makes the report actionable rather than alarming.
     */
    public function test_the_mail_row_cites_the_requirement(): void
    {
        config()->set('mail.default', 'log');

        $this->assertSame('SPEC 8.18.5', $this->doctor()['ref']);
    }

    // ------------------------------------------------------------------ fixtures

    /**
     * The mail row of `docup:doctor --json`.
     *
     * Read from the JSON rather than scraped from the table, because the table
     * wraps its detail and a test matching wrapped text asserts the terminal
     * width as much as the finding.
     *
     * @return array{status: string, detail: string, ref: string}
     */
    private function doctor(): array
    {
        foreach ($this->rows() as $row) {
            if (($row['check'] ?? null) === 'Mail delivery') {
                return [
                    'status' => (string) ($row['status'] ?? ''),
                    'detail' => (string) ($row['detail'] ?? ''),
                    'ref' => (string) ($row['ref'] ?? ''),
                ];
            }
        }

        $this->fail('docup:doctor no longer reports on mail delivery (SPEC 8.18.5)');
    }

    /** @return list<array<string, mixed>> */
    private function rows(): array
    {
        Artisan::call('docup:doctor', ['--json' => true]);

        /** @var list<array<string, mixed>> $results */
        $results = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);

        return $results;
    }
}
