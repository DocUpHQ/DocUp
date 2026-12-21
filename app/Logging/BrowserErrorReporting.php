<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Logging;

use App\Egress\SentryTransport;

/**
 * Whether the dashboard reports its own errors to Sentry, and where
 * (SPEC 15.1, RM-376).
 *
 * One place answers it for the three things that must agree: the settings
 * `HandleInertiaRequests` gives the page (which is what makes the
 * browser load Sentry at all), the host `DashboardSecurityHeaders`
 * admits in `connect-src`, and `doctor`'s row. If they disagreed, a page
 * would either send to a host its policy blocks or have a host opened for
 * nothing.
 *
 * 🛑 A DSN DocUp's own transport would refuse is treated as unset, so a
 * mistyped value opens nothing.
 */
final class BrowserErrorReporting
{
    /**
     * What the dashboard's script needs, or null when reporting is off.
     *
     * The DSN is meant to be public: a browser cannot send without it, and
     * Sentry treats it as an address, not a secret. It is still given only to
     * dashboard pages, which a signed-out reader never sees.
     *
     * @return array{dsn: string, environment: string, release: string|null}|null
     */
    public static function settings(): ?array
    {
        $dsn = self::dsn();

        if ($dsn === null) {
            return null;
        }

        $environment = config('sentry.environment');
        $release = config('sentry.release');

        return [
            'dsn' => $dsn,
            'environment' => is_string($environment) && $environment !== '' ? $environment : (string) app()->environment(),
            'release' => is_string($release) && $release !== '' ? $release : null,
        ];
    }

    /** The host the dashboard's policy must admit, or null when reporting is off. */
    public static function origin(): ?string
    {
        $dsn = self::dsn();

        return $dsn === null ? null : SentryTransport::originOf($dsn);
    }

    /** The configured browser DSN, when it is one DocUp would send to. */
    public static function dsn(): ?string
    {
        $dsn = config('docup.error_reporting.browser_dsn');

        if (! is_string($dsn) || trim($dsn) === '') {
            return null;
        }

        return SentryTransport::originOf($dsn) === null ? null : trim($dsn);
    }
}
