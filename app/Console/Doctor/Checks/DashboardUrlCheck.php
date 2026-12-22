<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Doctor\Checks;

use App\Console\Doctor\DoctorCheck;
use App\Console\Doctor\DoctorReport;
use App\Support\Origins;

/**
 * The address DocUp writes in an email is the dashboard's own (RM-387).
 *
 * A failure rather than a warning, because nothing else shows it: the dashboard
 * works, the mail is sent, and the person invited is the first to find that
 * their link goes nowhere. An `.env` copied before the setting followed
 * `DOCUP_APP_HOST` still holds the localhost address it shipped with.
 */
final class DashboardUrlCheck implements DoctorCheck
{
    /** The label `docup:doctor` and the Health page both print. */
    public const string LABEL = 'Dashboard address';

    /** Compare `APP_URL`'s host with the dashboard's. */
    public function run(DoctorReport $report): void
    {
        $url = config('app.url');
        $origin = config('docup.origins.app');

        if (! is_string($origin) || trim($origin) === '') {
            // OriginsCheck fails an unset origin and says which variable to set; a second row would repeat it.
            return;
        }

        $url = is_string($url) ? $url : '';
        $dashboard = Origins::normalise($origin);
        $linked = Origins::normalise($url);

        if ($linked === $dashboard) {
            $report->pass(self::LABEL, 'links in emails, and passkeys, use '.$url.'.', 'SPEC 8.1.2');

            return;
        }

        $report->fail(
            self::LABEL,
            sprintf(
                'APP_URL is %s, but the dashboard is %s. Invitations and password resets link to the wrong '
                .'address, and passkeys cannot be used. Leave APP_URL blank in .env, so it follows DOCUP_APP_HOST, '
                .'then run `docker compose up -d`.',
                $url === '' ? 'empty' : $url,
                $dashboard,
            ),
            'SPEC 8.1.2',
        );
    }
}
