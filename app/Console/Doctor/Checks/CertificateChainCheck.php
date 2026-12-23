<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Doctor\Checks;

use App\Console\Doctor\DoctorCheck;
use App\Console\Doctor\DoctorReport;
use Illuminate\Support\Facades\DB;

/**
 * 🛑 Stored certificates whose chain holds a private key in clear (RM-610,
 * §8.10.15).
 *
 * Imported from a combined file before RM-610, a certificate kept every PEM
 * block, so its key sat unencrypted in `chain_pem`, in the database and in
 * every backup of it. Removing it now would not undo that: the key has been
 * readable without APP_KEY, so the remedy is a new key, which this names.
 */
final class CertificateChainCheck implements DoctorCheck
{
    private const LABEL = 'Certificate chains';

    private const REF = 'SPEC 8.10.15';

    /** Fail for every active certificate whose stored chain holds a private key. */
    public function run(DoctorReport $report): void
    {
        try {
            $hosts = DB::table('certificates')
                ->where('state', 'active')
                ->where('chain_pem', 'like', '%PRIVATE KEY%')
                ->pluck('host')
                ->all();
        } catch (\Throwable $e) {
            $report->warn(self::LABEL, $e->getMessage(), self::REF);

            return;
        }

        if ($hosts === []) {
            $report->pass(self::LABEL, 'no stored chain holds a private key', self::REF);

            return;
        }

        $report->fail(
            self::LABEL,
            'The stored chain of '.implode(', ', array_map(strval(...), $hosts)).' holds its private key in clear, '
            .'so the key has been readable to anybody with the database or a backup of it. Issue a new key and '
            .'certificate, and import them with `docup:tls:certificate`.',
            self::REF,
        );
    }
}
