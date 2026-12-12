<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Doctor\Checks;

use App\Console\Doctor\DoctorCheck;
use App\Console\Doctor\DoctorReport;
use Illuminate\Support\Facades\Mail;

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

        try {
            Mail::raw('DocUp doctor connectivity check.', static function ($message): void {
                $message->to('doctor@localhost')->subject('DocUp doctor');
            });

            $report->pass('Mail delivery', "sent a test message via [{$mailer}]", 'SPEC 8.18.5');
        } catch (\Throwable $e) {
            $report->fail('Mail delivery', $e->getMessage(), 'SPEC 8.18.5');
        }
    }
}
