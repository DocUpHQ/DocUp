<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Doctor\Checks;

use App\Console\Doctor\DoctorCheck;
use App\Console\Doctor\DoctorReport;
use App\Tls\ServedCertificate;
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

        /*
         * One row, whatever the installation's zones: the worst status, and
         * every zone under what is true of it. One certificate usually covers
         * them all, and a row each would say one thing three times.
         */
        $zones = [];

        foreach ($served as $certificate) {
            $zones[implode('|', $this->verdict($certificate, $now))][] = $certificate->zone;
        }

        $statuses = [];
        $details = [];

        foreach ($zones as $verdict => $names) {
            [$statuses[], $detail] = explode('|', $verdict, 2);
            $details[] = implode(', ', $names).': '.$detail;
        }

        $detail = implode(' ', $details);

        match (true) {
            in_array('fail', $statuses, true) => $report->fail(self::LABEL, $detail, self::REF),
            in_array('warn', $statuses, true) => $report->warn(self::LABEL, $detail, self::REF),
            default => $report->pass(self::LABEL, $detail, self::REF),
        };
    }

    /** @return array{0: 'pass'|'warn'|'fail', 1: string} */
    private function verdict(ServedCertificate $certificate, Carbon $now): array
    {
        $days = $certificate->daysLeft($now);

        if ($certificate->notAfter === null || $days === null) {
            // Not a failure: the host may not reach its own public address.
            return ['warn', "cannot read what is served ({$certificate->error})."];
        }

        $date = $certificate->notAfter->format('Y-m-d');

        return match (true) {
            $days < 0 => ['fail', "expired on {$date}. Every address it covers is refusing readers. Supply a renewed certificate."],
            $certificate->error !== null => ['warn', "served until {$date} and not trusted ({$certificate->error})."],
            $days <= WildcardExpiry::WARN_AT_DAYS[0] => ['warn', "expires on {$date}. DocUp does not renew it: supply the new one before then."],
            default => ['pass', "served until {$date}. You renew it; DocUp warns the installation's owners from 30 days before."],
        };
    }
}
