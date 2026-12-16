<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Doctor\Checks;

use App\Console\Doctor\DoctorCheck;
use App\Console\Doctor\DoctorReport;
use App\Tls\WildcardExpiry;
use Illuminate\Support\Carbon;

/**
 * The certificate the operator supplies for the installation's own zones
 * (SPEC 8.10.10): what each is serving now, and for how much longer.
 */
final class WildcardCertificateCheck implements DoctorCheck
{
    private const string LABEL = 'Installation certificate';

    private const string REF = 'SPEC 8.10.10';

    /** @param  WildcardExpiry  $expiry  reads what is served, over a real handshake */
    public function __construct(private readonly WildcardExpiry $expiry) {}

    public function run(DoctorReport $report): void
    {
        $now = Carbon::now();
        $served = $this->expiry->served();

        if ($served === []) {
            $report->pass(self::LABEL, 'every zone is a .localhost name, so there is no certificate to renew', self::REF);

            return;
        }

        foreach ($served as $certificate) {
            $label = self::LABEL.' '.$certificate->zone;
            $days = $certificate->daysLeft($now);

            if ($certificate->notAfter === null || $days === null) {
                // Not a failure: the host may not reach its own public address.
                $report->warn($label, 'cannot read what is served: '.$certificate->error, self::REF);

                continue;
            }

            $date = $certificate->notAfter->format('Y-m-d');

            if ($days < 0) {
                $report->fail($label, "expired on {$date}. Every address it covers is refusing readers. Supply a renewed certificate.", self::REF);
            } elseif ($certificate->error !== null) {
                $report->warn($label, "served until {$date} and not trusted: {$certificate->error}", self::REF);
            } elseif ($days <= WildcardExpiry::WARN_AT_DAYS[0]) {
                $report->warn($label, "expires on {$date}. DocUp does not renew it: supply the new one before then.", self::REF);
            } else {
                $report->pass($label, "served until {$date}. You renew it; DocUp warns the installation's owners from 30 days before.", self::REF);
            }
        }
    }
}
