<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Doctor\Checks;

use App\Console\Doctor\DoctorCheck;
use App\Console\Doctor\DoctorReport;
use Illuminate\Support\Facades\DB;

/**
 * 🛑 Is the database link actually encrypted? (SPEC 9.3, ASVS V12.3.1.)
 *
 * Phase 36's exit criterion names "a non-TLS database link" as one of the
 * seven conditions this command must catch, and Phase 36's build log
 * recorded all seven as present. This one was not: `DatabaseCheck` above
 * reads the server VERSION, which is a different fact. Phase 37's ASVS
 * matrix found it, which is what a matrix is for.
 *
 * Read from the session's own cipher rather than from configuration,
 * because `MYSQL_ATTR_SSL_CA` being set says what was asked for and
 * `Ssl_cipher` says what happened. A CA path that does not resolve, a
 * server built without TLS and a `require_secure_transport` the client
 * silently did not honour all look correct in the configuration file.
 *
 * Severity: a warning rather than a failure, and the reason is in the
 * detail. §11's profile is one host, where every hop is a Docker bridge
 * that never reaches a physical network; a check that went red on the
 * shipped default is a check operators learn to scroll past. It says
 * plainly which configuration makes it a must-fix.
 */
final class DatabaseTransportCheck implements DoctorCheck
{
    public function run(DoctorReport $report): void
    {
        $ref = 'SPEC 9.3';

        try {
            /** @var object{Variable_name: string, Value: string}|null $row */
            $row = DB::selectOne("SHOW SESSION STATUS LIKE 'Ssl_cipher'");

            if ($row === null) {
                /*
                 * Not MySQL, or a server that does not expose the variable.
                 * Reporting "unencrypted" here would be a guess presented as a
                 * finding, which is worse than reporting nothing.
                 */
                $report->warn(
                    'Database transport',
                    'This server does not report Ssl_cipher, so DocUp cannot tell whether the link is '
                    .'encrypted. Check it at the server.',
                    $ref,
                );

                return;
            }

            $cipher = trim($row->Value);

            if ($cipher !== '') {
                $report->pass('Database transport', "encrypted ({$cipher})", $ref);

                return;
            }

            $host = (string) config('database.connections.'.config('database.default').'.host');

            $report->warn(
                'Database transport',
                "The link to [{$host}] is NOT encrypted. On the single-host profile every hop is a "
                .'Docker bridge on this host, which is why this is a warning. 🛑 It is a must-fix the '
                .'moment the database lives anywhere else: set MYSQL_ATTR_SSL_CA to the CA bundle of '
                .'the server, and require_secure_transport=ON at the server, then run this check '
                .'again - it reads the session cipher, so it tells you whether the client honoured it.',
                $ref,
            );
        } catch (\Throwable $e) {
            $report->warn('Database transport', $e->getMessage(), $ref);
        }
    }
}
