<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Doctor\Checks;

use App\Console\Doctor\DoctorCheck;
use App\Console\Doctor\DoctorReport;
use App\Features\Feature;
use App\Support\Origins;

/**
 * 🛑 Debug mode in production (ASVS 5.0.0 V13.4.2).
 *
 * Found in Phase 37 by probing a running edge, and the cost is not a
 * stack trace. Laravel's debug exception renderer dumps the trace, the
 * request line and **every inbound header** into the response body - so
 * on a production installation with debug left on, any error page carries
 * the requester's own `Cookie` header, which is a session token in an HTML
 * page that proxies and error-tracking services both keep.
 *
 * Verified by sending `X-Docup-Probe` with an unrouted method and reading
 * it back out of the response. `tests/Feature/Serving/HttpMethodTest.php`
 * records what the probe did.
 *
 * 🛑 A failure rather than a warning. §20.4's unsafe-mode registry would
 * have been the natural home, but every entry there is a DocUp variable
 * with a DocUp default, and `APP_DEBUG` is Laravel's. Until Phase 38 this
 * passed anything outside production and `.env.example` shipped debug on,
 * so the documented install passed it with debug on (S2-03). It now fails
 * in production, and anywhere an origin is not a `.localhost` name;
 * {@see Origins::assertDebugIsLocal()} refuses the same state at boot.
 */
final class DebugModeCheck implements DoctorCheck
{
    public function run(DoctorReport $report): void
    {
        $ref = 'SPEC 20.4';

        if (config('app.debug') !== true) {
            $report->pass('Debug mode', 'APP_DEBUG is off', $ref);

            return;
        }

        /*
         * 🛑 Phase 38 (S2-03): judged by the origins, not only by APP_ENV. The
         * shipped `.env.example` had `APP_ENV=local` and `APP_DEBUG=true`, the
         * documented install copies it, and this check used to pass anything
         * outside production, so a public installation built from the README
         * passed it with debug on. Debug mode is for a `.localhost`
         * installation, which only its own machine can reach; anywhere else it
         * fails, whatever APP_ENV says.
         */
        $reachable = array_values(array_filter(
            [
                config('docup.origins.app'),
                config('docup.origins.docs'),
                config('docup.origins.preview'),
                config('docup.origins.assets'),
            ],
            static fn (mixed $origin): bool => is_string($origin) && trim($origin) !== ''
                && ! Origins::isLoopbackName($origin),
        ));

        if ($reachable === [] && ! app()->environment('production')) {
            $report->pass(
                'Debug mode',
                'APP_DEBUG is on, and every origin is a .localhost name that only this machine can reach',
                $ref,
            );

            return;
        }

        $report->fail(
            'Debug mode',
            'APP_DEBUG is true on an installation others can reach ('
            .($reachable === [] ? 'APP_ENV is production' : implode(', ', $reachable)).'). Every error page '
            .'will carry the stack trace, the request and all of its headers - including the requester\'s '
            .'Cookie, which is their session. Set APP_DEBUG=false and restart.',
            $ref,
        );
    }
}
