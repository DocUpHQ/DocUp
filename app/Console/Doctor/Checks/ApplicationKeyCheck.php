<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Doctor\Checks;

use App\Console\Doctor\DoctorCheck;
use App\Console\Doctor\DoctorReport;

/**
 * 🛑 The application key is EFFECTIVE, not merely written down (SPEC 8.1.9).
 *
 * Found by following the README verbatim, and it is the
 * nastiest of the first-run failures because every artefact looks right:
 * `docup:install` reports "APP_KEY generated", `.env` holds the key, and
 * the dashboard answers 500 with "No application encryption key has been
 * specified."
 *
 * The cause is a compose ordering nobody can see from inside the
 * container. `compose.yaml` passes `APP_KEY: ${APP_KEY}` into the app,
 * worker and scheduler, and Compose interpolates that from the host `.env`
 * **when the container is created**. `docup:install` writes the key after
 * the containers already exist, so they hold `APP_KEY=""` — and an empty
 * environment variable wins, because Laravel's dotenv loader does not
 * override variables the environment already defines.
 *
 * 🛑 `docker compose restart` does NOT fix it. Restart reuses the existing
 * container with its existing environment; only `up` re-reads `.env` and
 * recreates. Telling an operator to restart is worse than telling them
 * nothing, because it looks like a remedy and leaves the fault in place.
 *
 * Documentation serving never encrypts anything, so it keeps working
 * perfectly throughout — the same asymmetry as the compiled assets below,
 * and the reason both of these are checks rather than README prose alone.
 */
final class ApplicationKeyCheck implements DoctorCheck
{
    public function run(DoctorReport $report): void
    {
        $effective = config('app.key');
        $effective = is_string($effective) ? trim($effective) : '';

        $written = '';
        $envFile = base_path('.env');

        if (is_file($envFile) && preg_match('/^APP_KEY=(.*)$/m', (string) file_get_contents($envFile), $matches) === 1) {
            $written = trim($matches[1], " \t\"'");
        }

        if ($effective !== '') {
            $report->pass(
                'Application key',
                'APP_KEY is set in this process, so encryption, sessions and stored provider secrets work',
                'SPEC 15.2',
            );

            return;
        }

        if ($written !== '') {
            $report->fail(
                'Application key',
                '.env holds an APP_KEY but this process does not: these containers were created before '
                .'the key was written, and Compose interpolates APP_KEY when a container is created. '
                .'Run `docker compose up -d` — NOT `docker compose restart`, which reuses the existing '
                .'environment. Until then the dashboard answers 500 while documentation serves normally.',
                'SPEC 15.2',
            );

            return;
        }

        $report->fail(
            'Application key',
            'no APP_KEY anywhere this process can see. Set it in `.env` beside compose.yaml, where the install guide makes it '
            .'(`openssl rand -base64 32`, after `base64:`), then run `docker compose up -d`, because Compose '
            .'reads it when a container is created. 🛑 Back it up before you serve anything — SPEC 15.2: losing it makes '
            .'every stored provider secret unrecoverable.',
            'SPEC 15.2',
        );
    }
}
