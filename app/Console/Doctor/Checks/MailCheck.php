<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Doctor\Checks;

use App\Console\Doctor\DoctorCheck;
use App\Console\Doctor\DoctorReport;
use Illuminate\Mail\Mailer;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Transport\Smtp\SmtpTransport;

/**
 * 🛑 SPEC 8.18.5: doctor MUST test mail delivery, because a self-hoster with
 * no working SMTP otherwise gets silent failure on exactly the notification
 * that matters most - the build-failure email.
 */
final class MailCheck implements DoctorCheck
{
    public function run(DoctorReport $report): void
    {
        $mailer = (string) config('mail.default');

        if (in_array($mailer, ['log', 'array'], true)) {
            $report->warn(
                'Mail delivery',
                "the [{$mailer}] mailer is configured, so no mail leaves this installation. "
                .'Build-failure notifications will be written to the log and nowhere else.',
                'SPEC 8.18.5',
            );

            return;
        }

        /*
         * 🛑 Connect and sign in; never send. It mailed doctor@localhost on
         * every run and every view of the health page: a relay that refuses
         * a localhost recipient failed a working installation, and one that
         * took it bounced a message to the From address each time (RM-802,
         * B26-16). An SMTP relay is reached and signed in to, which is what
         * fails when mail cannot leave; an API transport sends nothing until
         * there is something to send.
         */
        try {
            // The contract has no transport; Laravel's own mailer does, and a replaced one is not probed.
            $instance = Mail::mailer($mailer);
            $transport = $instance instanceof Mailer ? $instance->getSymfonyTransport() : null;

            if ($transport instanceof SmtpTransport) {
                $transport->start();
                $transport->stop();

                $report->pass('Mail delivery', "connected to the [{$mailer}] relay and signed in", 'SPEC 8.18.5');

                return;
            }

            $report->pass('Mail delivery', "the [{$mailer}] mailer is configured; no test message is sent", 'SPEC 8.18.5');
        } catch (\Throwable $e) {
            $report->fail('Mail delivery', $e->getMessage(), 'SPEC 8.18.5');
        }
    }
}
